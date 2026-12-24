<?php

namespace App\Import;

/** Files opened by a spreadsheet: a cell must never become a formula. */
final class CsvWriter
{
    /** @param iterable<list<string|int|null>> $rows */
    public static function write(iterable $rows): string
    {
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, "\xEF\xBB\xBF");
        foreach ($rows as $row) {
            fputcsv($stream, array_map(self::safe(...), $row), ';', '"', '', "\r\n");
        }
        rewind($stream);

        return (string) stream_get_contents($stream);
    }

    private static function safe(string|int|null $cell): string
    {
        $cell = (string) $cell;

        return preg_match('/^[\s]*[=+\-@\t\r]/', $cell) === 1 && ! is_numeric($cell) ? "'".$cell : $cell;
    }
}
