<?php

declare(strict_types=1);

namespace IntrAgile\Spreadsheet\Internal\Date;

use DateTimeInterface;

/**
 * The text a writer stores for a date it cannot hold as a date.
 *
 * @internal
 */
final class DateText
{
    /**
     * The wall-clock value: Y-m-d, with H:i:s when it has a time of day and with H:i:s.u when it
     * has fractions of a second. The time zone is left out, as it is for serials. Years have at
     * least four digits and a leading minus before year 1 (ISO 8601 astronomical numbering).
     */
    public static function format(DateTimeInterface $value): string
    {
        $format = match (true) {
            $value->format('u') !== '000000' => 'Y-m-d H:i:s.u',
            $value->format('His') !== '000000' => 'Y-m-d H:i:s',
            default => 'Y-m-d',
        };

        return $value->format($format);
    }
}
