<?php

namespace App\Reports;

use App\Models\Mailbox;
use App\Models\Run;
use App\Services\Format;
use App\Services\Overview;
use App\Services\Reasons;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * What was really copied, account by account. The figures are those of the last
 * copy that went to its end: both servers are counted again at that moment.
 */
final class Report
{
    /** @var list<Account> */
    public readonly array $accounts;

    /** When the passwords still stored will be erased; null when there are none. */
    public readonly ?Carbon $passwordsUntil;

    /** @var list<string> the last finished copy of each mailbox, in the order of the accounts */
    private readonly array $runs;

    public function __construct(public readonly Overview $overview)
    {
        $transfer = $overview->transfer;
        $boxes = $overview->mailboxes->sortBy('dest_user')->values();
        $ids = $boxes->modelKeys();
        // A copy that was stopped or paused prints figures too, for the folders it has reached: never use them.
        $runs = Run::query()->whereIn('mailbox_id', $ids)->where('kind', 'sync')->whereIn('status', ['success', 'warnings'])->whereRaw("(progress->>'complete')::boolean")
            ->selectRaw('distinct on (mailbox_id) mailbox_id, id')->orderBy('mailbox_id')->orderByDesc('finished_at')->toBase()->pluck('id', 'mailbox_id');
        $sums = Run::query()->whereIn('mailbox_id', $ids)->where('kind', 'sync')->groupBy('mailbox_id')
            ->selectRaw("mailbox_id, coalesce(sum((progress->>'copied')::bigint), 0) copied, coalesce(sum((progress->>'copied_bytes')::bigint), 0) bytes")->toBase()->get()->keyBy('mailbox_id');
        // One at a time: the servers choose how many folders a report lists.
        $this->accounts = $boxes->map(fn (Mailbox $m): Account => new Account($transfer, $m, $runs->has($m->id) ? Run::query()->find($runs[$m->id]) : null,
            (int) ($sums->get($m->id)->copied ?? 0), (int) ($sums->get($m->id)->bytes ?? 0)))->all();
        $this->runs = $boxes->map(fn (Mailbox $m): string => (string) ($runs[$m->id] ?? ''))->all();
        $db = DB::connection('app');
        $until = collect([$db->table('secrets')->whereIn('mailbox_id', $ids)->max('expires_at'), $db->table('microsoft_apps')->where('transfer_id', $transfer->id)->max('expires_at'),
            $db->table('dest_admins')->where('transfer_id', $transfer->id)->max('expires_at')])->filter()->max();
        $this->passwordsUntil = $until === null ? null : Carbon::parse($until);
    }

    /** @return \Generator<int, array{0: Account, 1: array{folder: string, to: string, source: int, dest: int|null, bytes: int}|null}> null for an account without details */
    public function folders(): \Generator
    {
        foreach ($this->accounts as $i => $account) {
            $folders = $account->measured ? Account::foldersOf(Run::query()->whereKey($this->runs[$i])->first(['report'])->report ?? []) : [];
            foreach ($folders === [] ? [null] : $folders as $folder) {
                yield [$account, $folder];
            }
        }
    }

    /** @return array{source: int, found: int, missing: int, duplicates: int, copied: int, bytes: int, done: int, accounts: int} */
    public function totals(): array
    {
        $sum = fn (string $what): int => array_sum(array_map(fn (Account $a): int => $a->$what, $this->accounts));

        return ['source' => $sum('source'), 'found' => $sum('found'), 'missing' => $sum('missing'), 'duplicates' => $sum('duplicates'), 'copied' => $sum('copied'), 'bytes' => $sum('bytes'),
            'done' => count(array_filter($this->accounts, fn (Account $a): bool => $a->measured)), 'accounts' => count($this->accounts)];
    }

    /** "complete" is only said when every account was compared, without any trouble. */
    public function verdict(): string
    {
        $t = $this->totals();
        $any = fn (\Closure $what): bool => array_filter($this->accounts, $what) !== [];

        return match (true) {
            $t['done'] === 0 => 'nothing',
            $t['done'] < $t['accounts'] || $any(fn (Account $a): bool => ! $a->settled) => 'partial',
            $any(fn (Account $a): bool => $a->trouble) => 'gaps',
            $t['duplicates'] > 0 => 'duplicates',
            default => 'complete',
        };
    }

    /** When the accounts were compared, in words: they do not finish together. */
    public function compared(): string
    {
        $at = collect($this->accounts)->pluck('finishedAt')->filter();
        [$first, $last] = [Format::when($at->min()), Format::when($at->max())];

        return match (true) {
            $at->isEmpty() => '',
            $first === $last => __('report.compared_at', ['when' => $last]),
            default => __('report.compared_between', ['first' => $first, 'last' => $last]),
        };
    }

    /** @return list<string> accounts whose folders are too many to be kept */
    public function truncated(): array
    {
        return array_column(array_filter($this->accounts, fn (Account $a): bool => $a->truncated), 'user');
    }

    /** @return list<Missing> */
    public function missing(): array
    {
        return array_merge(...array_map(fn (Account $a): array => $a->messages, $this->accounts));
    }

    /** @return array<string, list<string>> folders left out, by reason */
    public function leftOut(): array
    {
        $out = [];
        foreach ($this->accounts as $a) {
            foreach ($a->leftOut as $folder => $reason) {
                $out[$reason][$folder] = $folder;
            }
        }

        return array_map(array_values(...), $out);
    }

    public function why(Account $a): string
    {
        return $a->reason === null ? '' : Reasons::explain($this->overview->transfer, $a->reason)['title'];
    }
}
