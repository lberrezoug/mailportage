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
            fwrite($stream, implode(';', array_map(self::cell(...), $row))."\r\n");
        }
        rewind($stream);

        return (string) stream_get_contents($stream);
    }

    /** Always quoted: a spreadsheet that splits on commas must not find a formula inside. */
    private static function cell(string|int|null $cell): string
    {
        $cell = (string) $cell;
        if (preg_match('/^[\s]*[=+\-@\t\r]/', $cell) === 1 && ! is_numeric($cell)) {
            $cell = "'".$cell;
        }

        return '"'.str_replace('"', '""', $cell).'"';
    }
}
