<?php

namespace Tests\Feature;

use App\Mail\AccountLink;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Pages of the service itself. */
class AdminTest extends TestCase
{
    private User $root;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->owner()->statement("update settings set product_name = '', operator_name = '', max_running = 10, max_per_host = 5, max_memory_mb = 6144, tenant_memory_percent = 50, errors_before_hold = 10");
        $this->owner()->statement('delete from host_limits');
        $this->owner()->statement("insert into host_limits values ('imap.gmail.com', 1000), ('outlook.office365.com', 1000)");
        $id = (string) Str::uuid();
        $this->owner()->insert("insert into users (id, role, name, email, password, totp_confirmed_at) values (?, 'operator', 'Root', 'root@example.org', 'x', now())", [$id]);
        $this->root = auth()->getProvider()->retrieveById($id);
        $this->signIn($this->root);
    }

    private function signIn(User $user): void
    {
        $this->actingAs($user)->withSession(['two_factor' => $user->id, 'language' => 'fr']);
    }

    /** @return array{0: string, 1: User, 2: string} tenant, manager, transfer waiting for an approval */
    private function waiting(string $name = 'Acme'): array
    {
        $tenant = $this->tenant($name, trusted: false);
        $user = $this->user($tenant);
        [$t, $box] = $this->transfer($tenant, $user, Str::random(8).'@example.org');
        $this->owner()->table('mailboxes')->where('id', $box->id)->update(['state' => 'ready', 'messages' => 1200, 'bytes' => 3_000_000_000, 'source_host' => 'other.old.example']);
        $this->signIn($user);
        $this->post("/migrations/{$t->id}/launch")->assertSessionHasNoErrors();
        $this->signIn($this->root);

        return [$tenant, $user, $t->id];
    }

    private function audited(string $action): ?object
    {
        return $this->owner()->table('audit_log')->where('action', $action)->orderByDesc('id')->first();
    }

    public function test_nobody_else_reaches_these_pages(): void
    {
        $tenant = $this->tenant('Acme');
        $id = (string) Str::uuid();
        $routes = array_filter(Route::getRoutes()->getRoutes(), fn ($r): bool => str_starts_with($r->uri(), 'admin'));
        $this->assertGreaterThan(20, count($routes));
        $call = function () use ($routes, $id): array {
            $out = [];
            foreach ($routes as $r) {
                foreach (array_diff($r->methods(), ['HEAD']) as $m) {
                    $out[] = $this->call($m, '/'.preg_replace('/\{\w+\}/', $id, $r->uri()))->getStatusCode();
                }
            }

            return array_values(array_unique($out));
        };
        foreach (['manager', 'viewer'] as $role) {
            $this->signIn($this->user($tenant, $role));
            $this->assertSame([404], $call(), $role);
        }
        // A password alone is not enough for an operator either.
        $this->actingAs($this->root)->withSession(['two_factor' => null]);
        $this->assertSame([302], $call());
        auth()->logout();
        $this->assertSame([302], $call());
        $this->get('/admin')->assertRedirect('/login');
    }

    public function test_the_first_administrator_and_where_each_one_lands(): void
    {
        $this->artisan('mailportage:operator', ['name' => 'Zoe', 'email' => 'Zoe@example.org'])->assertSuccessful();
        Mail::assertSent(AccountLink::class, fn (AccountLink $m): bool => $m->hasTo('zoe@example.org'));
        $this->artisan('mailportage:operator', ['name' => 'Zoe', 'email' => 'zoe@example.org'])->assertFailed();
        $this->get('/')->assertRedirect('/admin');
        $this->get('/migrations')->assertNotFound();
        $this->signIn($this->user($this->tenant('Acme')));
        $this->get('/')->assertRedirect('/migrations');
    }

    public function test_an_approval_covers_what_was_shown(): void
    {
        [$tenant, $user, $id] = $this->waiting();
        $this->get('/admin')->assertOk()->assertSee('1 migration attend votre validation')->assertSee('mail.old.example, other.old.example')->assertSee('mail.new.example');
        $this->get("/admin/migrations/$id")->assertOk()->assertSee('other.old.example')->assertSee('Autorisation confirmée par');
        $version = $this->owner()->selectOne('select updated_at::text v from transfers where id = ?', [$id])->v;
        $this->owner()->update('update transfers set updated_at = clock_timestamp() where id = ?', [$id]);
        $this->post("/admin/migrations/$id/approve", ['version' => $version])->assertSessionHasErrors('version');
        $this->assertSame('awaiting_approval', $this->owner()->table('transfers')->value('state'));

        $version = $this->owner()->selectOne('select updated_at::text v from transfers where id = ?', [$id])->v;
        $this->post("/admin/migrations/$id/approve", ['version' => $version])->assertSessionHasNoErrors()->assertRedirect('/admin');
        $this->assertSame('approved', $this->owner()->table('transfers')->value('state'));
        $this->assertTrue((bool) $this->owner()->table('tenants')->where('id', $tenant)->value('trusted'));
        $trace = $this->audited('transfer.approved');
        $this->assertSame([$tenant, 'root@example.org', $id], [$trace->tenant_id, $trace->actor, $trace->target]);
        $this->get('/admin')->assertDontSee('attend votre validation');
    }

    public function test_a_refusal_is_explained_to_the_customer(): void
    {
        [, $user, $id] = $this->waiting();
        $this->post("/admin/migrations/$id/refuse", [])->assertSessionHasErrors('note');
        $this->post("/admin/migrations/$id/refuse", ['note' => 'Précisez <b>le contrat</b>'])->assertRedirect('/admin');
        $this->post("/admin/migrations/$id/refuse", ['note' => 'x'])->assertNotFound();
        $this->assertFalse((bool) $this->owner()->table('mailboxes')->value('wanted'));
        $this->signIn($user);
        $this->get("/migrations/$id/results")->assertOk()->assertSee('pas validé cette migration')->assertSee('Précisez <b>le contrat</b>');
        $this->post("/migrations/$id/launch")->assertSessionHasNoErrors();
        $this->assertSame('awaiting_approval', $this->owner()->table('transfers')->value('state'));
        $this->get("/migrations/$id/results")->assertDontSee('pas validé cette migration');
        $this->signIn($this->root);
        $this->get('/admin')->assertSee('Refusée auparavant');

        // Trusted since then for another migration: what was refused still needs a review.
        $this->post("/admin/migrations/$id/refuse", ['note' => 'non']);
        $this->owner()->update('update tenants set trusted = true');
        $this->signIn($user);
        $this->post("/migrations/$id/launch")->assertSessionHasNoErrors();
        $this->assertSame('awaiting_approval', $this->owner()->table('transfers')->value('state'));
    }

    public function test_one_customer_cannot_flood_the_list(): void
    {
        [$tenant, $user, $id] = $this->waiting();
        $this->owner()->insert("insert into transfers (tenant_id, name, source_profile, source_host, source_port, dest_profile, dest_host, dest_port, state, attested_at)
            select ?, 'More ' || g, 'imap', 'a.example', 993, 'imap', 'b.example', 993, 'awaiting_approval', now() from generate_series(1, 20) g", [$tenant]);
        $this->signIn($user);
        $this->postJson("/transfers/$id/launch")->assertStatus(422)->assertJson(['error' => 'too_many_waiting']);
        $this->signIn($this->root);
        $this->get('/admin')->assertSee('More 20');
        $this->owner()->update("update tenants set status = 'suspended'");
        $this->get('/admin')->assertDontSee('More 20');
    }

    public function test_supervision_stops_and_holds(): void
    {
        [$tenant, , $id] = $this->waiting();
        $this->owner()->update("update transfers set state = 'approved'");
        $this->owner()->select('select queue_waiting()');
        $this->owner()->update("update runs set state = 'running', started_at = now()");
        $this->owner()->update("update mailboxes set state = 'running'");
        $this->owner()->insert("insert into host_health (tenant_id, host, errors, hold_until) values (?, 'mail.new.example', 10, now() + interval '10 minutes')", [$tenant]);
        $this->owner()->statement('insert into runner_status (id, heartbeat_at) values (true, now()) on conflict (id) do update set heartbeat_at = now()');
        $this->get('/admin')->assertOk()->assertSee('Le service fonctionne')->assertSee('Acme')->assertSee('1 en cours, 0 en attente')->assertSee('Serveurs mis en attente');
        $this->owner()->update("update runner_status set heartbeat_at = now() - interval '5 minutes'");
        $this->get('/admin')->assertSee('ne répond plus');

        $this->post('/admin/release', ['customer' => $tenant, 'host' => 'mail.new.example'])->assertRedirect('/admin');
        $this->get('/admin')->assertDontSee('Serveurs mis en attente');
        $this->post("/admin/migrations/$id/stop")->assertRedirect();
        $this->assertTrue((bool) $this->owner()->table('runs')->value('stop_requested'));
        $this->assertSame($tenant, $this->audited('run.stop_requested')->tenant_id);

        $this->owner()->update('update runs set stop_requested = false');
        $this->post('/admin/emergency-stop')->assertRedirect('/admin');
        $this->assertTrue((bool) $this->owner()->table('runs')->value('stop_requested'));
        $this->assertTrue((bool) $this->owner()->table('settings')->value('paused'));
        $this->post('/admin/pause', ['paused' => '0']);
        $this->assertFalse((bool) $this->owner()->table('settings')->value('paused'));
        $this->assertNotNull($this->audited('service.emergency_stop'));
    }

    public function test_customers_from_creation_to_suspension(): void
    {
        $new = ['organisation' => 'Clinique', 'name' => 'Nadia', 'email' => 'Nadia@example.org'];
        $this->post('/admin/customers', $new)->assertSessionHasNoErrors();
        $id = $this->owner()->table('tenants')->where('name', 'Clinique')->value('id');
        Mail::assertSent(AccountLink::class, fn (AccountLink $m): bool => $m->hasTo('nadia@example.org'));
        $this->post('/admin/customers', ['organisation' => 'Autre'] + $new)->assertSessionHasErrors('email');
        $this->assertSame(1, $this->owner()->table('tenants')->count());
        $this->get('/admin/customers')->assertOk()->assertSee('Clinique');
        $this->get('/admin/customers?q=NADIA')->assertSee('Clinique');
        $this->get('/admin/customers?q=zzz')->assertDontSee('Clinique');

        $page = "/admin/customers/$id";
        $this->get($page)->assertOk()->assertSee('nadia@example.org')->assertSee('Client créé');
        $limits = ['name' => 'Clinique 2', 'max_running' => 8, 'max_mailboxes' => 250, 'secret_days' => 10];
        $this->post($page, $limits + ['always_approve' => '1'])->assertSessionHasNoErrors();
        $row = $this->owner()->table('tenants')->first();
        $this->assertSame(['Clinique 2', 8, 250, 10, true], [$row->name, $row->max_running, $row->max_mailboxes, $row->secret_days, $row->always_approve]);
        $this->post($page, ['max_running' => 0] + $limits)->assertSessionHasErrors('max_running');

        $user = $this->user($id);
        $this->owner()->insert("insert into sessions (id, user_id, payload, last_activity) values ('s1', ?, '', 0)", [$user->id]);
        $this->post("$page/status", ['suspended' => '1'])->assertRedirect($page);
        $this->assertSame(['suspended', 0], [$this->owner()->table('tenants')->value('status'), $this->owner()->table('sessions')->where('id', 's1')->count()]);
        $this->assertNull(auth()->getProvider()->retrieveById($user->id));
        $this->post("$page/status", ['suspended' => '0']);
        $this->assertNotNull(auth()->getProvider()->retrieveById($user->id));
        $this->get('/admin/customers/'.Str::uuid())->assertNotFound();
    }

    public function test_domains_certificates_and_users_of_a_customer(): void
    {
        [$a, $b] = [$this->tenant('A'), $this->tenant('B')];
        $this->post("/admin/customers/$a/domains", ['domain' => 'Example.ORG '])->assertSessionHasNoErrors();
        $this->assertSame('example.org', $this->owner()->table('tenant_domains')->value('domain'));
        $this->post("/admin/customers/$b/domains", ['domain' => 'example.org'])->assertSessionHasErrors('domain');
        $this->post("/admin/customers/$b/domains", ['domain' => 'not a domain'])->assertSessionHasErrors('domain');
        $this->delete("/admin/customers/$b/domains", ['domain' => 'example.org']);
        $this->assertSame(1, $this->owner()->table('tenant_domains')->count());
        $this->delete("/admin/customers/$a/domains", ['domain' => 'example.org']);
        $this->assertSame(0, $this->owner()->table('tenant_domains')->count());

        $this->post("/admin/customers/$a/certificates", ['host' => '10.0.0.1'])->assertSessionHasErrors('host');
        $this->post("/admin/customers/$a/certificates", ['host' => 'mail.old.example'])->assertSessionHasNoErrors();
        $row = $this->owner()->table('tls_exceptions')->first();
        $this->assertSame([$a, 'mail.old.example', $this->root->id], [$row->tenant_id, $row->host, $row->granted_by]);
        $this->delete("/admin/customers/$a/certificates", ['host' => 'mail.old.example']);
        $this->assertSame(0, $this->owner()->table('tls_exceptions')->count());

        $this->post("/admin/customers/$a/users", ['name' => 'Kim', 'email' => 'kim@example.org', 'role' => 'viewer'])->assertSessionHasNoErrors();
        $this->post("/admin/customers/$a/users", ['name' => 'Kim', 'email' => 'kim2@example.org', 'role' => 'operator'])->assertSessionHasErrors('role');
        $kim = $this->owner()->table('users')->where('email', 'kim@example.org')->first();
        $this->assertSame([$a, 'viewer'], [$kim->tenant_id, $kim->role]);
        $this->post("/admin/customers/$b/users/{$kim->id}/invitation")->assertNotFound();
        $this->post("/admin/customers/$a/users/{$kim->id}/invitation")->assertRedirect();
        $this->post("/admin/customers/$a/users/{$kim->id}/two-factor")->assertNotFound();
        $user = $this->user($a);
        $this->post("/admin/customers/$a/users/{$user->id}/two-factor")->assertRedirect();
        $this->assertNull($this->owner()->table('users')->where('id', $user->id)->value('totp_confirmed_at'));
        $this->assertSame($user->id, $this->audited('user.two_factor_reset')->target);
    }

    public function test_settings(): void
    {
        $good = ['product_name' => 'Mail Movers', 'operator_name' => 'Example Hosting', 'destination_mode' => 'own', 'own_hosts' => "Mail.One.example\r\n\r\nmail.two.example", 'max_running' => 20,
            'max_per_host' => 6, 'max_memory_mb' => 9000, 'tenant_memory_percent' => 100, 'errors_before_hold' => 4, 'host_limits' => "imap.gmail.com 500\nmail.one.example 12"];
        $this->get('/admin/settings')->assertOk()->assertSee('imap.gmail.com 1000');
        $this->post('/admin/settings', ['own_hosts' => ''] + $good)->assertSessionHasErrors('own_hosts');
        $this->post('/admin/settings', ['own_hosts' => '10.0.0.1'] + $good)->assertSessionHasErrors('own_hosts');
        $this->post('/admin/settings', ['host_limits' => 'mail.one.example many'] + $good)->assertSessionHasErrors('host_limits');
        $this->assertSame(10, $this->owner()->table('settings')->value('max_running'));
        $this->post('/admin/settings', $good)->assertSessionHasNoErrors();
        $row = $this->owner()->table('settings')->first();
        $this->assertSame(['own', '{mail.one.example,mail.two.example}', 20, 9000, 100, 4], [$row->destination_mode, $row->own_hosts, $row->max_running, $row->max_memory_mb, $row->tenant_memory_percent, $row->errors_before_hold]);
        $this->assertSame(['imap.gmail.com' => 500, 'mail.one.example' => 12], $this->owner()->table('host_limits')->orderBy('host')->pluck('max_running', 'host')->all());
        $this->get('/admin/settings')->assertSee('Mail Movers')->assertSee("mail.one.example\nmail.two.example");
        auth()->logout();
        $this->get('/login')->assertSee('Mail Movers')->assertSee('Proposé par Example Hosting');
    }

    public function test_the_audit_log_can_be_searched_and_read_in_order(): void
    {
        [$a, $b] = [$this->tenant('Alpha'), $this->tenant('Beta')];
        foreach (range(1, 60) as $i) {
            $this->owner()->insert("insert into audit_log (tenant_id, actor, action, details) values (?, 'p$i@example.org', 'user.invited', '{\"role\":\"viewer\"}')", [$i % 2 ? $a : $b]);
        }
        $this->owner()->insert("insert into audit_log (tenant_id, actor, action) values (?, '<script>x</script>', 'something.new')", [$a]);
        $page = (string) $this->get('/admin/journal')->assertOk()->assertSee('something.new')->assertSee('Utilisateur invité')->assertSee('rôle : lecteur')->assertDontSee('<script>x', false)->assertDontSee('p2@example.org')->getContent();
        preg_match('/before=(\d+)/', $page, $m);
        $this->get("/admin/journal?before={$m[1]}")->assertSee('p2@example.org')->assertDontSee('p60@example.org');
        $this->get('/admin/journal?q=beta')->assertSee('p60@example.org')->assertDontSee('p59@example.org');
        $this->get("/admin/customers/$b")->assertSee('p60@example.org')->assertDontSee('p59@example.org');
    }

    public function test_no_secret_is_within_reach_and_every_action_has_words(): void
    {
        [$tenant] = $this->waiting();
        foreach (['/admin', '/admin/customers', "/admin/customers/$tenant", '/admin/journal', '/admin/settings'] as $url) {
            $this->assertStringNotContainsString(self::PASSWORD, html_entity_decode((string) $this->get($url)->assertOk()->getContent()));
        }
        foreach (['update mailboxes set wanted = true', 'select sealed from dest_admins', 'update audit_log set actor = \'x\'', 'delete from audit_log'] as $sql) {
            try {
                DB::connection('admin')->statement($sql);
                $this->fail("Accepted: $sql");
            } catch (QueryException $e) {
                $this->assertSame('42501', (string) $e->getCode());
            }
        }
        $code = implode("\n", array_map('file_get_contents', [...glob(app_path('*/*.php')), ...glob(app_path('*/*/*.php')), ...glob(app_path('*/*/*/*.php')), base_path('../internal/queue/tasks.go')]));
        preg_match_all("/(?<!__\()(?<!trans_choice\()'((?:account|transfer|import|run|mailbox|microsoft|destination|user|customer|server|service)\\.[a-z_]+)'/", $code, $m);
        $this->assertGreaterThan(35, count(array_unique($m[1])));
        foreach (['en', 'fr'] as $language) {
            foreach (array_unique($m[1]) as $action) {
                $this->assertTrue(Lang::hasForLocale('audit.'.str_replace('.', '_', $action), $language), "$language $action");
            }
        }
    }
}
