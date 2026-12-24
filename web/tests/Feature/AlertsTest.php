<?php

namespace Tests\Feature;

use App\Alerts\Watch;
use App\Mail\Notice;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use PHPUnit\Framework\AssertionFailedError;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

/** Emails about what needs somebody: the right people, once. */
class AlertsTest extends TestCase
{
    private string $tenant;

    private User $ann;

    private string $id;

    private string $box;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->owner()->insert("insert into users (id, role, name, email, password, totp_confirmed_at, language) values (?, 'operator', 'Root', 'root@example.org', 'x', now(), 'fr')", [(string) Str::uuid()]);
        $this->tenant = $this->tenant('Acme');
        $this->ann = $this->user($this->tenant);
        $this->user($this->tenant, 'viewer');
        $this->user($this->tenant('Other'));
        [$t, $box] = $this->transfer($this->tenant, $this->ann);
        [$this->id, $this->box] = [$t->id, $box->id];
    }

    /** @return list<string> kind and recipient of what has just been sent */
    private function look(): array
    {
        Mail::fake();
        app(Watch::class)->look();
        $out = [];
        Mail::assertSent(Notice::class, function (Notice $m) use (&$out): bool {
            $out[] = $m->kind.' '.$m->to[0]['address'];

            return true;
        }) ?: null;

        return $out;
    }

    /** @return list<string> */
    private function sent(): array
    {
        try {
            return $this->look();
        } catch (AssertionFailedError) {
            return []; // nothing was sent
        }
    }

    private function state(string $state): void
    {
        $this->owner()->update('update transfers set state = ? where id = ?', [$state, $this->id]);
    }

    public function test_an_approval_from_the_request_to_the_answer(): void
    {
        $this->assertSame([], $this->sent());
        $this->state('awaiting_approval');
        $this->assertSame(['approval root@example.org'], $this->sent());
        $this->assertSame([], $this->sent());
        $this->state('approved');
        $this->assertSame(['approved '.$this->ann->email], $this->sent());
        $this->assertSame([], $this->sent());

        $this->state('awaiting_approval');
        $this->assertSame(['approval root@example.org'], $this->sent());
        $this->owner()->update("update transfers set state = 'draft', review_note = 'Give the contract' where id = ?", [$this->id]);
        $this->assertSame(['refused '.$this->ann->email], $this->sent());
        $this->assertSame([], $this->sent());
    }

    public function test_the_service_and_its_servers(): void
    {
        $this->owner()->insert("insert into runner_status (id, heartbeat_at) values (true, now() - interval '10 minutes')");
        $this->owner()->insert("insert into host_health (tenant_id, host, errors, hold_until) values (?, 'mail.new.example', 10, now())", [$this->tenant]);
        $got = $this->sent();
        sort($got);
        $this->assertSame(['server root@example.org', 'silent root@example.org'], $got);
        $this->owner()->update('update runner_status set heartbeat_at = now()');
        $this->owner()->update('update host_health set errors = 0');
        $this->assertSame([], $this->sent());
        $this->owner()->update("update runner_status set heartbeat_at = now() - interval '10 minutes'");
        $this->assertSame(['silent root@example.org'], $this->sent());
    }

    public function test_accounts_to_correct_are_grouped(): void
    {
        $this->state('approved');
        $this->owner()->update("update mailboxes set state = 'failed', reason = 'source_auth' where id = ?", [$this->box]);
        $this->assertSame([], $this->sent());
        $this->owner()->update("update alerts set first_at = now() - interval '11 minutes'");
        $this->assertSame(['attention '.$this->ann->email], $this->sent());
        Mail::assertSent(Notice::class, function (Notice $m): bool {
            $m->assertSeeInText('info@example.org')->assertSeeInText('/migrations/'.$this->id)->assertDontSeeInText(self::PASSWORD);

            return $m->lines === ['info@example.org : Source: password refused'];
        });
        // One more failure on the same day does not write again, a day later it does.
        $this->owner()->insert("insert into mailboxes (tenant_id, transfer_id, source_user, dest_user, state, reason) values (?, ?, 'x@example.org', 'x@example.org', 'failed', 'dest_full')", [$this->tenant, $this->id]);
        $this->assertSame([], $this->sent());
        $this->owner()->update("update alerts set sent_at = now() - interval '25 hours' where kind = 'attention'");
        $this->assertSame(['attention '.$this->ann->email], $this->sent());
        $this->assertSame([], $this->sent());
    }

    public function test_the_end_is_announced_once_despite_the_daily_copies(): void
    {
        $this->state('approved');
        $run = "insert into runs (tenant_id, mailbox_id, kind, state, status, finished_at) values (?, ?, ?, 'done', ?, now())";
        $this->owner()->insert($run, [$this->tenant, $this->box, 'check', 'success']);
        $this->owner()->insert($run, [$this->tenant, $this->box, 'sync', 'failed']);
        $this->owner()->update("update mailboxes set state = 'queued'");
        $this->assertSame([], $this->sent());
        $this->owner()->insert($run, [$this->tenant, $this->box, 'sync', 'warnings']);
        $this->assertSame(['finished '.$this->ann->email], $this->sent());
        $this->owner()->insert("insert into runs (tenant_id, mailbox_id, kind, state) values (?, ?, 'sync', 'queued')", [$this->tenant, $this->box]);
        $this->assertSame([], $this->sent());
    }

    public function test_who_does_not_receive_anything(): void
    {
        $this->state('awaiting_approval');
        $this->owner()->update("update tenants set status = 'suspended' where id = ?", [$this->tenant]);
        $this->assertSame([], $this->sent());
        $this->owner()->update("update tenants set status = 'active'");
        $this->owner()->update('update users set alerts = false');
        $this->assertSame([], $this->sent());
        // Turned on again: old news are not sent.
        $this->owner()->update('update users set alerts = true');
        $this->assertSame([], $this->sent());
    }

    public function test_one_customer_cannot_bury_the_other_alerts(): void
    {
        $count = 0;
        foreach (range(1, 14) as $_) {
            $this->state('awaiting_approval');
            $count += count($this->sent());
            $this->state('draft');
            $this->sent();
        }
        $this->assertSame(10, $count);
        $this->owner()->insert("insert into runner_status (id, heartbeat_at) values (true, now() - interval '10 minutes')");
        $this->assertSame(['silent root@example.org'], $this->sent());
    }

    public function test_an_email_that_could_not_leave_is_tried_again(): void
    {
        $this->state('awaiting_approval');
        Mail::shouldReceive('to')->times(12)->andThrow(new TransportException('refused, password=hunter2'));
        foreach (range(1, 12) as $_) {
            $this->assertSame(0, app(Watch::class)->look());
        }
        $this->assertNull($this->owner()->table('alerts')->where('kind', 'approval')->value('sent_at'));
        $this->app->forgetInstance('mail.manager');
        Mail::clearResolvedInstances();
        $this->assertSame(['approval root@example.org'], $this->sent());
    }

    public function test_texts_in_the_language_of_each_person(): void
    {
        $this->owner()->update("update transfers set name = E'Office\\r\\nBcc: x@evil.example' where id = ?", [$this->id]);
        $this->state('awaiting_approval');
        config(['app.url' => 'https://migration.example.com', 'app.name' => 'Mail Movers']);
        $this->sent();
        Mail::assertSent(Notice::class, function (Notice $m): bool {
            app()->setLocale('fr');
            $m->assertHasSubject('Mail Movers : une migration attend votre validation');
            $m->assertSeeInText('Acme demande à lancer une migration, 1 compte.')->assertDontSeeInText('evil.example')->assertSeeInText("https://migration.example.com/admin/migrations/{$this->id}")->assertSeeInText('https://migration.example.com/alerts');

            return true;
        });
    }

    public function test_each_person_chooses_and_the_language_is_remembered(): void
    {
        $this->actingAs($this->ann)->withSession(['two_factor' => $this->ann->id]);
        $this->get('/alerts')->assertOk()->assertSee($this->ann->email);
        $this->post('/alerts', [])->assertRedirect('/alerts');
        $row = fn (): object => $this->owner()->table('users')->where('id', $this->ann->id)->first();
        $this->assertFalse($row()->alerts);
        $this->post('/alerts', ['alerts' => '1']);
        $this->assertTrue($row()->alerts);
        // A link followed from another site changes nothing for good.
        $this->get('/language/fr');
        $this->assertSame('en', $row()->language);
        $this->post('/language/fr')->assertRedirect();
        $this->assertSame('fr', $row()->language);
        $this->post('/language/xx')->assertNotFound();
        $viewer = $this->user($this->tenant, 'viewer');
        $this->actingAs($viewer)->withSession(['two_factor' => $viewer->id])->get('/alerts')->assertNotFound();
        $this->post('/alerts', ['alerts' => '1'])->assertNotFound();
    }

    public function test_the_operator_can_check_the_outgoing_mail(): void
    {
        $root = auth()->getProvider()->retrieveByCredentials(['email' => 'root@example.org']);
        $this->actingAs($root)->withSession(['two_factor' => $root->id]);
        $this->get('/admin')->assertSee('Email alerts are not being sent');
        app(Watch::class)->look();
        $this->get('/admin')->assertDontSee('Email alerts are not being sent');
        $this->post('/admin/settings/test-email')->assertSessionHasNoErrors();
        Mail::assertSent(Notice::class, fn (Notice $m): bool => $m->kind === 'test' && $m->hasTo('root@example.org'));
        Mail::shouldReceive('to')->once()->andThrow(new RuntimeException('535 bad password hunter2'));
        $this->post('/admin/settings/test-email')->assertSessionHasErrors('email');
        $this->assertStringNotContainsString('hunter2', json_encode(session('errors')->all()));
    }
}
