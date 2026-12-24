<?php

namespace App\Admin;

use App\Auth\Accounts;
use App\Models\User;
use App\Security\Audit;
use App\Security\Vault;
use App\Tenancy\Tenancy;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

final class Customers
{
    private const COLUMNS = 'c.id, c.name, c.status, c.max_running, c.max_mailboxes, c.secret_days, c.always_approve, c.trusted, c.created_at';

    public function __construct(private readonly Tenancy $tenancy, private readonly Audit $audit, private readonly Accounts $accounts) {}

    /** @return list<stdClass> */
    public function all(string $search): array
    {
        return DB::connection('admin')->select('select '.self::COLUMNS.", (select count(*) from transfers t where t.tenant_id = c.id) migrations,
            (select count(*) from mailboxes m where m.tenant_id = c.id) mailboxes, (select count(*) from runs r where r.tenant_id = c.id and r.state = 'running') running
            from tenants c where strpos(lower(c.name), lower(?)) > 0 or exists (select 1 from users u where u.tenant_id = c.id and strpos(u.email, lower(?)) > 0)
            order by c.name, c.id", [$search, $search]);
    }

    public function find(string $id): stdClass
    {
        return DB::connection('admin')->selectOne('select '.self::COLUMNS.' from tenants c where c.id = ?', [$id]) ?? abort(404);
    }

    /** @return string|null identifier, or null when the address already has an account */
    public function create(string $organisation, string $name, string $email): ?string
    {
        $keys = Vault::newTenantKeys();
        [$tenant, $user] = [(string) Str::uuid(), (string) Str::uuid()];
        $db = DB::connection('admin');
        try {
            $db->transaction(function () use ($db, $keys, $tenant, $user, $organisation, $name, $email): void {
                $db->insert("insert into tenants (id, name, public_key, wrapped_private_key) values (?, ?, decode(?, 'base64'), decode(?, 'base64'))",
                    [$tenant, $organisation, base64_encode($keys['public']), base64_encode($keys['wrapped'])]);
                $db->insert("insert into users (id, tenant_id, role, name, email, language) values (?, ?, 'manager', ?, ?, ?)", [$user, $tenant, $name, strtolower($email), app()->getLocale()]);
            });
        } catch (UniqueConstraintViolationException) {
            return null;
        }
        $this->accounts->sendLink($this->user($tenant, $user), 'invitation');
        $this->record($tenant, 'customer.created');

        return $tenant;
    }

    /** @param array{name: string, max_running: int, max_mailboxes: int, secret_days: int, always_approve: bool} $data */
    public function update(string $id, array $data): void
    {
        DB::connection('admin')->table('tenants')->where('id', $id)->update($data);
        $this->record($id, 'customer.limits_changed', $data);
    }

    /** A suspended customer is signed out, and its copies stop within seconds. */
    public function suspend(string $id, bool $suspended): void
    {
        DB::connection('admin')->table('tenants')->where('id', $id)->update(['status' => $suspended ? 'suspended' : 'active']);
        if ($suspended) {
            DB::connection('app')->table('sessions')->whereIn('user_id', $this->users($id)->pluck('id'))->delete();
        }
        $this->record($id, $suspended ? 'customer.suspended' : 'customer.resumed');
    }

    /** @return Collection<int, User> */
    public function users(string $id): Collection
    {
        return collect(DB::connection('admin')->select('select * from users where tenant_id = ? order by created_at', [$id]))
            ->map(fn (stdClass $u): User => (new User)->newFromBuilder((array) $u));
    }

    public function user(string $tenant, string $id): User
    {
        return $this->users($tenant)->firstWhere('id', $id) ?? abort(404);
    }

    public function invite(string $tenant, string $name, string $email, string $role): bool
    {
        $id = (string) Str::uuid();
        try {
            DB::connection('admin')->insert('insert into users (id, tenant_id, role, name, email, language) values (?, ?, ?, ?, ?, ?)', [$id, $tenant, $role, $name, strtolower($email), app()->getLocale()]);
        } catch (UniqueConstraintViolationException) {
            return false;
        }
        $this->accounts->sendLink($this->user($tenant, $id), 'invitation');
        $this->record($tenant, 'user.invited', ['email' => strtolower($email), 'role' => $role], $id);

        return true;
    }

    public function inviteAgain(string $tenant, string $id): User
    {
        $user = $this->user($tenant, $id);
        abort_if($user->password !== null, 404);
        $this->accounts->sendLink($user, 'invitation');
        $this->record($tenant, 'user.invited_again', ['email' => $user->email], $id);

        return $user;
    }

    public function resetTwoFactor(string $tenant, string $id): User
    {
        $user = $this->user($tenant, $id);
        abort_if($user->totp_confirmed_at === null, 404);
        $this->accounts->resetTwoFactor($user);
        $this->record($tenant, 'user.two_factor_reset', ['email' => $user->email], $id);

        return $user;
    }

    /** @return list<stdClass> */
    public function transfers(string $id): array
    {
        return DB::connection('admin')->select('select t.id, t.name, t.state, t.source_host, t.dest_host, t.created_at, count(m.id) accounts,
            count(m.id) filter (where m.state in (\'success\', \'warnings\')) finished, count(m.id) filter (where m.state = \'failed\') failed
            from transfers t left join mailboxes m on m.transfer_id = t.id where t.tenant_id = ? group by t.id order by t.created_at desc', [$id]);
    }

    /** @return list<string> */
    public function domains(string $id): array
    {
        return array_column(DB::connection('admin')->select('select domain from tenant_domains where tenant_id = ? order by domain', [$id]), 'domain');
    }

    /** @return bool false when another customer holds the domain */
    public function addDomain(string $id, string $domain): bool
    {
        DB::connection('admin')->insert('insert into tenant_domains (domain, tenant_id) values (?, ?) on conflict do nothing', [$domain, $id]);
        if (! in_array($domain, $this->domains($id), true)) {
            return false;
        }
        $this->record($id, 'customer.domain_added', ['domain' => $domain]);

        return true;
    }

    public function removeDomain(string $id, string $domain): void
    {
        DB::connection('admin')->delete('delete from tenant_domains where tenant_id = ? and domain = ?', [$id, $domain]);
        $this->record($id, 'customer.domain_removed', ['domain' => $domain]);
    }

    /** @return list<string> */
    public function exceptions(string $id): array
    {
        return array_column(DB::connection('admin')->select('select host from tls_exceptions where tenant_id = ? order by host', [$id]), 'host');
    }

    public function allowCertificate(string $id, string $host, User $by): void
    {
        DB::connection('admin')->insert('insert into tls_exceptions (tenant_id, host, granted_by) values (?, ?, ?) on conflict do nothing', [$id, $host, $by->id]);
        $this->record($id, 'customer.certificate_accepted', ['host' => $host]);
    }

    public function refuseCertificate(string $id, string $host): void
    {
        DB::connection('admin')->delete('delete from tls_exceptions where tenant_id = ? and host = ?', [$id, $host]);
        $this->record($id, 'customer.certificate_refused', ['host' => $host]);
    }

    /** @param array<string, scalar> $details */
    private function record(string $tenant, string $action, array $details = [], ?string $target = null): void
    {
        $this->tenancy->run($tenant, fn () => $this->audit->record($action, $target ?? $tenant, $details));
    }
}
