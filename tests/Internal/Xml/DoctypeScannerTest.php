<?php

declare(strict_types=1);

namespace IntrAgile\Spreadsheet\Tests\Internal\Xml;

use IntrAgile\Spreadsheet\Internal\Xml\DoctypeScanner;
use IntrAgile\Spreadsheet\Internal\Xml\MalformedXml;
use IntrAgile\Spreadsheet\Internal\Xml\SafeXmlReader;
use IntrAgile\Spreadsheet\Internal\Zip\ZipEntryStream;
use IntrAgile\Spreadsheet\Tests\Support\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class DoctypeScannerTest extends TestCase
{
    private const HARMLESS = '<!DOCTYPE r SYSTEM "r.dtd"><r/>';

    private const SUBSET = '<!DOCTYPE r [<!ENTITY a "HIDDEN">]><r>&a;</r>';

    private const UTF7_SUBSET = '<!DOCTYPE r +AFs-<!ENTITY a "HIDDEN">+AF0-><r>&a;</r>';

    private const UTF8_BOM = "\xEF\xBB\xBF";

    private const UTF16LE_BOM = "\xFF\xFE";

    private const UTF16BE_BOM = "\xFE\xFF";

    private static function utf16le(string $text): string
    {
        return mb_convert_encoding($text, 'UTF-16LE', 'UTF-8');
    }

    private static function utf16be(string $text): string
    {
        return mb_convert_encoding($text, 'UTF-16BE', 'UTF-8');
    }

    private static function declaration(string $encoding): string
    {
        return '<?xml version="1.0" encoding="'.$encoding.'"?>';
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function allowedEncodings(): iterable
    {
        foreach ([
            'UTF-8', 'utf-8', 'US-ASCII', 'ascii', 'ISO-8859-1', 'iso-8859-2', 'ISO-8859-15', 'ISO-8859-16',
            'windows-1250', 'Windows-1252', 'WINDOWS-1258',
        ] as $encoding) {
            yield $encoding => [self::declaration($encoding)];
        }

        yield 'no encoding' => ['<?xml version="1.0"?>'];
        yield 'no XML declaration' => [''];
        yield 'standalone after the encoding' => ['<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'];
        yield 'single quotes' => ["<?xml version='1.0' encoding='ISO-8859-2'?>"];
        yield 'whitespace around the equals sign' => ["<?xml version = \"1.0\"\tencoding\n=\r\n'UTF-8' ?>"];
    }

    #[DataProvider('allowedEncodings')]
    public function test_allowed_encoding_with_harmless_doctype_passes(string $declaration): void
    {
        $this->assertFalse(DoctypeScanner::mayHaveInternalSubset($declaration.self::HARMLESS));
    }

    #[DataProvider('allowedEncodings')]
    public function test_allowed_encoding_with_subset_is_refused(string $declaration): void
    {
        $this->assertTrue(DoctypeScanner::mayHaveInternalSubset($declaration.self::SUBSET));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function utf7Subsets(): iterable
    {
        yield 'double quotes' => ['<?xml version="1.0" encoding="UTF-7"?>'.self::UTF7_SUBSET];
        yield 'single quotes' => ["<?xml version='1.0' encoding='UTF-7'?>".self::UTF7_SUBSET];
        yield 'lower case' => ['<?xml version="1.0" encoding="utf-7"?>'.self::UTF7_SUBSET];
    }

    #[DataProvider('utf7Subsets')]
    public function test_utf7_subset_is_refused(string $xml): void
    {
        $this->assertTrue(DoctypeScanner::mayHaveInternalSubset($xml));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unlistedEncodings(): iterable
    {
        foreach (['Shift_JIS', 'GBK', 'GB18030', 'Big5', 'ISO-2022-JP', 'HZ-GB-2312', 'UTF-7', 'UTF-16', 'UTF-32', 'EBCDIC-US', 'x-unknown', 'ISO-8859-17'] as $encoding) {
            yield $encoding => [self::declaration($encoding)];
        }

        yield 'empty' => [self::declaration('')];
        yield 'blank' => [self::declaration(' ')];
        yield 'unquoted' => ['<?xml version="1.0" encoding=UTF-8?>'];
        yield 'mismatched quotes' => ['<?xml version="1.0" encoding="UTF-8\'?>'];
        yield 'space inside the name' => [self::declaration('UTF 8')];
        yield 'declared twice' => ['<?xml version="1.0" encoding="UTF-8" encoding="UTF-7"?>'];
        yield 'no whitespace before the encoding' => ['<?xml version="1.0"encoding="UTF-8"?>'];
        yield 'no equals sign' => ['<?xml version="1.0" encoding "UTF-8"?>'];
        yield 'upper-case xml' => ['<?XML version="1.0" encoding="UTF-7"?>'];
    }

    #[DataProvider('unlistedEncodings')]
    public function test_unlisted_or_unreadable_encoding_is_refused_even_with_harmless_doctype(string $declaration): void
    {
        $this->assertTrue(DoctypeScanner::mayHaveInternalSubset($declaration.self::HARMLESS));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unclosedDeclarations(): iterable
    {
        yield 'cut inside the encoding' => ['<?xml version="1.0" encoding="UTF-'];
        yield 'cut after the encoding' => ['<?xml version="1.0" encoding="UTF-8"'];
        yield 'never closed' => ['<?xml version="1.0" encoding="UTF-8"'.self::HARMLESS];
        yield 'closing mark inside a quoted value' => ['<?xml version="1.0" encoding="?>'.self::HARMLESS];
    }

    #[DataProvider('unclosedDeclarations')]
    public function test_unclosed_xml_declaration_is_refused(string $prolog): void
    {
        $this->assertTrue(DoctypeScanner::mayHaveInternalSubset($prolog));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function encodingsWithByteOrderMark(): iterable
    {
        yield 'UTF-16LE mark, UTF-16' => [self::UTF16LE_BOM.self::utf16le(self::declaration('UTF-16').self::HARMLESS), false];
        yield 'UTF-16LE mark, utf-16le' => [self::UTF16LE_BOM.self::utf16le(self::declaration('utf-16le').self::HARMLESS), false];
        yield 'UTF-16BE mark, UTF-16' => [self::UTF16BE_BOM.self::utf16be(self::declaration('UTF-16').self::HARMLESS), false];
        yield 'UTF-16BE mark, UTF-16BE' => [self::UTF16BE_BOM.self::utf16be(self::declaration('UTF-16BE').self::HARMLESS), false];
        yield 'UTF-16LE mark, no encoding' => [self::UTF16LE_BOM.self::utf16le('<?xml version="1.0"?>'.self::HARMLESS), false];
        yield 'UTF-8 mark, UTF-8' => [self::UTF8_BOM.self::declaration('UTF-8').self::HARMLESS, false];
        yield 'UTF-8 mark, no encoding' => [self::UTF8_BOM.'<?xml version="1.0"?>'.self::HARMLESS, false];
        yield 'UTF-16LE mark, UTF-8' => [self::UTF16LE_BOM.self::utf16le(self::declaration('UTF-8').self::HARMLESS), true];
        yield 'UTF-16LE mark, UTF-16BE' => [self::UTF16LE_BOM.self::utf16le(self::declaration('UTF-16BE').self::HARMLESS), true];
        yield 'UTF-16BE mark, UTF-16LE' => [self::UTF16BE_BOM.self::utf16be(self::declaration('UTF-16LE').self::HARMLESS), true];
        yield 'UTF-16BE mark, ISO-8859-1' => [self::UTF16BE_BOM.self::utf16be(self::declaration('ISO-8859-1').self::HARMLESS), true];
        yield 'UTF-8 mark, ISO-8859-1' => [self::UTF8_BOM.self::declaration('ISO-8859-1').self::HARMLESS, true];
        yield 'UTF-8 mark, UTF-16' => [self::UTF8_BOM.self::declaration('UTF-16').self::HARMLESS, true];
        yield 'UTF-8 mark, UTF-7' => [self::UTF8_BOM.self::declaration('UTF-7').self::HARMLESS, true];
    }

    #[DataProvider('encodingsWithByteOrderMark')]
    public function test_declared_encoding_must_agree_with_the_byte_order_mark(string $prolog, bool $refused): void
    {
        $this->assertSame($refused, DoctypeScanner::mayHaveInternalSubset($prolog));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function harmlessDoctypes(): iterable
    {
        yield 'PUBLIC with XML declaration' => [
            '<?xml version="1.0" encoding="UTF-8"?>'."\n"
            .'<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">'."\n"
            .'<plist/>',
        ];
        yield 'SYSTEM' => [self::HARMLESS];
        yield 'bare name' => ['<!DOCTYPE r><r/>'];
        yield 'brackets in a double-quoted identifier' => ['<!DOCTYPE r SYSTEM "a[b]>c.dtd"><r/>'];
        yield 'brackets in a single-quoted identifier' => ["<!DOCTYPE r PUBLIC '-//x[1]>//EN' 'r.dtd'><r/>"];
        yield 'comment before' => ['<!-- note --><!DOCTYPE r SYSTEM "r.dtd"><r/>'];
        yield 'processing instruction before' => ['<?xml version="1.0"?><?pi a > b ?><!DOCTYPE r><r/>'];
        yield 'DOCTYPE text inside a comment' => ['<!-- <!DOCTYPE x [<!ENTITY a "b">]> --><!DOCTYPE r SYSTEM "r.dtd"><r/>'];
    }

    #[DataProvider('harmlessDoctypes')]
    public function test_harmless_doctype_passes(string $xml): void
    {
        $this->assertFalse(DoctypeScanner::mayHaveInternalSubset($xml));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function subsets(): iterable
    {
        yield 'entity declaration' => [self::SUBSET];
        yield 'empty brackets' => ['<!DOCTYPE r []><r/>'];
        yield 'comment-only brackets' => ['<!DOCTYPE r [<!-- nothing -->]><r/>'];
        yield 'after an external identifier' => ['<!DOCTYPE r SYSTEM "r.dtd" [<!ENTITY a "b">]><r/>'];
        yield 'after a comment that names a DOCTYPE' => ['<!-- <!DOCTYPE r SYSTEM "r.dtd"> --><!DOCTYPE r [<!ENTITY a "b">]><r/>'];
    }

    #[DataProvider('subsets')]
    public function test_subset_is_refused(string $xml): void
    {
        $this->assertTrue(DoctypeScanner::mayHaveInternalSubset($xml));
    }

    /**
     * "<!-->" and "<!--->" open a comment that the parser does not close there: the dashes of the
     * opening delimiter are not part of the closing one.
     *
     * @return iterable<string, array{string}>
     */
    public static function overlappingCommentOpenings(): iterable
    {
        foreach (['<!-->', '<!--->'] as $opening) {
            yield $opening.' with a later comment end' => [$opening.'<!DOCTYPE r>-->'.self::SUBSET];
            yield $opening.' before a harmless DOCTYPE, never closed' => [$opening.self::HARMLESS];
            yield $opening.' before a bare DOCTYPE, never closed' => [$opening.'<!DOCTYPE r><r/>'];
        }
    }

    #[DataProvider('overlappingCommentOpenings')]
    public function test_comment_end_overlapping_its_opening_does_not_close_it(string $prolog): void
    {
        $this->assertTrue(DoctypeScanner::mayHaveInternalSubset($prolog));
    }

    /**
     * A comment opened as "<!-->" or "<!--->" is refused wherever it starts in the prolog, even when
     * it is well-formed and the DOCTYPE after it is harmless.
     *
     * @return iterable<string, array{string}>
     */
    public static function commentsOpenedWithOverlappingDelimiter(): iterable
    {
        foreach (['<!-->', '<!--->'] as $opening) {
            $comment = $opening.'<x/>-->';

            yield $opening.' holding an element as text' => [$comment.'<!DOCTYPE r><r/>'];
            yield $opening.' at the start' => [$comment.self::HARMLESS];
            yield $opening.' after an XML declaration' => ['<?xml version="1.0"?>'.$comment.self::HARMLESS];
            yield $opening.' after a processing instruction' => ['<?pi?>'.$comment.self::HARMLESS];
            yield $opening.' after an ordinary comment' => ['<!-- c -->'.$comment.self::HARMLESS];
        }
    }

    #[DataProvider('commentsOpenedWithOverlappingDelimiter')]
    public function test_comment_opened_with_overlapping_delimiter_is_refused(string $xml): void
    {
        $this->assertTrue(DoctypeScanner::mayHaveInternalSubset($xml));
    }

    /**
     * Only white space may stand between the markup of a prolog. Other bytes mean that the parser
     * reads the document differently: it recognises EBCDIC by its first bytes, for example.
     *
     * @return iterable<string, array{string}>
     */
    public static function prologsWithOtherText(): iterable
    {
        // SUBSET after an XML declaration that names IBM037, all of it encoded in IBM037.
        $ebcdic = (string) hex2bin(
            '4c6fa7949340a58599a28996957e7ff14bf07f408595839684899587'
            .'7e7fc9c2d4f0f3f77f6f6e4c5ac4d6c3e3e8d7c5409940ba4c5ac5d5'
            .'e3c9e3e84081407fc8c9c4c4c5d57f6ebb6e4c996e50815e4c61996e',
        );

        yield 'EBCDIC with a harmless DOCTYPE in ASCII after it' => [$ebcdic.'<!DOCTYPE r>'];
        yield 'text before the DOCTYPE' => ['x'.self::HARMLESS];
        yield 'text after a comment' => ['<!-- c -->x'.self::HARMLESS];
        // The comment ends inside "<!-->", so " b -->" is text; the parser refuses it as well.
        yield 'text left over from a comment' => ['<!-- a <!--> b -->'.self::HARMLESS];
        yield 'text left over from a comment with one more dash' => ['<!-- a <!---> b -->'.self::HARMLESS];
        yield 'a null byte before the DOCTYPE' => ["\0".self::HARMLESS];
    }

    #[DataProvider('prologsWithOtherText')]
    public function test_text_between_the_markup_of_the_prolog_is_refused(string $xml): void
    {
        $this->assertTrue(DoctypeScanner::mayHaveInternalSubset($xml));
    }

    public function test_white_space_between_the_markup_of_the_prolog_is_accepted(): void
    {
        $this->assertFalse(DoctypeScanner::mayHaveInternalSubset(" \t\r\n<!-- c -->\r\n<?pi?>\t".self::HARMLESS));
    }

    /**
     * The overlapping openings matter only where a comment starts, not as text elsewhere.
     *
     * @return iterable<string, array{string}>
     */
    public static function overlappingOpeningsAsText(): iterable
    {
        foreach (['<!-->', '<!--->'] as $opening) {
            yield $opening.' inside a processing instruction' => ['<?pi '.$opening.' ?>'.self::HARMLESS];
            yield $opening.' after the DOCTYPE' => [self::HARMLESS.$opening];
        }
    }

    #[DataProvider('overlappingOpeningsAsText')]
    public function test_overlapping_opening_as_text_does_not_refuse(string $xml): void
    {
        $this->assertFalse(DoctypeScanner::mayHaveInternalSubset($xml));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function truncatedPrologs(): iterable
    {
        foreach (['<', '<!-', '<!--', '<!---', '<?'] as $prolog) {
            yield $prolog => [$prolog];
            yield 'comment, then '.$prolog => ['<!-- c -->'.$prolog];
        }
    }

    #[DataProvider('truncatedPrologs')]
    public function test_prolog_cut_after_an_opening_delimiter_is_refused_without_an_error(string $prolog): void
    {
        $errors = [];
        set_error_handler(static function (int $level, string $message) use (&$errors): bool {
            $errors[] = $message;

            return true;
        });

        try {
            $refused = DoctypeScanner::mayHaveInternalSubset($prolog);
        } finally {
            restore_error_handler();
        }

        $this->assertTrue($refused);
        $this->assertSame([], $errors);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function closedMarkupBeforeHarmlessDoctype(): iterable
    {
        yield 'empty comment' => ['<!---->'.self::HARMLESS];
        yield 'ordinary comment' => ['<!-- c -->'.self::HARMLESS];
        yield 'empty processing instruction' => ['<?pi?>'.self::HARMLESS];
    }

    #[DataProvider('closedMarkupBeforeHarmlessDoctype')]
    public function test_closed_markup_before_harmless_doctype_passes(string $xml): void
    {
        $this->assertFalse(DoctypeScanner::mayHaveInternalSubset($xml));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unreadableInputs(): iterable
    {
        yield 'empty' => [''];
        yield 'no DOCTYPE' => ['<?xml version="1.0"?><r/>'];
        yield 'DOCTYPE only inside a comment' => ['<!-- <!DOCTYPE r SYSTEM "r.dtd"> --><r/>'];
        yield 'lower-case doctype' => ['<!doctype r><r/>'];
        yield 'unterminated comment' => ['<!-- note <!DOCTYPE r><r/>'];
        yield 'unterminated processing instruction' => ['<?pi note <!DOCTYPE r><r/>'];
        yield 'unclosed quote' => ['<!DOCTYPE r SYSTEM "r.dtd><r/>'];
        yield 'missing closing angle bracket' => ['<!DOCTYPE r SYSTEM "r.dtd"'];
    }

    #[DataProvider('unreadableInputs')]
    public function test_unreadable_input_is_refused(string $prolog): void
    {
        $this->assertTrue(DoctypeScanner::mayHaveInternalSubset($prolog));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function byteOrderMarks(): iterable
    {
        foreach (['harmless' => self::HARMLESS, 'subset' => self::SUBSET] as $name => $xml) {
            yield 'UTF-8, '.$name => [$xml, self::UTF8_BOM.$xml];
            yield 'UTF-16LE, '.$name => [$xml, self::UTF16LE_BOM.self::utf16le($xml)];
            yield 'UTF-16BE, '.$name => [$xml, self::UTF16BE_BOM.self::utf16be($xml)];
        }
    }

    #[DataProvider('byteOrderMarks')]
    public function test_byte_order_mark_gives_the_answer_of_the_plain_document(string $plain, string $marked): void
    {
        $this->assertSame(
            DoctypeScanner::mayHaveInternalSubset($plain),
            DoctypeScanner::mayHaveInternalSubset($marked),
        );
    }

    public function test_utf16_capture_cut_in_a_code_unit_is_decoded(): void
    {
        $this->assertFalse(DoctypeScanner::mayHaveInternalSubset(self::UTF16LE_BOM.self::utf16le(self::HARMLESS)."\x3C"));
        $this->assertFalse(DoctypeScanner::mayHaveInternalSubset(self::UTF16BE_BOM.self::utf16be(self::HARMLESS)."\x00"));
    }

    public function test_utf16_capture_cut_in_a_surrogate_pair_is_decoded(): void
    {
        $this->assertFalse(DoctypeScanner::mayHaveInternalSubset(self::UTF16LE_BOM.self::utf16le(self::HARMLESS)."\x3D\xD8"));
        $this->assertFalse(DoctypeScanner::mayHaveInternalSubset(self::UTF16BE_BOM.self::utf16be(self::HARMLESS)."\xD8\x3D\xDE"));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function undecodableInputs(): iterable
    {
        yield 'UTF-16LE without mark' => [self::utf16le(self::HARMLESS)];
        yield 'UTF-16BE without mark' => [self::utf16be(self::HARMLESS)];
        yield 'UTF-32LE with mark' => ["\xFF\xFE\x00\x00".mb_convert_encoding(self::HARMLESS, 'UTF-32LE', 'UTF-8')];
        yield 'UTF-32BE with mark' => ["\x00\x00\xFE\xFF".mb_convert_encoding(self::HARMLESS, 'UTF-32BE', 'UTF-8')];
        yield 'lone surrogate' => [
            self::UTF16LE_BOM.self::utf16le('<!DOCTYPE r SYSTEM "')."\x00\xD8".self::utf16le('r.dtd"><r/>'),
        ];
        yield 'lone low surrogate' => [
            self::UTF16BE_BOM.self::utf16be('<!DOCTYPE r SYSTEM "')."\xDC\x00".self::utf16be('r.dtd"><r/>'),
        ];
    }

    #[DataProvider('undecodableInputs')]
    public function test_undecodable_input_is_refused(string $prolog): void
    {
        $this->assertTrue(DoctypeScanner::mayHaveInternalSubset($prolog));
    }

    public function test_doctype_starting_beyond_the_captured_head_is_refused(): void
    {
        $xml = '<!--'.str_repeat('x', 70000).'-->'.self::HARMLESS;

        $this->assertTrue(DoctypeScanner::mayHaveInternalSubset(substr($xml, 0, ZipEntryStream::HEAD_BYTES)));
    }

    public function test_doctype_ending_beyond_the_captured_head_is_refused(): void
    {
        $xml = '<!DOCTYPE r SYSTEM "'.str_repeat('a', 70000).'"><r/>';

        $this->assertTrue(DoctypeScanner::mayHaveInternalSubset(substr($xml, 0, ZipEntryStream::HEAD_BYTES)));
    }

    /**
     * Under libxml before 2.14 the parser exposes the subset itself; whatever it refuses for that
     * reason, the scanner must refuse too. The scanner may refuse more, so only this direction holds.
     */
    public function test_scanner_refuses_whatever_the_parser_refuses_for_its_subset(): void
    {
        if (LIBXML_VERSION >= 21400) {
            $this->markTestSkipped('libxml 2.14 and later do not expose the internal subset to compare with.');
        }

        $documents = [
            self::SUBSET,
            self::HARMLESS,
            '<!DOCTYPE r><r/>',
            '<!DOCTYPE r []><r/>',
            '<!DOCTYPE r [<!-- nothing -->]><r/>',
            '<!DOCTYPE r [<?pi x?>]><r/>',
            '<!DOCTYPE r SYSTEM "a[b]>c.dtd" [<!ENTITY a "b">]><r>&a;</r>',
            '<?xml version="1.0" encoding="UTF-7"?>'.self::UTF7_SUBSET,
            "<?xml version='1.0' encoding='utf-7'?>".self::UTF7_SUBSET,
            '<?xml version="1.0" encoding="ISO-8859-1"?>'.self::SUBSET,
            '<?xml version="1.0" encoding="windows-1252"?>'.self::HARMLESS,
            self::UTF8_BOM.self::SUBSET,
            self::UTF16LE_BOM.self::utf16le(self::SUBSET),
            self::UTF16BE_BOM.self::utf16be(self::declaration('UTF-16').self::SUBSET),
            '<!-- <!DOCTYPE r SYSTEM "r.dtd"> --><!DOCTYPE r [<!ENTITY a "b">]><r/>',
            '<!--><!DOCTYPE r>-->'.self::SUBSET,
            '<!---><!DOCTYPE r>-->'.self::SUBSET,
        ];
        $refusedByParser = 0;

        foreach ($documents as $xml) {
            if (! self::parserRefusesSubset($xml)) {
                continue;
            }

            $refusedByParser++;
            $this->assertTrue(
                DoctypeScanner::mayHaveInternalSubset($xml),
                'The parser refuses the subset of '.bin2hex($xml).' but the scanner lets it through.',
            );
        }

        $this->assertGreaterThan(0, $refusedByParser);
    }

    /**
     * Short combinations of prolog markup in front of a real subset: whenever the parser reads up
     * to the subset, the scanner must refuse the document too.
     */
    public function test_scanner_refuses_generated_prologs_that_the_parser_reads_up_to_the_subset(): void
    {
        if (LIBXML_VERSION >= 21400) {
            $this->markTestSkipped('libxml 2.14 and later do not expose the internal subset to compare with.');
        }

        $pieces = ['<!--', '-->', '-', '>', '<?pi', '?>', '<!DOCTYPE r>', '"', "'", ' '];
        $prologs = [''];
        $shorter = [''];

        for ($length = 1; $length <= 4; $length++) {
            $longer = [];

            foreach ($shorter as $prefix) {
                foreach ($pieces as $piece) {
                    $longer[] = $prefix.$piece;
                }
            }

            array_push($prologs, ...$longer);
            $shorter = $longer;
        }

        $refusedByParser = 0;

        foreach ($prologs as $prolog) {
            $xml = $prolog.self::SUBSET;

            if (! self::parserRefusesSubset($xml)) {
                continue;
            }

            $refusedByParser++;
            $this->assertTrue(
                DoctypeScanner::mayHaveInternalSubset($xml),
                'The parser reads up to the subset after '.var_export($prolog, true).' but the scanner lets it through.',
            );
        }

        $this->assertGreaterThan(0, $refusedByParser);
    }

    private static function parserRefusesSubset(string $xml): bool
    {
        try {
            $reader = SafeXmlReader::fromString($xml);

            while ($reader->read()) {
                // Reading on is enough: the DOCTYPE is checked when the reader reaches it.
            }
        } catch (MalformedXml $error) {
            return str_contains($error->getMessage(), 'internal DTD subset');
        }

        return false;
    }
}
