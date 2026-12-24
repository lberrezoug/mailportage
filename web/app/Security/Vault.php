<?php

namespace App\Security;

use App\Models\Mailbox;
use App\Models\Transfer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Seals mailbox passwords for the copy service. The web application holds
 * public keys only: it can write a password, never read one back.
 */
final class Vault
{
    /** @return array{public: string, wrapped: string} */
    public static function newTenantKeys(): array
    {
        $master = base64_decode((string) config('mailportage.master_public_key'), true);
        if ($master === false || strlen($master) !== SODIUM_CRYPTO_BOX_PUBLICKEYBYTES) {
            throw new RuntimeException('MP_MASTER_PUBLIC_KEY is missing or invalid.');
        }
        $pair = sodium_crypto_box_keypair();
        $private = sodium_crypto_box_secretkey($pair);
        $keys = ['public' => sodium_crypto_box_publickey($pair), 'wrapped' => sodium_crypto_box_seal($private, $master)];
        sodium_memzero($private);
        sodium_memzero($pair);

        return $keys;
    }

    /**
     * The password is bound to its mailbox, server and user. If any of them is
     * changed later, even directly in the database, the copy service refuses it:
     * a password can never be sent to another server than the one it was given for.
     */
    public function store(Transfer $transfer, Mailbox $mailbox, string $side, #[\SensitiveParameter] string $password): void
    {
        if ($password === '' || strlen($password) > 1000 || preg_match('/[\x00\r\n]/', $password) === 1) {
            throw new InvalidArgumentException('invalid_password');
        }
        $source = match ($side) {
            'source' => true, 'dest' => false, default => throw new InvalidArgumentException('invalid_side')
        };
        [$sealed, $days] = $this->seal($mailbox->tenant_id, $mailbox->id, $side,
            $source ? ($mailbox->source_host ?? $transfer->source_host) : $transfer->dest_host,
            $source ? $mailbox->source_user : $mailbox->dest_user, $password);

        DB::connection('app')->transaction(function () use ($mailbox, $side, $sealed, $days): void {
            $db = DB::connection('app');
            $db->table('secrets')->where('mailbox_id', $mailbox->id)->where('side', $side)->delete();
            $db->insert('insert into secrets (mailbox_id, tenant_id, side, sealed, expires_at) values (?, ?, ?, decode(?, \'base64\'), now() + make_interval(days => ?))',
                [$mailbox->id, $mailbox->tenant_id, $side, base64_encode($sealed), $days]);
        });
    }

    /** Application registered by the customer in its own Microsoft directory. */
    public function storeMicrosoft(Transfer $transfer, string $side, string $directory, string $client, #[\SensitiveParameter] string $secret): void
    {
        [$directory, $client] = [strtolower($directory), strtolower($client)];
        if (! in_array($side, ['source', 'dest'], true) || ! Str::isUuid($directory) || ! Str::isUuid($client)
            || preg_match('/^[\x21-\x7e]{8,200}$/D', $secret) !== 1 || Str::isUuid($secret)) {
            throw new InvalidArgumentException('invalid_microsoft_access'); // a UUID here is the secret's ID, not its value
        }
        [$sealed, $days] = $this->seal($transfer->tenant_id, $transfer->id, $side, $directory, $client, $secret);
        DB::connection('app')->transaction(function () use ($transfer, $side, $directory, $client, $sealed, $days): void {
            $db = DB::connection('app');
            $db->table('microsoft_apps')->where('transfer_id', $transfer->id)->where('side', $side)->delete();
            $db->insert('insert into microsoft_apps (transfer_id, tenant_id, side, directory_id, client_id, sealed, expires_at) values (?, ?, ?, ?, ?, decode(?, \'base64\'), now() + make_interval(days => ?))',
                [$transfer->id, $transfer->tenant_id, $side, $directory, $client, base64_encode($sealed), $days]);
        });
    }

    /** Administrator of the destination domain. The database erases it after one day at the latest. */
    public function storeAdmin(Transfer $transfer, string $host, string $user, #[\SensitiveParameter] string $password): void
    {
        [$sealed] = $this->seal($transfer->tenant_id, $transfer->id, 'admin', $host, $user, $password);
        $db = DB::connection('app');
        $db->table('dest_admins')->where('transfer_id', $transfer->id)->delete();
        $db->insert('insert into dest_admins (transfer_id, tenant_id, host, admin_user, sealed) values (?, ?, ?, ?, decode(?, \'base64\'))',
            [$transfer->id, $transfer->tenant_id, $host, $user, base64_encode($sealed)]);
    }

    /** @return array{0: string, 1: int} sealed value and days to keep it */
    private function seal(string $tenantId, string $owner, string $side, string $host, string $user, #[\SensitiveParameter] string $password): array
    {
        $tenant = DB::connection('app')->table('tenants')->where('id', $tenantId)->first(['public_key', 'secret_days'])
            ?? throw new RuntimeException('Unknown tenant.');
        $key = is_resource($tenant->public_key) ? stream_get_contents($tenant->public_key) : $tenant->public_key;
        $message = json_encode(['v' => 1, 'mailbox' => $owner, 'side' => $side, 'host' => $host, 'user' => $user, 'password' => base64_encode($password)],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return [sodium_crypto_box_seal($message, $key), $tenant->secret_days];
    }

    public function forget(Transfer $transfer): void
    {
        DB::connection('app')->table('secrets')->whereIn('mailbox_id', $transfer->mailboxes()->select('id'))->delete();
        DB::connection('app')->table('microsoft_apps')->where('transfer_id', $transfer->id)->delete();
        DB::connection('app')->table('dest_admins')->where('transfer_id', $transfer->id)->delete();
    }
}
