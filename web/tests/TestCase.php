<?php

namespace Tests;

use App\Models\Mailbox;
use App\Models\Transfer;
use App\Models\User;
use App\Security\Vault;
use App\Services\Migrations;
use App\Tenancy\Tenancy;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

abstract class TestCase extends BaseTestCase
{
    public const PASSWORD = "p;a,s\"s#\$H\\\u{e9}'x-- Z9 ";

    private static bool $ready = false;

    protected string $masterPrivate = '';

    protected function setUp(): void
    {
        parent::setUp();
        $pair = sodium_crypto_box_keypair();
        config(['mailportage.master_public_key' => base64_encode(sodium_crypto_box_publickey($pair))]);
        $this->masterPrivate = $pair;
        if (! self::$ready) {
            Artisan::call('migrate:fresh', ['--database' => 'owner', '--force' => true]);
            self::$ready = true;
        }
        $this->owner()->statement('truncate sessions, tenants, users, audit_log, host_health, account_usage, auth_failures, alerts, runner_status cascade');
        $this->owner()->statement("update settings set destination_mode = 'any', own_hosts = '{}', paused = false");
    }

    protected function tearDown(): void
    {
        foreach (['app', 'admin', 'owner'] as $name) {
            DB::purge($name);
        }
        parent::tearDown();
    }

    protected function owner(): Connection
    {
        return DB::connection('owner');
    }

    protected function tenant(string $name, bool $trusted = true): string
    {
        $keys = Vault::newTenantKeys();
        $id = (string) Str::uuid();
        DB::connection('admin')->insert('insert into tenants (id, name, public_key, wrapped_private_key, trusted) values (?, ?, decode(?, \'base64\'), decode(?, \'base64\'), ?)',
            [$id, $name, base64_encode($keys['public']), base64_encode($keys['wrapped']), $trusted]);

        return $id;
    }

    protected function user(string $tenant, string $role = 'manager'): User
    {
        $id = (string) Str::uuid();
        DB::connection('admin')->insert('insert into users (id, tenant_id, role, name, email, password, totp_confirmed_at) values (?, ?, ?, ?, ?, ?, now())',
            [$id, $tenant, $role, 'Someone', $id.'@example.org', bcrypt('secret-password')]);

        return auth()->getProvider()->retrieveById($id);
    }

    /** @return array{0: Transfer, 1: Mailbox} */
    protected function transfer(string $tenant, User $user, string $dest = 'info@example.org', bool $attested = true): array
    {
        return app(Tenancy::class)->run($tenant, function () use ($user, $dest, $attested): array {
            $service = app(Migrations::class);
            $this->actingAs($user);
            $t = $service->create($user, ['name' => 'Office', 'source_profile' => 'imap', 'source_host' => 'mail.old.example', 'source_port' => 993,
                'dest_profile' => 'imap', 'dest_host' => 'mail.new.example', 'dest_port' => 993], $attested);

            return [$t, $service->saveMailbox($t, 'info@example.org', $dest, self::PASSWORD, self::PASSWORD)];
        });
    }
}
