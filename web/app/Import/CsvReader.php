<?php

namespace App\Import;

use Illuminate\Support\Str;

/** Reads the files that Excel, LibreOffice and other tools really produce. */
final class CsvReader
{
    public const MAX_BYTES = 2_000_000;

    public const MAX_ROWS = 2000;

    /** Names accepted for each column, without accents, spaces or case. */
    private const COLUMNS = [
        'source_email' => ['emailsource', 'sourceemail', 'source', 'adressesource'],
        'source_password' => ['motdepassesource', 'sourcepassword', 'mdpsource'],
        'dest_email' => ['emaildestination', 'destinationemail', 'destination', 'destemail', 'adressedestination'],
        'dest_password' => ['motdepassedestination', 'destinationpassword', 'destpassword', 'mdpdestination'],
        'source_user' => ['utilisateursource', 'sourceuser', 'sourcelogin'],
        'source_host' => ['serveursource', 'sourceserver', 'sourcehost'],
        'priority' => ['priorite', 'priority'],
    ];

    /**
     * @param  list<string>  $required  columns that must be present
     * @return list<array<string, string>> rows by column, with their line number under "line"
     */
    public function read(#[\SensitiveParameter] string $bytes, array $required): array
    {
        if ($bytes === '' || strlen($bytes) > self::MAX_BYTES) {
            throw new ImportRefused($bytes === '' ? 'file_empty' : 'file_too_large');
        }
        if (str_starts_with($bytes, "PK\x03\x04") || str_starts_with($bytes, "\xD0\xCF\x11\xE0")) {
            throw new ImportRefused('file_is_excel');
        }
        $text = $this->toUtf8($bytes);
        if (str_contains($text, "\0")) {
            throw new ImportRefused('file_unreadable');
        }
        [$delimiter, $columns] = $this->header($text);
        $missing = array_values(array_diff($required, $columns));
        if ($missing !== []) {
            throw new ImportRefused('columns_missing', ['columns' => $missing]);
        }

        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $text);
        rewind($stream);
        $rows = [];
        $line = 1;
        $first = true;
        while (($start = ftell($stream)) !== false && ($cells = fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
            $here = $line;
            $line += substr_count($text, "\n", $start, ftell($stream) - $start);
            if ($first || $cells === [null] || implode('', $cells) === '') {
                $first = false;

                continue;
            }
            if (count($rows) >= self::MAX_ROWS) {
                throw new ImportRefused('too_many_rows', ['max' => self::MAX_ROWS]);
            }
            $row = ['line' => (string) $here];
            foreach ($columns as $i => $name) {
                if ($name !== '') {
                    $row[$name] = (string) ($cells[$i] ?? '');
                }
            }
            // More cells than titles: an unquoted separator inside a password.
            if (count($cells) > count($columns) && trim(implode('', array_slice($cells, count($columns)))) !== '') {
                $row['shifted'] = '1';
            }
            $rows[] = $row;
        }
        fclose($stream);

        return $rows === [] ? throw new ImportRefused('file_empty') : $rows;
    }

    private function toUtf8(string $bytes): string
    {
        return match (true) {
            str_starts_with($bytes, "\xEF\xBB\xBF") => mb_scrub(substr($bytes, 3), 'UTF-8'),
            str_starts_with($bytes, "\xFF\xFE") => mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16LE'),
            str_starts_with($bytes, "\xFE\xFF") => mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16BE'),
            mb_check_encoding($bytes, 'UTF-8') => $bytes,
            default => mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252'),
        };
    }

    /** @return array{0: string, 1: list<string>} */
    private function header(string $text): array
    {
        $line = (string) strtok($text, "\r\n");
        $best = [';', []];
        $score = 0;
        foreach ([';', ',', "\t"] as $delimiter) {
            $names = array_map($this->column(...), str_getcsv($line, $delimiter, '"', ''));
            $known = array_filter($names);
            if (count($known) !== count(array_unique($known))) {
                throw new ImportRefused('columns_repeated');
            }
            if (count($known) > $score) {
                [$best, $score] = [[$delimiter, array_values($names)], count($known)];
            }
        }

        return $best;
    }

    private function column(?string $title): string
    {
        $key = preg_replace('/\(.*?\)|[^a-z]/', '', strtolower((string) Str::ascii((string) $title)));
        foreach (self::COLUMNS as $name => $titles) {
            if (in_array($key, $titles, true)) {
                return $name;
            }
        }

        return '';
    }
}
