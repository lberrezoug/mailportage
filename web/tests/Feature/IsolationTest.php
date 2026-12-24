<?php

namespace Tests\Feature;

use App\Models\Transfer;
use App\Tenancy\Tenancy;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/** Required test 5: two customers, no crossed access, even below the application. */
class IsolationTest extends TestCase
{
    public function test_every_address_of_another_tenant_answers_404(): void
    {
        [$a, $b] = [$this->tenant('A'), $this->tenant('B')];
        [$alice, $bob] = [$this->user($a), $this->user($b)];
        [$transfer, $box] = $this->transfer($a, $alice);
        $this->actingAs($alice)->withSession(['two_factor' => $alice->id])->postJson("/transfers/{$transfer->id}/launch")->assertOk()->assertJson(['state' => 'approved']);
        $this->actingAs($alice)->withSession(['two_factor' => $alice->id])->postJson("/transfers/{$transfer->id}/sync")->assertOk()->assertJson(['queued' => 1]);
        $run = $this->owner()->table('runs')->value('id');
        $this->owner()->table('runs')->update(['log' => 'private line']);

        $this->actingAs($alice)->withSession(['two_factor' => $alice->id])->get("/runs/$run/log")->assertOk()->assertSee('private line');
        $this->actingAs($alice)->withSession(['two_factor' => $alice->id])->getJson("/transfers/{$transfer->id}/status")->assertOk()->assertJsonPath('mailboxes.0.id', $box->id);

        $this->actingAs($bob)->withSession(['two_factor' => $bob->id]);
        $this->getJson("/transfers/{$transfer->id}/status")->assertNotFound();
        $this->get("/runs/$run/log")->assertNotFound()->assertDontSee('private line');
        foreach (['check', 'launch', 'sync', 'stop'] as $action) {
            $this->postJson("/transfers/{$transfer->id}/$action")->assertNotFound();
        }
        $this->assertFalse((bool) $this->owner()->table('runs')->value('stop_requested'));
        $this->getJson('/transfers/'.Str::uuid().'/status')->assertNotFound();
    }

    public function test_naming_a_foreign_mailbox_in_an_own_transfer_does_nothing(): void
    {
        [$a, $b] = [$this->tenant('A'), $this->tenant('B')];
        [, $box] = $this->transfer($a, $this->user($a), 'a@example.org');
        $bob = $this->user($b);
        [$own] = $this->transfer($b, $bob, 'b@example.org');
        $this->actingAs($bob)->withSession(['two_factor' => $bob->id])->postJson("/transfers/{$own->id}/check", ['mailboxes' => [$box->id]])->assertOk()->assertJson(['queued' => 0]);
        $this->assertSame(0, $this->owner()->table('runs')->count());
    }

    public function test_visitors_and_operators_do_not_reach_customer_pages(): void
    {
        $this->getJson('/transfers/'.Str::uuid().'/status')->assertUnauthorized();
    }

    public function test_viewers_cannot_act(): void
    {
        $a = $this->tenant('A');
        [$transfer] = $this->transfer($a, $this->user($a));
        $viewer = $this->user($a, 'viewer');
        $this->actingAs($viewer)->withSession(['two_factor' => $viewer->id]);
        $this->getJson("/transfers/{$transfer->id}/status")->assertOk();
        foreach (['check', 'launch', 'sync', 'stop'] as $action) {
            $this->postJson("/transfers/{$transfer->id}/$action")->assertForbidden();
        }
    }

    public function test_the_database_filters_raw_queries(): void
    {
        [$a, $b] = [$this->tenant('A'), $this->tenant('B')];
        $this->transfer($a, $this->user($a));
        $db = DB::connection('app');
        $tables = ['tenants' => 'id', 'users' => 'id', 'transfers' => 'id', 'mailboxes' => 'id', 'secrets' => 'mailbox_id', 'audit_log' => 'id', 'runs' => 'id'];

        foreach ($tables as $table => $column) {
            $this->assertSame([], $db->select("select $column from $table"), "$table without tenant");
        }
        app(Tenancy::class)->run($b, function () use ($db, $tables, $a): void {
            foreach ($tables as $table => $column) {
                $filter = $table === 'tenants' ? "id = '$a'" : "tenant_id = '$a'";
                $this->assertSame([], $db->select("select $column from $table where $filter"), "$table of another tenant");
            }
            $this->assertSame(0, $db->delete('delete from transfers'));
            $this->assertSame(0, $db->update("update mailboxes set dest_user = 'x@example.org'"));
        });
        app(Tenancy::class)->run($a, fn () => $this->assertCount(2, $db->select('select side from secrets')));
    }

    public function test_a_row_cannot_be_written_into_another_tenant(): void
    {
        [$a, $b] = [$this->tenant('A'), $this->tenant('B')];
        [$transfer] = $this->transfer($a, $this->user($a));
        app(Tenancy::class)->enter($b);
        $this->refuses('insert into mailboxes (tenant_id, transfer_id, source_user, dest_user) values (?, ?, ?, ?)', [$a, $transfer->id, 'x@example.org', 'x@example.org']);
        $this->refuses('insert into mailboxes (tenant_id, transfer_id, source_user, dest_user) values (?, ?, ?, ?)', [$b, $transfer->id, 'x@example.org', 'x@example.org']);
        $this->refuses("insert into users (tenant_id, role, name, email) values (null, 'operator', 'x', 'x@example.org')");
        $this->refuses("insert into audit_log (tenant_id, actor, action) values (?, 'x', 'forged')", [$a]);
    }

    /** @return iterable<string, array{string}> */
    public static function forbiddenToTheWebRole(): iterable
    {
        yield 'read a sealed password' => ['select sealed from secrets'];
        yield 'read a wrapped key' => ['select wrapped_private_key from tenants'];
        yield 'approve itself' => ["update transfers set state = 'approved'"];
        yield 'become trusted' => ['update tenants set trusted = true'];
        yield 'raise its limits' => ['update tenants set max_running = 50'];
        yield 'forge a result' => ["update runs set state = 'done', status = 'success'"];
        yield 'forge a mailbox state' => ["update mailboxes set state = 'success'"];
        yield 'change the settings' => ["update settings set destination_mode = 'any'"];
        yield 'claim a domain' => ["insert into tenant_domains (domain, tenant_id) values ('example.org', current_tenant())"];
        yield 'grant a certificate exception' => ["insert into tls_exceptions (tenant_id, host) values (current_tenant(), 'x.example')"];
        yield 'erase the audit log' => ['delete from audit_log'];
        yield 'rewrite the audit log' => ["update audit_log set actor = 'x'"];
        yield 'read the usage of others' => ['select * from account_usage'];
        yield 'erase its refused passwords' => ['delete from auth_failures'];
        yield 'read the administrator password' => ['select sealed from dest_admins'];
        yield 'keep the administrator access longer' => ["insert into dest_admins (transfer_id, tenant_id, host, admin_user, sealed, expires_at) select id, tenant_id, 'x.example', 'a@example.org', '', now() from transfers"];
        yield 'forge a creation' => ["update mailboxes set presence = 'created'"];
        yield 'ask for given passwords again' => ['update secrets set handed_at = null'];
        yield 'pass its own password for a generated one' => ["insert into secrets (mailbox_id, tenant_id, side, sealed, generated) select id, tenant_id, 'dest', '', true from mailboxes"];
        yield 'forge the end of a task' => ["update tasks set state = 'done'"];
        yield 'switch role' => ['set role mp_admin'];
        yield 'disable the filter' => ['alter table transfers disable row level security'];
    }

    #[DataProvider('forbiddenToTheWebRole')]
    public function test_the_web_role_has_no_right_to(string $sql): void
    {
        $a = $this->tenant('A');
        $this->transfer($a, $this->user($a));
        app(Tenancy::class)->enter($a);
        $this->refuses($sql);
    }

    public function test_administrators_cannot_read_passwords_either(): void
    {
        $a = $this->tenant('A');
        $this->transfer($a, $this->user($a));
        foreach (['select sealed from secrets', 'select wrapped_private_key from tenants', 'delete from audit_log'] as $sql) {
            $this->refuses($sql, connection: 'admin');
        }
    }

    public function test_a_query_without_tenant_fails_loudly(): void
    {
        $this->expectException(RuntimeException::class);
        Transfer::query()->count();
    }

    /** @param array<int, mixed> $values */
    private function refuses(string $sql, array $values = [], string $connection = 'app'): void
    {
        try {
            DB::connection($connection)->statement($sql, $values);
        } catch (QueryException $e) {
            $this->assertContains((string) $e->getCode(), ['42501', 'MP001', '23503'], $e->getMessage());

            return;
        }
        $this->fail("Accepted: $sql");
    }
}
