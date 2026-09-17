<?php

namespace App\Services\Contacts;

/**
 * Tolerant CSV reader for merchant uploads (item 23b). Handles a UTF-8 BOM,
 * non-UTF-8 encodings (e.g. Excel's Windows-1252), and `,` vs `;` delimiters, and
 * uses fgetcsv so quoted fields with embedded commas/newlines parse correctly.
 */
class CsvReader
{
    /**
     * Parse the file into rows (header included), each a list of cell strings.
     *
     * @return array<int, array<int, string>>
     */
    public function rows(string $contents): array
    {
        $contents = $this->toUtf8($contents);
        $delimiter = $this->detectDelimiter($contents);

        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $contents);
        rewind($handle);

        $rows = [];
        // escape='' disables the legacy backslash escaping (RFC-4180 behaviour and
        // avoids the PHP 8.4+ default-escape deprecation).
        while (($row = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
            // A blank line comes back as [null] — drop it.
            if ($row === [null]) {
                continue;
            }
            $rows[] = array_map(fn ($cell) => (string) $cell, $row);
        }

        fclose($handle);

        return $rows;
    }

    /** Strip a UTF-8 BOM and convert non-UTF-8 content to UTF-8. */
    private function toUtf8(string $contents): string
    {
        if (str_starts_with($contents, "\xEF\xBB\xBF")) {
            $contents = substr($contents, 3);
        }

        if (! mb_check_encoding($contents, 'UTF-8')) {
            $encoding = mb_detect_encoding($contents, ['UTF-8', 'Windows-1252', 'ISO-8859-1'], true) ?: 'Windows-1252';
            $contents = mb_convert_encoding($contents, 'UTF-8', $encoding);
        }

        return $contents;
    }

    /** Pick the delimiter that appears most in the header line (`,`, `;` or tab). */
    private function detectDelimiter(string $contents): string
    {
        $firstLine = strtok($contents, "\r\n");
        $firstLine = $firstLine === false ? '' : $firstLine;

        $counts = [
            ',' => substr_count($firstLine, ','),
            ';' => substr_count($firstLine, ';'),
            "\t" => substr_count($firstLine, "\t"),
        ];
        arsort($counts);
        $top = array_key_first($counts);

        return $counts[$top] > 0 ? $top : ',';
    }
}
