<?php

namespace App\Services;

use App\Models\Mailbox;
use App\Models\Run;
use App\Models\Transfer;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Figures shown on the pages, computed in one place so that they always agree. */
final class Overview
{
    public const FINISHED = ['success', 'warnings'];

    /** @var Collection<int, Mailbox> */
    public readonly Collection $mailboxes;

    /** @var Collection<string, Run> latest run of each mailbox */
    private readonly Collection $runs;

    /** @var array<string, list<string>> sides whose password is stored, by mailbox */
    private readonly array $stored;

    public function __construct(public readonly Transfer $transfer)
    {
        $rank = ['failed' => 0, 'running' => 1, 'checking' => 1, 'paused_quota' => 2, 'warnings' => 3, 'stopped' => 4, 'queued' => 5];
        $this->mailboxes = $transfer->mailboxes()->orderBy('priority')->orderBy('dest_user')->get()
            ->sortBy(fn (Mailbox $m): int => $rank[$m->state] ?? 6)->values();
        $this->runs = Run::query()->whereIn('mailbox_id', $this->mailboxes->modelKeys())
            ->selectRaw('distinct on (mailbox_id) id, mailbox_id, kind, state, status, progress, started_at, finished_at, not_before')
            ->orderBy('mailbox_id')->orderByDesc('queued_at')->get()->keyBy('mailbox_id');
        $this->stored = DB::connection('app')->table('secrets')->whereIn('mailbox_id', $this->mailboxes->modelKeys())->whereRaw('expires_at > now()')
            ->get(['mailbox_id', 'side'])->groupBy('mailbox_id')->map(fn (Collection $rows): array => $rows->pluck('side')->all())->all();
    }

    /** @return list<string> sides whose password has to be typed */
    public function missing(Mailbox $m): array
    {
        return array_values(array_filter(['source', 'dest'], fn (string $side): bool => $this->transfer->{$side.'_profile'} !== 'microsoft'
            && ! in_array($side, $this->stored[$m->id] ?? [], true)));
    }

    /** Reason code of an account that cannot be copied yet. */
    public function problem(Mailbox $m): ?string
    {
        if ($m->state !== 'draft') {
            return $m->reason;
        }
        $missing = $this->missing($m);
        if ($m->presence === 'absent' && in_array('dest', $missing, true)) {
            return 'dest_box_to_create';
        }

        return count($missing) === 1 ? $missing[0].'_password_missing' : 'not_tested';
    }

    public function run(Mailbox $m): ?Run
    {
        return $this->runs->get($m->id);
    }

    /** @return array{done: int, total: int, percent: int}|null null when the server has not told the size yet */
    public function progress(Mailbox $m): ?array
    {
        if (in_array($m->state, self::FINISHED, true) && $m->messages > 0) {
            return ['done' => $m->messages, 'total' => $m->messages, 'percent' => 100];
        }
        $p = $this->run($m)?->kind === 'sync' ? ($this->run($m)->progress ?? []) : [];
        if (($p['known'] ?? false) && ($p['total'] ?? 0) > 0) {
            $done = max(0, min($p['total'], $p['total'] - $p['left']));

            // 100 % is only for a finished copy.
            return ['done' => $done, 'total' => $p['total'], 'percent' => min(99, intdiv(100 * $done, $p['total']))];
        }

        return $m->messages > 0 && $m->state !== 'running' ? ['done' => 0, 'total' => $m->messages, 'percent' => 0] : null;
    }

    /** @return array{done: int, total: int, percent: int|null, rate: float, bytes: int, seconds: int|null} */
    public function totals(): array
    {
        $done = $total = $bytes = 0;
        $rate = $messageRate = 0.0;
        $known = $this->mailboxes->isNotEmpty();
        foreach ($this->mailboxes as $m) {
            $p = $this->progress($m);
            $known = $known && ($p !== null || in_array($m->state, self::FINISHED, true));
            $done += $p['done'] ?? 0;
            $total += $p['total'] ?? 0;
            $bytes += $m->bytes;
            $run = $this->run($m);
            if ($run?->state === 'running' && $run->kind === 'sync' && $run->started_at !== null) {
                $seconds = max(1, $run->started_at->diffInSeconds(now()));
                $rate += ($run->progress['copied_bytes'] ?? 0) / $seconds;
                $messageRate += ($run->progress['copied'] ?? 0) / $seconds;
            }
        }
        $all = $this->mailboxes->every(fn (Mailbox $m): bool => in_array($m->state, self::FINISHED, true));

        return ['done' => $done, 'total' => $total, 'bytes' => $bytes, 'rate' => $rate,
            'percent' => $all && $known ? 100 : ($total > 0 ? min(99, intdiv(100 * $done, $total)) : null),
            'seconds' => $known && $messageRate > 0 ? (int) (($total - $done) / $messageRate) : null];
    }

    /** @return Collection<string, int> */
    public function counts(): Collection
    {
        return $this->mailboxes->countBy('state');
    }

    /** @return Collection<int, Mailbox> */
    public function in(string ...$states): Collection
    {
        return $this->mailboxes->whereIn('state', $states)->values();
    }

    public function busy(): bool
    {
        return $this->in('checking', 'running', 'queued')->isNotEmpty() || $this->mailboxes->contains('wanted', true);
    }

    /** Whether at least one real copy was started or asked for. */
    public function launched(): bool
    {
        return $this->transfer->state !== 'draft'
            || Run::query()->where('kind', 'sync')->whereIn('mailbox_id', $this->mailboxes->modelKeys())->exists();
    }
}
