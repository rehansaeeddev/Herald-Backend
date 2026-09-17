<?php

namespace Tests\Unit\Contacts;

use App\Services\Contacts\CsvReader;
use PHPUnit\Framework\TestCase;

class CsvReaderTest extends TestCase
{
    private CsvReader $reader;

    protected function setUp(): void
    {
        parent::setUp();
        $this->reader = new CsvReader;
    }

    public function test_parses_comma_separated_rows(): void
    {
        $rows = $this->reader->rows("name,phone\nAli,+923001234567\n");

        $this->assertSame(['name', 'phone'], $rows[0]);
        $this->assertSame(['Ali', '+923001234567'], $rows[1]);
    }

    public function test_strips_a_utf8_bom(): void
    {
        $rows = $this->reader->rows("\xEF\xBB\xBFname,phone\nAli,123\n");

        $this->assertSame('name', $rows[0][0]);   // not "\xEF\xBB\xBFname"
    }

    public function test_detects_semicolon_delimiter(): void
    {
        $rows = $this->reader->rows("name;phone\nAli;+923001234567\n");

        $this->assertSame(['name', 'phone'], $rows[0]);
        $this->assertSame(['Ali', '+923001234567'], $rows[1]);
    }

    public function test_handles_quoted_fields_with_embedded_commas(): void
    {
        $rows = $this->reader->rows("name,phone\n\"Khan, Ali\",123\n");

        $this->assertSame('Khan, Ali', $rows[1][0]);
    }

    public function test_converts_non_utf8_content(): void
    {
        // "José" encoded as Windows-1252 (é = 0xE9).
        $latin = "name,phone\nJos\xE9,123\n";
        $rows = $this->reader->rows($latin);

        $this->assertSame('José', $rows[1][0]);
        $this->assertTrue(mb_check_encoding($rows[1][0], 'UTF-8'));
    }
}
