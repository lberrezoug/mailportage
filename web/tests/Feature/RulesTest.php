<?php

namespace Tests\Feature;

use App\Exceptions\RuleBroken;
use App\Models\Mailbox;
use App\Models\Transfer;
use App\Models\User;
use App\Security\ServerName;
use App\Security\Vault;
use App\Services\Migrations;
use App\Tenancy\Tenancy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class RulesTest extends TestCase
{
    private function ownServersOnly(): void
    {
        DB::connection('admin')->update("update settings set destination_mode = 'own', own_hosts = '{mail.new.example}'");
    }

    private function giveDomain(string $tenant, string $domain): void
    {
        DB::connection('admin')->insert('insert into tenant_domains (domain, tenant_id) values (?, ?)', [$domain, $tenant]);
    }

    private function refused(string $code, callable $work): void
    {
        try {
            $work();
        } catch (RuleBroken $e) {
            $this->assertSame($code, $e->getMessage());

            return;
        }
        $this->fail("Expected $code");
    }

    /** Required test 6. */
    public function test_a_mailbox_of_a_foreign_domain_is_refused(): void
    {
        $this->ownServersOnly();
        [$a, $b] = [$this->tenant('A'), $this->tenant('B')];
        $this->giveDomain($a, 'example.org');
        $this->giveDomain($b, 'example.net');
        $user = $this->user($a);
        $this->transfer($a, $user, 'info@example.org');
        foreach (['info@example.net', 'info@example.com', 'info@EXAMPLE.net', 'no-domain', 'x@example.org@example.net'] as $dest) {
            $this->refused('destination_forbidden', fn () => $this->transfer($a, $user, $dest));
        }
    }

    public function test_the_domain_is_checked_again_at_launch(): void
    {
        $this->ownServersOnly();
        $a = $this->tenant('A');
        $this->giveDomain($a, 'example.org');
        $user = $this->user($a);
        [$t] = $this->transfer($a, $user);
        $this->actingAs($user)->withSession(['two_factor' => $user->id])->postJson("/transfers/{$t->id}/launch")->assertOk();
        DB::connection('admin')->delete("delete from tenant_domains where domain = 'example.org'");
        $this->postJson("/transfers/{$t->id}/sync")->assertStatus(422)->assertJson(['error' => 'destination_forbidden']);
    }

    public function test_in_open_mode_a_domain_reserved_by_another_tenant_stays_refused(): void
    {
        [$a, $b] = [$this->tenant('A'), $this->tenant('B')];
        $this->giveDomain($b, 'example.net');
        $user = $this->user($a);
        $this->transfer($a, $user, 'anyone@example.com');
        $this->refused('destination_forbidden', fn () => $this->transfer($a, $user, 'info@example.net'));
        // Once a tenant has a list of domains, only those are accepted.
        $this->giveDomain($a, 'example.org');
        $this->transfer($a, $user, 'info@example.org');
        $this->refused('destination_forbidden', fn () => $this->transfer($a, $user, 'someone@example.com'));
    }

    public function test_a_server_outside_the_service_is_refused_in_own_mode(): void
    {
        DB::connection('admin')->update("update settings set destination_mode = 'own', own_hosts = '{mail.other.example}'");
        $a = $this->tenant('A');
        $this->giveDomain($a, 'example.org');
        $this->refused('destination_forbidden', fn () => $this->transfer($a, $this->user($a)));
    }

    public function test_a_transfer_needs_attestation_then_approval(): void
    {
        $a = $this->tenant('A', trusted: false);
        $user = $this->user($a);
        [$t] = $this->transfer($a, $user, attested: false);
        $this->actingAs($user)->withSession(['two_factor' => $user->id])->postJson("/transfers/{$t->id}/check")->assertStatus(422)->assertJson(['error' => 'not_attested']);

        [$t] = $this->transfer($a, $user, 'second@example.org');
        $this->postJson("/transfers/{$t->id}/check")->assertOk()->assertJson(['queued' => 1]);
        $this->owner()->table('runs')->delete();
        $this->postJson("/transfers/{$t->id}/launch")->assertOk()->assertJson(['state' => 'awaiting_approval']);
        $this->postJson("/transfers/{$t->id}/sync")->assertStatus(422)->assertJson(['error' => 'not_approved']);
        DB::connection('admin')->update("update transfers set state = 'approved' where id = ?", [$t->id]);
        $this->postJson("/transfers/{$t->id}/sync")->assertOk()->assertJson(['queued' => 1]);
        $this->postJson("/transfers/{$t->id}/sync")->assertOk()->assertJson(['queued' => 0]);
    }

    public function test_passwords_cannot_be_guessed_through_the_service(): void
    {
        [$a, $b] = [$this->tenant('A'), $this->tenant('B')];
        [$alice, $bob] = [$this->user($a), $this->user($b)];
        [$t] = $this->transfer($a, $alice);
        $fail = fn (string $user, string $tenant) => $this->owner()->insert("insert into auth_failures (account, tenant_id) values (account_key('dest', 'mail.new.example', ?), ?)", [$user, $tenant]);
        foreach (range(1, 5) as $_) {
            $fail('INFO@example.org', $a);
        }
        $this->actingAs($alice)->withSession(['two_factor' => $alice->id])->postJson("/transfers/{$t->id}/check")->assertStatus(422)->assertJson(['error' => 'too_many_attempts']);
        // The mistakes of one customer do not stop another one...
        [$u] = $this->transfer($b, $bob);
        $this->actingAs($bob)->withSession(['two_factor' => $bob->id])->postJson("/transfers/{$u->id}/check")->assertOk()->assertJson(['queued' => 1]);
        $this->owner()->table('runs')->delete();
        // ...but an attack from several customers stops.
        foreach (range(1, 5) as $i) {
            $c = $this->tenant("C$i");
            foreach (range(1, 3) as $_) {
                $fail('info@example.org', $c);
            }
        }
        $this->postJson("/transfers/{$u->id}/check")->assertStatus(422)->assertJson(['error' => 'too_many_attempts']);
        // A customer who changes the target each time is stopped too.
        foreach (range(1, 30) as $i) {
            $fail("user$i@example.org", $b);
        }
        [$u] = $this->transfer($b, $bob, 'fresh@example.org');
        $this->postJson("/transfers/{$u->id}/check")->assertStatus(422)->assertJson(['error' => 'too_many_attempts']);
    }

    public function test_changing_a_server_cancels_the_approval(): void
    {
        $a = $this->tenant('A');
        $user = $this->user($a);
        [$t] = $this->transfer($a, $user);
        $this->actingAs($user)->withSession(['two_factor' => $user->id])->postJson("/transfers/{$t->id}/launch")->assertJson(['state' => 'approved']);
        app(Tenancy::class)->run($a, fn () => Transfer::query()->findOrFail($t->id)->update(['source_host' => 'other.example']));
        $this->assertSame('draft', $this->owner()->table('transfers')->value('state'));
    }

    public function test_a_suspended_tenant_and_the_mailbox_limit_are_enforced(): void
    {
        $a = $this->tenant('A');
        $user = $this->user($a);
        [$t] = $this->transfer($a, $user);
        DB::connection('admin')->update('update tenants set max_mailboxes = 1');
        $this->refused('too_many_mailboxes', fn () => $this->transfer($a, $user, 'b@example.org'));
        DB::connection('admin')->update("update tenants set status = 'suspended'");
        $this->actingAs($user)->withSession(['two_factor' => $user->id])->postJson("/transfers/{$t->id}/check")->assertStatus(422)->assertJson(['error' => 'tenant_suspended']);
    }

    /** Required test 10, database part. */
    public function test_passwords_are_sealed_and_bound_to_their_server(): void
    {
        $a = $this->tenant('A');
        [, $box] = $this->transfer($a, $this->user($a));
        $rows = $this->owner()->select("select side, encode(sealed, 'base64') s, encode(wrapped_private_key, 'base64') k from secrets s join tenants t on t.id = s.tenant_id order by side");
        $this->assertCount(2, $rows);
        $private = sodium_crypto_box_seal_open(base64_decode($rows[0]->k), $this->masterPrivate);
        $this->assertIsString($private);
        $pair = sodium_crypto_box_keypair_from_secretkey_and_publickey($private, sodium_crypto_box_publickey_from_secretkey($private));
        $hosts = ['dest' => 'mail.new.example', 'source' => 'mail.old.example'];
        foreach ($rows as $row) {
            $sealed = base64_decode($row->s);
            $this->assertStringNotContainsString(self::PASSWORD, $sealed);
            $data = json_decode((string) sodium_crypto_box_seal_open($sealed, $pair), true);
            $this->assertSame([$box->id, $row->side, $hosts[$row->side], 'info@example.org', self::PASSWORD],
                [$data['mailbox'], $data['side'], $data['host'], $data['user'], base64_decode($data['password'])]);
        }
        $dump = '';
        foreach ($this->owner()->select("select table_name t from information_schema.tables where table_schema = 'public'") as $table) {
            $dump .= json_encode($this->owner()->select("select x::text v from {$table->t} x"), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $this->assertStringContainsString('mail.old.example', $dump);
        $this->assertStringNotContainsString('s#$H', $dump);
    }

    public function test_a_new_import_keeps_the_mailbox_and_its_history(): void
    {
        $a = $this->tenant('A');
        [$t, $box] = $this->transfer($a, $this->user($a));
        app(Tenancy::class)->run($a, function () use ($t, $box): void {
            $again = app(Migrations::class)->saveMailbox($t, 'new-source@example.org', 'INFO@example.org', null, 'other');
            $this->assertSame($box->id, $again->id);
            $this->assertSame(1, Mailbox::query()->count());
        });
    }

    public function test_unusable_passwords_are_refused_without_being_shown(): void
    {
        $a = $this->tenant('A');
        [$t, $box] = $this->transfer($a, $this->user($a));
        app(Tenancy::class)->run($a, function () use ($t, $box): void {
            foreach (['', "a\nb", "a\0b", str_repeat('x', 1001)] as $bad) {
                try {
                    app(Vault::class)->store($t, $box, 'source', $bad);
                    $this->fail('accepted');
                } catch (\InvalidArgumentException $e) {
                    $this->assertSame('invalid_password', $e->getMessage());
                }
            }
        });
    }

    public function test_server_names(): void
    {
        $valid = fn (string $h): bool => Validator::make(['h' => $h], ['h' => [new ServerName]])->passes();
        $this->assertTrue($valid('Mail.Example.com.'));
        foreach (['127.0.0.1', '::1', 'localhost', '0x7f.1', '169.254.169.254', '--host1', 'a b.com', 'x.com:22', "x.com\n", 'x_y.com', '-a.com'] as $h) {
            $this->assertSame($h === "x.com\n", $valid($h), $h);
        }
    }

    public function test_sign_in_finds_people_before_the_tenant_is_known(): void
    {
        $user = $this->user($this->tenant('A'));
        $this->assertInstanceOf(User::class, $user);
        $this->assertTrue(auth()->validate(['email' => strtoupper($user->email), 'password' => 'secret-password']));
        $this->assertFalse(auth()->validate(['email' => $user->email, 'password' => 'wrong']));
        $this->owner()->update('update users set disabled_at = now()');
        $this->assertFalse(auth()->validate(['email' => $user->email, 'password' => 'secret-password']));
    }
}
