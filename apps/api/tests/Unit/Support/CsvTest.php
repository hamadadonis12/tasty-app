<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\Csv;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** Review L10: cells a spreadsheet would run as a formula. */
final class CsvTest extends TestCase
{
    #[Test]
    public function formula_starters_become_plain_text(): void
    {
        foreach (['=1+1', '+1+1', '-1+1', '@SUM(A1)', "\t=1", "\r=1", '-cmd'] as $cell) {
            $this->assertSame("'".$cell, Csv::cell($cell), json_encode($cell));
        }
    }

    #[Test]
    public function numbers_and_ordinary_text_are_left_alone(): void
    {
        foreach ([-1500, 0, 12.5, '-1500', 'Burger Lab', '', null, 'TL-ABC123', '2026-12-01T00:00:00+00:00'] as $cell) {
            $this->assertSame($cell, Csv::cell($cell), json_encode($cell));
        }
    }

    #[Test]
    public function a_row_is_written_with_its_cells_made_safe(): void
    {
        $out = fopen('php://temp', 'r+');
        Csv::row($out, ['=HYPERLINK("x")', -5, 'ok']);
        rewind($out);

        $this->assertSame("\"'=HYPERLINK(\"\"x\"\")\",-5,ok\n", stream_get_contents($out));
    }
}
