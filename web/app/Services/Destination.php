<?php

namespace App\Services;

use App\Exceptions\RuleBroken;
use App\Models\Transfer;
use App\Security\Audit;
use App\Security\Vault;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

/** Mailboxes missing at the destination: finding them, creating them, giving their passwords. */
final class Destination
{
    /** Longer than what the copy service accepts, so that an answer is never missed. */
    private const WAIT_SECONDS = 25;

    public function __construct(private readonly Vault $vault, private readonly Audit $audit) {}

    public static function canCreate(Transfer $transfer): bool
    {
        return (bool) config("providers.{$transfer->dest_profile}.creates", false);
    }

    public function admin(Transfer $transfer): ?stdClass
    {
        return DB::connection('app')->table('dest_admins')->where('transfer_id', $transfer->id)->whereRaw('expires_at > now()')->first(['host', 'admin_user', 'expires_at']);
    }

    /** Latest comparison or creation. */
    public function task(Transfer $transfer): ?stdClass
    {
        return DB::connection('app')->table('tasks')->where('transfer_id', $transfer->id)->where('kind', '<>', 'handover')->orderByDesc('created_at')->first(['kind', 'state', 'reason']);
    }

    public function giveAccess(Transfer $transfer, string $host, string $user, #[\SensitiveParameter] string $password): void
    {
        DB::connection('app')->transaction(function () use ($transfer, $host, $user, $password): void {
            $this->vault->storeAdmin($transfer, $host, $user, $password);
            $this->start($transfer, 'compare');
        });
        $this->audit->record('destination.access_saved', $transfer->id, ['host' => $host, 'user' => $user]);
    }

    public function forgetAccess(Transfer $transfer): void
    {
        DB::connection('app')->table('dest_admins')->where('transfer_id', $transfer->id)->delete();
        $this->audit->record('destination.access_removed', $transfer->id);
    }

    /** New accounts were added: look them up too, if the access is there. */
    public function refresh(Transfer $transfer): void
    {
        if ($this->admin($transfer) !== null) {
            try {
                $this->start($transfer, 'compare');
            } catch (RuleBroken) {
                // The page offers to verify again.
            }
        }
    }

    public function create(Transfer $transfer): void
    {
        $count = $transfer->mailboxes()->where('presence', 'absent')->count();
        $this->start($transfer, 'create');
        $this->audit->record('destination.create_requested', $transfer->id, ['count' => $count]);
    }

    private function start(Transfer $transfer, string $kind, ?string $key = null): string
    {
        $id = (string) Str::uuid();
        try {
            DB::connection('app')->insert('insert into tasks (id, tenant_id, transfer_id, kind, public_key) values (?, ?, ?, ?, decode(?, \'base64\'))',
                [$id, $transfer->tenant_id, $transfer->id, $kind, $key === null ? null : base64_encode($key)]);
        } catch (QueryException $e) {
            throw RuleBroken::from($e) ?? $e;
        }

        return $id;
    }

    /** Number of generated passwords that nobody has downloaded yet. */
    public function waitingPasswords(Transfer $transfer): int
    {
        return $this->generated($transfer)->count();
    }

    public function passwordsExpire(Transfer $transfer): ?Carbon
    {
        $at = $this->generated($transfer)->min('secrets.expires_at');

        return $at === null ? null : Carbon::parse($at);
    }

    private function generated(Transfer $transfer): Builder
    {
        return DB::connection('app')->table('secrets')->join('mailboxes', 'mailboxes.id', '=', 'secrets.mailbox_id')
            ->where('mailboxes.transfer_id', $transfer->id)->where('mailboxes.presence', 'created')
            ->where('side', 'dest')->where('generated', true)->whereNull('handed_at')->whereRaw('secrets.expires_at > now()');
    }

    /**
     * The copy service seals the list for a key that only exists during this
     * request: the passwords are never readable in the database.
     *
     * @return list<array{0: string, 1: string}>|null null when the service did not answer
     */
    public function takePasswords(Transfer $transfer): ?array
    {
        $pair = sodium_crypto_box_keypair();
        $task = $this->start($transfer, 'handover', sodium_crypto_box_publickey($pair));
        $db = DB::connection('app');
        try {
            $until = microtime(true) + self::WAIT_SECONDS;
            do {
                usleep(250_000);
                $row = $db->selectOne('select state, encode(result, \'base64\') as result from tasks where id = ?', [$task]);
            } while ($row !== null && $row->state !== 'done' && microtime(true) < $until);
            $sealed = $row?->result === null ? false : base64_decode($row->result, true);
            $raw = $sealed === false ? false : sodium_crypto_box_seal_open($sealed, $pair);
        } finally {
            $db->table('tasks')->where('id', $task)->delete();
            sodium_memzero($pair);
        }
        if ($raw === false) {
            return null;
        }
        $list = json_decode($raw, true, 4, JSON_THROW_ON_ERROR);
        $this->audit->record('destination.passwords_downloaded', $transfer->id, ['count' => count($list)]);

        return $list;
    }
}
