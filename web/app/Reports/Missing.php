<?php

namespace App\Reports;

/** One message that could not be copied, as described by the copy. */
final readonly class Missing
{
    public function __construct(public string $account, public string $folder, public string $subject, public string $date, public int $size, public string $answer) {}

    /** @return self|null null when the line is about something else than one message */
    public static function read(string $account, string $line): ?self
    {
        $line = (string) preg_replace('/\p{C}/u', ' ', mb_scrub($line));
        $folder = '(?<folder>.+)\/\d+ \{\d+\}';
        $m = [];
        if (preg_match("/^- msg $folder could not append \( Subject:\[(?<subject>.*)\], Date:\[\"?(?<date>.*?)\"?\], Size:\[(?<size>\d+)\].* \) to folder .*?: (?<answer>.*)$/u", $line, $m) !== 1
            && preg_match("/^- msg $folder(?: S\[(?<size>\d+)\])?.* could not be fetched: (?<answer>.*)$/u", $line, $m) !== 1) {
            return null;
        }

        return new self($account, Account::folder($m['folder']), mb_substr($m['subject'] ?? '', 0, 200), $m['date'] ?? '', (int) $m['size'], mb_substr(trim((string) preg_replace('/^\d+ (?=NO |BAD )/', '', $m['answer'])), 0, 300));
    }
}
