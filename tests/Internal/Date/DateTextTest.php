<?php

declare(strict_types=1);

namespace IntrAgile\Spreadsheet\Tests\Internal\Date;

use DateTimeImmutable;
use DateTimeZone;
use IntrAgile\Spreadsheet\Internal\Date\DateText;
use IntrAgile\Spreadsheet\Tests\Support\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class DateTextTest extends TestCase
{
    /**
     * @return array<string, array{DateTimeImmutable, string}>
     */
    public static function dates(): array
    {
        return [
            'date' => [new DateTimeImmutable('1899-06-01'), '1899-06-01'],
            'time of day' => [new DateTimeImmutable('1899-06-01 08:30:00'), '1899-06-01 08:30:00'],
            'fractions of a second' => [new DateTimeImmutable('1899-06-01 08:30:00.5'), '1899-06-01 08:30:00.500000'],
            'fractions at midnight' => [new DateTimeImmutable('1899-06-01 00:00:00.25'), '1899-06-01 00:00:00.250000'],
            'year 10000' => [(new DateTimeImmutable('2000-01-01'))->setDate(10_000, 1, 1), '10000-01-01'],
            'year -44' => [new DateTimeImmutable('-0044-03-15'), '-0044-03-15'],
            'time zone left out' => [new DateTimeImmutable('1899-06-01 10:00:00', new DateTimeZone('America/New_York')), '1899-06-01 10:00:00'],
        ];
    }

    #[DataProvider('dates')]
    public function test_formats_the_wall_clock_value(DateTimeImmutable $date, string $text): void
    {
        $this->assertSame($text, DateText::format($date));
    }
}
