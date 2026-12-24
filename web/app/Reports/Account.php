<?php

namespace App\Reports;

use App\Models\Mailbox;
use App\Models\Run;
use App\Models\Transfer;
use Illuminate\Support\Carbon;

/** One mailbox of the report. Only what every page needs: its folders are read one mailbox at a time. */
final class Account
{
    /** States that say nothing against the last finished copy. */
    private const SETTLED = ['success', 'warnings', 'ready'];

    private const MOST_LEFT_OUT = 50;

    public readonly string $user;

    public readonly string $from;

    public readonly string $state;

    public readonly ?string $reason;

    /** Whether a copy went to its end, so that both sides were compared. */
    public readonly bool $measured;

    /** Nothing newer than the measured copy has failed or is still running. */
    public readonly bool $settled;

    /** The copy met a problem, even if no message can be named. */
    public readonly bool $trouble;

    /** Too many folders: only the figures were kept. */
    public readonly bool $truncated;

    public readonly int $source;

    public readonly int $found;

    public readonly int $missing;

    /** Messages left aside: same identifier as another one of their folder. */
    public readonly int $duplicates;

    public readonly ?Carbon $finishedAt;

    /** @var array<string, string> folder => reason */
    public readonly array $leftOut;

    /** @var list<Missing> */
    public readonly array $messages;

    public function __construct(public readonly Transfer $transfer, Mailbox $box, ?Run $run, public readonly int $copied, public readonly int $bytes)
    {
        $r = $run->report ?? [];
        // The account was corrected since: these figures are those of another mailbox.
        if ($run !== null && (($r['source_user'] ?? $box->source_user) !== $box->source_user
            || $run->source_host !== ($box->source_host ?? $transfer->source_host) || $run->dest_host !== $transfer->dest_host)) {
            $run = null;
            $r = [];
        }
        $p = $run->progress ?? [];
        $this->user = $box->dest_user;
        $this->from = $box->source_user;
        $this->state = $box->state;
        $this->reason = $box->reason;
        $this->measured = $run !== null;
        $this->settled = $run !== null && in_array($box->state, self::SETTLED, true);
        $this->truncated = $run !== null && ($r === [] || ($r['truncated'] ?? false));
        $this->finishedAt = $run?->finished_at;
        $this->source = (int) ($p['source_messages'] ?? 0);

        // A folder refused by the destination is skipped whole: its messages are in no other figure.
        $skipped = 0;
        foreach ($r['source_folders'] ?? [] as $name => $size) {
            isset($r['to'][$name], $r['dest_folders'][$r['to'][$name]]) || $skipped += (int) $size['messages'];
        }
        $this->missing = min($this->source, (int) ($p['missing_on_dest'] ?? 0) + (int) ($p['no_header'] ?? 0) + $skipped);
        $this->duplicates = min($this->source - $this->missing, (int) ($p['source_duplicates'] ?? 0));
        $this->found = $this->source - $this->missing - $this->duplicates;

        $left = $messages = [];
        foreach ($r['plan']['skipped'] ?? [] as $s) {
            if (count($left) < self::MOST_LEFT_OUT || $s['reason'] === 'invalid_name') {
                $left[self::folder((string) $s['name'])] = (string) $s['reason'];
            }
        }
        foreach ($r['errors'] ?? [] as $line) {
            $one = Missing::read($this->user, (string) $line);
            $one === null || $messages["{$one->folder}\n{$one->subject}\n{$one->date}\n{$one->size}"] = $one;
        }
        $this->leftOut = $left;
        $this->messages = array_values($messages);
        $this->trouble = $run !== null && ($this->missing > 0 || (int) ($p['errors'] ?? 0) > 0 || in_array('invalid_name', $left, true)
            || ($run->status === 'warnings' && $run->reason !== 'duplicates_ignored'));
    }

    /**
     * @param  array<string, mixed>  $report
     * @return list<array{folder: string, to: string, source: int, dest: int|null, bytes: int}>
     */
    public static function foldersOf(array $report): array
    {
        $folders = [];
        foreach ($report['source_folders'] ?? [] as $name => $size) {
            $to = $report['to'][$name] ?? null;
            $dest = $to === null ? null : ($report['dest_folders'][$to] ?? null);
            $folders[] = ['folder' => self::folder((string) $name), 'to' => $to === null ? '' : self::folder((string) $to), 'source' => (int) $size['messages'],
                'dest' => $dest === null ? null : (int) $dest['messages'], 'bytes' => (int) $size['bytes']];
        }
        usort($folders, fn (array $a, array $b): int => ($b['folder'] === 'INBOX') <=> ($a['folder'] === 'INBOX') ?: strnatcasecmp($a['folder'], $b['folder']));

        return $folders;
    }

    /** IMAP writes the names of folders in its own alphabet. */
    public static function folder(string $raw): string
    {
        $raw = mb_substr(mb_scrub($raw), 0, 1000);
        $name = @mb_convert_encoding($raw, 'UTF-8', 'UTF7-IMAP');

        return (string) preg_replace('/\p{C}/u', '?', is_string($name) && $name !== '' ? $name : $raw);
    }
}
