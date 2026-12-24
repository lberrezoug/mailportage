<?php

namespace App\Console\Commands;

use App\Auth\Accounts;
use App\Models\User;
use App\Security\Vault;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

#[Signature('mailportage:customer {organisation} {name} {email} {--locale=en}')]
#[Description('Create a customer and invite its first manager')]
class CreateTenant extends Command
{
    public function handle(Accounts $accounts): int
    {
        app()->setLocale((string) $this->option('locale'));
        $keys = Vault::newTenantKeys();
        [$tenant, $user] = [(string) Str::uuid(), (string) Str::uuid()];
        $db = DB::connection('admin');
        $db->transaction(function () use ($db, $keys, $tenant, $user): void {
            $db->insert("insert into tenants (id, name, public_key, wrapped_private_key) values (?, ?, decode(?, 'base64'), decode(?, 'base64'))",
                [$tenant, $this->argument('organisation'), base64_encode($keys['public']), base64_encode($keys['wrapped'])]);
            $db->insert("insert into users (id, tenant_id, role, name, email) values (?, ?, 'manager', ?, ?)",
                [$user, $tenant, $this->argument('name'), strtolower((string) $this->argument('email'))]);
        });
        $account = $accounts->provider()->retrieveById($user);
        assert($account instanceof User);
        $accounts->sendLink($account, 'invitation');
        $this->info('Customer created, invitation sent.');

        return self::SUCCESS;
    }
}
