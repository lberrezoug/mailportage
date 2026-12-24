<?php

namespace App\Services;

use App\Exceptions\RuleBroken;
use App\Models\Mailbox;
use App\Models\Run;
use App\Models\Transfer;
use App\Models\User;
use App\Security\Audit;
use App\Security\ServerName;
use App\Security\Vault;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** Every change a customer can make, whatever the page or the import it comes from. */
final class Migrations
{
    public function __construct(private readonly Vault $vault, private readonly Audit $audit) {}

    /** @param array<string, mixed> $data */
    public function create(User $user, array $data, bool $attested): Transfer
    {
        $data['source_host'] = ServerName::normalise((string) $data['source_host']);
        $data['dest_host'] = ServerName::normalise((string) $data['dest_host']);
        $transfer = new Transfer($data);
        if ($attested) {
            $transfer->forceFill(['attested_by' => $user->id, 'attested_name' => $user->name, 'attested_at' => now()]);
        }
        $this->guard(fn () => $transfer->save());
        $this->audit->record('transfer.created', $transfer->id, ['attested' => $attested]);

        return $transfer->refresh();
    }

    /** Creates the mailbox or updates it, keeping its history. A null password keeps the stored one. */
    public function saveMailbox(Transfer $transfer, string $sourceUser, string $destUser,
        #[\SensitiveParameter] ?string $sourcePassword, #[\SensitiveParameter] ?string $destPassword,
        ?string $sourceHost = null, int $priority = 100): Mailbox
    {
        $destUser = trim($destUser);

        return $this->guard(fn () => DB::connection('app')->transaction(function () use ($transfer, $sourceUser, $destUser, $sourcePassword, $destPassword, $sourceHost, $priority): Mailbox {
            $box = $transfer->mailboxes()->whereRaw('lower(dest_user) = lower(?)', [$destUser])->first() ?? new Mailbox;
            $box->fill(['source_user' => trim($sourceUser), 'dest_user' => $destUser, 'priority' => $priority,
                'source_host' => $sourceHost === null || trim($sourceHost) === '' ? null : ServerName::normalise($sourceHost)]);
            $box->transfer_id = $transfer->id;
            $box->save();
            foreach (['source' => $sourcePassword, 'dest' => $destPassword] as $side => $password) {
                if ($password !== null) {
                    $this->vault->store($transfer, $box, $side, $password);
                }
            }

            return $box->refresh();
        }));
    }

    /**
     * @param  list<string>|null  $mailboxIds  null = every mailbox
     * @return int number of runs added to the queue
     */
    public function queue(Transfer $transfer, string $kind, ?array $mailboxIds = null): int
    {
        // Mailboxes being created are tested right after, by the copy service.
        $creating = DB::connection('app')->table('tasks')->where('transfer_id', $transfer->id)->where('kind', 'create')->where('state', '<>', 'done')->exists();
        $boxes = $transfer->mailboxes()->when($creating, fn ($q) => $q->where('state', '<>', 'checking'))->when($mailboxIds !== null, fn ($q) => $q->whereIn('id', $mailboxIds))
            ->whereNotExists(fn ($q) => $q->from('runs')->whereColumn('runs.mailbox_id', 'mailboxes.id')->where('runs.state', '<>', 'done'));
        // One missing password must not hold back the other accounts.
        $found = (clone $boxes)->exists();
        foreach (['source', 'dest'] as $side) {
            if ($transfer->{$side.'_profile'} !== 'microsoft') {
                $boxes->whereExists(fn ($q) => $q->selectRaw('1')->from('secrets')->whereColumn('secrets.mailbox_id', 'mailboxes.id')->where('side', $side)->whereRaw('expires_at > now()'));
            }
        }
        $boxes = $boxes->get();
        if ($found && $boxes->isEmpty()) {
            throw new RuleBroken('passwords_missing');
        }
        $count = $this->guard(fn () => DB::connection('app')->transaction(function () use ($boxes, $kind): int {
            foreach ($boxes as $box) {
                $run = new Run(['kind' => $kind]);
                $run->mailbox_id = $box->id;
                $run->save();
            }

            return $boxes->count();
        }));
        $this->audit->record('run.queued', $transfer->id, ['kind' => $kind, 'count' => $count]);

        return $count;
    }

    public function requestLaunch(Transfer $transfer): string
    {
        $state = $this->guard(fn () => DB::connection('app')->selectOne('select request_launch(?) as state', [$transfer->id]))->state
            ?? throw new RuleBroken('not_attested');
        $this->audit->record('transfer.launch_requested', $transfer->id, ['state' => $state]);

        return $state;
    }

    /**
     * Starts now if the transfer is approved, otherwise as soon as it is.
     *
     * @param  list<string>  $mailboxIds
     */
    public function launch(Transfer $transfer, array $mailboxIds): string
    {
        $state = $this->requestLaunch($transfer);
        if ($state === 'approved') {
            $this->queue($transfer, 'sync', $mailboxIds);
        } else {
            $transfer->mailboxes()->whereIn('id', $mailboxIds)->update(['wanted' => true]);
        }

        return $state;
    }

    /** Ends the daily copies and erases every password of the migration. */
    public function finish(Transfer $transfer): void
    {
        $this->guard(fn () => DB::connection('app')->selectOne('select finish_transfer(?)', [$transfer->id]));
        $this->audit->record('transfer.finished', $transfer->id);
    }

    public function stop(Transfer $transfer, ?string $mailboxId = null): int
    {
        $count = Run::query()->where('state', '<>', 'done')
            ->whereIn('mailbox_id', $transfer->mailboxes()->when($mailboxId !== null, fn ($q) => $q->whereKey($mailboxId))->select('id'))
            ->update(['stop_requested' => true]);
        $this->audit->record('run.stop_requested', $transfer->id, ['count' => $count]);

        return $count;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function guard(callable $work): mixed
    {
        try {
            return $work();
        } catch (QueryException $e) {
            throw RuleBroken::from($e) ?? $e;
        }
    }
}
