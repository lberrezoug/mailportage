<?php

namespace Tests\Feature;

use App\Auth\Accounts;
use App\Mail\AccountLink;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class AccessTest extends TestCase
{
    private const STRONG = 'correct horse battery';

    private string $secret = '';

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        Http::fake(['api.pwnedpasswords.com/*' => Http::response('')]);
    }

    /** @return array{0: User, 1: list<string>} */
    private function enrolled(string $tenant, string $role = 'manager'): array
    {
        $user = $this->user($tenant, $role);
        $this->secret = app(Google2FA::class)->generateSecretKey(32);
        $codes = app(Accounts::class)->enableTwoFactor($user, $this->secret, $this->code(-1));
        $this->assertNotNull($codes);

        return [$user, $codes];
    }

    private function code(int $step = 0): string
    {
        $totp = app(Google2FA::class);

        return $totp->oathTotp($this->secret, $totp->getTimestamp() + $step);
    }

    private function signIn(User $user, string $code, string $password = 'secret-password')
    {
        return $this->post('/login', ['email' => $user->email, 'password' => $password, 'code' => $code]);
    }

    private function link(): string
    {
        $sent = null;
        Mail::assertSent(AccountLink::class, function (AccountLink $m) use (&$sent): bool {
            $sent = $m->link;

            return true;
        });

        return (string) parse_url((string) $sent, PHP_URL_PATH);
    }

    public function test_invitation_to_first_page(): void
    {
        $this->artisan('mailportage:customer', ['organisation' => 'Acme', 'name' => 'Ann', 'email' => 'Ann@example.org'])->assertSuccessful();
        $link = $this->link();
        $this->assertStringNotContainsString(basename($link), json_encode($this->owner()->select('select * from users')));
        $this->get($link)->assertOk()->assertSee('ann@example.org');
        $this->post($link, ['password' => 'short', 'password_confirmation' => 'short'])->assertSessionHasErrors('password');
        $this->post($link, ['password' => self::STRONG, 'password_confirmation' => self::STRONG])->assertRedirect('/two-factor');
        $this->get($link)->assertStatus(410);

        // Signed in, but nothing is reachable before the second factor.
        $this->get('/users')->assertRedirect('/two-factor');
        $this->getJson('/transfers/00000000-0000-4000-8000-000000000000/status')->assertForbidden();
        $this->get('/two-factor')->assertOk()->assertSee('<svg', false);
        $this->secret = session('two_factor_secret');
        $this->post('/two-factor', ['code' => '000000'])->assertSessionHasErrors('code');
        $this->post('/two-factor', ['code' => $this->code()])->assertOk()->assertSee('class="keys"', false);
        auth()->forgetGuards(); // a new request reads the person again
        $this->get('/users')->assertOk()->assertSee('Ann')->assertSee('Acme');
        $this->assertStringNotContainsString($this->secret, json_encode($this->owner()->select('select * from users')));
    }

    public function test_sign_in_needs_the_code_and_accepts_it_once(): void
    {
        [$user] = $this->enrolled($this->tenant('A'));
        $this->signIn($user, '')->assertSessionHasErrors('email');
        $this->signIn($user, '123456')->assertSessionHasErrors('email');
        $this->assertGuest();
        $code = $this->code();
        $this->signIn($user, $code, 'wrong')->assertSessionHasErrors('email');
        $this->signIn($user, $code)->assertRedirect('/');
        $this->get('/users')->assertOk();
        $this->post('/logout')->assertRedirect('/login');
        $this->get('/users')->assertRedirect('/login');
        $this->signIn($user, $code)->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_a_recovery_code_works_once(): void
    {
        [$user, $codes] = $this->enrolled($this->tenant('A'));
        $this->assertCount(8, array_unique($codes));
        $this->signIn($user, strtoupper($codes[3]))->assertRedirect('/');
        $this->post('/logout');
        $this->signIn($user, $codes[3])->assertSessionHasErrors('email');
        $this->assertStringNotContainsString($codes[4], json_encode($this->owner()->select('select * from users')));
    }

    public function test_five_attempts_then_wait_even_with_the_right_password(): void
    {
        [$user] = $this->enrolled($this->tenant('A'));
        RateLimiter::clear('login-ip:127.0.0.1');
        foreach (range(1, 5) as $_) {
            $this->signIn($user, '1', 'wrong')->assertSessionHasErrors('email');
        }
        $this->signIn($user, $this->code())->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_the_same_answer_for_known_and_unknown_addresses(): void
    {
        [$user] = $this->enrolled($this->tenant('A'));
        $same = ['email' => __('auth.failed')];
        $this->signIn($user, '1', 'wrong')->assertSessionHasErrors($same);
        $this->post('/login', ['email' => 'nobody@example.org', 'password' => 'x', 'code' => '1'])->assertSessionHasErrors($same);
        foreach ([$user->email, 'nobody@example.org'] as $email) {
            $this->post('/password/forgotten', ['email' => $email])->assertRedirect('/login')->assertSessionHas('status');
        }
        Mail::assertSentCount(1);
    }

    public function test_password_reset_keeps_the_second_factor(): void
    {
        [$user] = $this->enrolled($this->tenant('A'));
        $this->post('/password/forgotten', ['email' => $user->email]);
        $link = $this->link();
        $this->post($link, ['password' => self::STRONG, 'password_confirmation' => self::STRONG])->assertRedirect('/login');
        $this->assertGuest();
        $this->signIn($user, '', self::STRONG)->assertSessionHasErrors('email');
        $this->signIn($user, $this->code(), self::STRONG)->assertRedirect('/');
        $this->owner()->update("update users set link_hash = ?, link_expires_at = now() - interval '1 minute'", [hash('sha256', str_repeat('a', 64))]);
        $this->get('/access/'.str_repeat('a', 64))->assertStatus(410);
    }

    public function test_managers_manage_only_their_people(): void
    {
        [$a, $b] = [$this->tenant('A'), $this->tenant('B')];
        [$ann] = $this->enrolled($a);
        $bob = $this->user($b);
        $viewer = $this->user($a, 'viewer');
        $this->actingAs($ann)->withSession(['two_factor' => $ann->id]);
        $this->get('/users')->assertOk()->assertSee($viewer->email)->assertDontSee($bob->email);
        $this->post('/users', ['name' => '<b>Eve</b>', 'email' => 'eve@example.org', 'role' => 'viewer'])->assertSessionHas('status');
        $this->get('/users')->assertSee('&lt;b&gt;Eve', false)->assertDontSee('<b>Eve', false);
        $this->post('/users', ['name' => 'X', 'email' => $bob->email, 'role' => 'viewer'])->assertSessionHasErrors('email');
        $this->post('/users', ['name' => 'X', 'email' => 'x@example.org', 'role' => 'operator'])->assertSessionHasErrors('role');
        foreach (["/users/{$bob->id}", "/users/{$bob->id}/two-factor", "/users/{$bob->id}/invitation"] as $i => $url) {
            ($i === 0 ? $this->delete($url) : $this->post($url))->assertNotFound();
        }
        $this->delete("/users/{$ann->id}")->assertForbidden();
        $this->post("/users/{$ann->id}/two-factor")->assertForbidden();
        $this->delete("/users/{$viewer->id}")->assertSessionHas('status');
        $this->assertSame(0, $this->owner()->table('users')->where('id', $viewer->id)->count());
        $this->assertSame(1, $this->owner()->table('users')->where('id', $bob->id)->count());
        $this->assertSame(['user.invited', 'user.removed'], $this->owner()->table('audit_log')->where('action', 'like', 'user.%')->orderBy('id')->pluck('action')->all());
    }

    public function test_viewers_do_not_manage_people(): void
    {
        [$user] = $this->enrolled($this->tenant('A'), 'viewer');
        $this->actingAs($user)->withSession(['two_factor' => $user->id])->get('/users')->assertForbidden();
    }

    public function test_removing_someone_closes_their_open_session(): void
    {
        $a = $this->tenant('A');
        [$user] = $this->enrolled($a);
        DB::connection('app')->table('sessions')->insert(['id' => 'x', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);
        app(Accounts::class)->resetTwoFactor($user);
        $this->assertSame(0, DB::connection('app')->table('sessions')->where('user_id', $user->id)->count());
        $this->owner()->delete('delete from users');
        $this->assertNull(auth()->getProvider()->retrieveById($user->id));
    }

    public function test_pages_are_protected_and_translated(): void
    {
        $page = $this->get('/login', ['Accept-Language' => 'fr-FR'])->assertOk()->assertSee('Se connecter');
        $this->assertStringContainsString("default-src 'none'", (string) $page->headers->get('Content-Security-Policy'));
        $this->assertStringNotContainsString('<script>', (string) $page->getContent());
        $this->assertStringNotContainsString('style="', (string) $page->getContent());
        foreach (['X-Content-Type-Options' => 'nosniff', 'X-Frame-Options' => 'DENY', 'Referrer-Policy' => 'no-referrer'] as $name => $value) {
            $page->assertHeader($name, $value);
        }
        $this->get('/language/en');
        $this->get('/login', ['Accept-Language' => 'fr-FR'])->assertSee('Sign in');
        foreach (['ui', 'auth', 'users', 'mail', 'messages'] as $file) {
            $this->assertSame(array_keys(require lang_path("en/$file.php")), array_keys(require lang_path("fr/$file.php")), $file);
        }
    }
}
