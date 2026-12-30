<?php

declare(strict_types=1);

namespace IntrAgile\Spreadsheet\Internal\Xml;

/**
 * Looks for an internal DTD subset in the raw bytes at the start of an XML document.
 *
 * Older libxml versions serialise a DOCTYPE node together with its internal subset, which lets
 * the reader inspect it; libxml 2.14 and later return nothing for it. The raw prolog is the only
 * source that does not depend on the parser version, so it is scanned directly. Anything that
 * cannot be read with certainty counts as a subset, because refusing a document is safe and
 * accepting a hostile one is not.
 *
 * The bytes are scanned only when every ASCII byte is certain to mean that ASCII character: no
 * declared encoding, UTF-8, ASCII, an ISO-8859 or windows-125x code page, or UTF-16 announced by
 * its byte order mark. Any other declared encoding counts as a subset, because it may write the
 * subset brackets differently (UTF-7 writes "[" as "+AFs-").
 *
 * @internal
 */
final class DoctypeScanner
{
    private const DECLARATION = '<!DOCTYPE';

    /**
     * Whitespace as the XML declaration allows it.
     */
    private const SPACE = '[\x20\x09\x0D\x0A]';

    /**
     * Declared encodings, without a byte order mark, in which the raw bytes can be scanned as they are.
     */
    private const ASCII_COMPATIBLE = '/^(?:UTF-8|US-ASCII|ASCII|ISO-8859-(?:[1-9]|1[0-6])|WINDOWS-125[0-8])$/';

    public static function mayHaveInternalSubset(string $prolog): bool
    {
        [$byteOrderMark, $prolog] = self::decode($prolog);

        if ($prolog === null || ! self::isScannable($byteOrderMark, $prolog)) {
            return true;
        }

        $start = self::declarationOffset($prolog);

        if ($start === null) {
            return true;
        }

        $length = strlen($prolog);

        for ($i = $start + strlen(self::DECLARATION); $i < $length; $i++) {
            $char = $prolog[$i];

            if ($char === '"' || $char === "'") {
                $close = strpos($prolog, $char, $i + 1);

                if ($close === false) {
                    return true;
                }

                $i = $close;

                continue;
            }

            if ($char === '[') {
                return true;
            }

            if ($char === '>') {
                return false;
            }
        }

        return true;
    }

    /**
     * Offset of the DOCTYPE declaration, skipping comments and processing instructions before it;
     * null when it is not within the given bytes.
     */
    private static function declarationOffset(string $prolog): ?int
    {
        $offset = 0;
        $length = strlen($prolog);

        while ($offset < $length) {
            // Only white space may stand between the markup of a prolog. Anything else means that the
            // parser reads these bytes differently, as it does with EBCDIC, which it detects itself.
            $next = $offset + strspn($prolog, "\x20\x09\x0D\x0A", $offset);

            if ($next === $length || $prolog[$next] !== '<') {
                return null;
            }

            if (substr_compare($prolog, self::DECLARATION, $next, strlen(self::DECLARATION)) === 0) {
                return $next;
            }

            $delimiters = match (true) {
                substr_compare($prolog, '<!--', $next, 4) === 0 => ['<!--', '-->'],
                substr_compare($prolog, '<?', $next, 2) === 0 => ['<?', '?>'],
                default => null,
            };

            // Any other markup is the root element: a DOCTYPE can no longer follow.
            if ($delimiters === null) {
                return null;
            }

            [$opening, $terminator] = $delimiters;

            // A comment opened as "<!-->" or "<!--->" counts as a subset. Its own dashes do not close
            // it, but an earlier reading of the prolog stopped at the markup inside it; refusing it
            // keeps every document refused then refused now.
            if ($opening === '<!--'
                && (substr_compare($prolog, '<!-->', $next, 5) === 0 || substr_compare($prolog, '<!--->', $next, 6) === 0)) {
                return null;
            }

            // The terminator starts after the whole opening delimiter. The match above keeps the
            // offset within the string.
            $end = strpos($prolog, $terminator, $next + strlen($opening));

            if ($end === false) {
                return null;
            }

            $offset = $end + strlen($terminator);
        }

        return null;
    }

    /**
     * The byte order mark found (null without one) and the document after it as UTF-8; the
     * document is null when it cannot be decoded with certainty.
     *
     * @return array{?string, ?string}
     */
    private static function decode(string $prolog): array
    {
        $mark = match (true) {
            str_starts_with($prolog, "\xEF\xBB\xBF") => 'UTF-8',
            str_starts_with($prolog, "\xFF\xFE") => 'UTF-16LE',
            str_starts_with($prolog, "\xFE\xFF") => 'UTF-16BE',
            default => null,
        };

        if ($mark === null) {
            return [null, $prolog];
        }

        if ($mark === 'UTF-8') {
            return [$mark, substr($prolog, 3)];
        }

        $body = substr($prolog, 2);
        // A capture may end in the middle of a code unit or between the halves of a surrogate pair.
        $body = substr($body, 0, strlen($body) - strlen($body) % 2);

        if ($body !== '') {
            $high = ord($body[$mark === 'UTF-16LE' ? strlen($body) - 1 : strlen($body) - 2]);

            if ($high >= 0xD8 && $high <= 0xDB) {
                $body = substr($body, 0, -2);
            }
        }

        if (! mb_check_encoding($body, $mark)) {
            return [$mark, null];
        }

        return [$mark, mb_convert_encoding($body, 'UTF-8', $mark)];
    }

    /**
     * Whether the encoding named by the XML declaration, together with the byte order mark, lets
     * the decoded document be scanned as it is. The declaration counts only at the very start.
     */
    private static function isScannable(?string $byteOrderMark, string $prolog): bool
    {
        $encoding = self::declaredEncoding($prolog);

        if ($encoding === false) {
            return false;
        }

        if ($encoding === null) {
            return true;
        }

        $encoding = strtoupper($encoding);

        return match ($byteOrderMark) {
            null => preg_match(self::ASCII_COMPATIBLE, $encoding) === 1,
            'UTF-8' => $encoding === 'UTF-8',
            default => $encoding === 'UTF-16' || $encoding === $byteOrderMark,
        };
    }

    /**
     * The encoding named by the XML declaration at the start of the document; null when there is
     * no declaration or it names no encoding, false when it cannot be read unambiguously.
     */
    private static function declaredEncoding(string $prolog): string|false|null
    {
        // "<?xml" followed by a name character starts a processing instruction such as xml-stylesheet.
        if (preg_match('/^<\?xml(?![A-Za-z0-9._:-])/i', $prolog) !== 1) {
            return null;
        }

        $space = self::SPACE;
        $attribute = $space.'+([A-Za-z]+)'.$space.'*='.$space.'*(?:"([^"]*)"|\'([^\']*)\')';

        if (preg_match('/^<\?xml((?:'.$attribute.')*)'.$space.'*\?>/', $prolog, $declaration) !== 1) {
            return false;
        }

        preg_match_all('/'.$attribute.'/', $declaration[1], $attributes, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        $encodings = [];

        foreach ($attributes as $match) {
            if (strtolower($match[1]) === 'encoding') {
                $encodings[] = $match[2] ?? $match[3] ?? '';
            }
        }

        if ($encodings === []) {
            return null;
        }

        if (count($encodings) > 1 || preg_match('/^[A-Za-z][A-Za-z0-9._-]*$/', $encodings[0]) !== 1) {
            return false;
        }

        return $encodings[0];
    }
}
