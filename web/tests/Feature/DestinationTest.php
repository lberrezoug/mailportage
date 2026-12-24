<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/** Mailboxes missing at the destination, as seen from the pages. */
class DestinationTest extends TestCase
{
    private string $tenant;

    private User $ann;

    private string $id;

    private const ACCESS = ['admin_address' => 'https://Mail.New.example/interface/root#/login', 'admin_user' => 'boss@example.org', 'admin_password' => ' s3cret Pass '];

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = $this->tenant('A');
        $this->ann = $this->user($this->tenant);
        $this->signIn($this->ann);
        $this->id = $this->make('smartermail');
    }

    private function signIn(User $user): void
    {
        $this->actingAs($user)->withSession(['two_factor' => $user->id, 'language' => 'fr']);
    }

    private function make(string $profile): string
    {
        $r = $this->post('/migrations', ['name' => 'Siège', 'source_profile' => 'google', 'dest_profile' => $profile, 'dest_host' => 'mail.new.example', 'follow' => '0', 'attested' => '1']);

        return explode('/', (string) parse_url((string) $r->headers->get('Location'), PHP_URL_PATH))[2];
    }

    private function import(): void
    {
        $file = "email_source;mot_de_passe_source;email_destination;mot_de_passe_destination\n"
            ."a@example.org;abcdefghijklmnop;a@example.org;\nb@example.org;abcdefghijklmnop;b@example.org;\nc@example.org;abcdefghijklmnop;c@example.org;p\n";
        $this->post("/migrations/{$this->id}/import", ['file' => UploadedFile::fake()->createWithContent('x.csv', $file)])->assertSessionHasNoErrors();
    }

    /** What the copy service would write. */
    private function compared(array $presence, ?string $reason = null): void
    {
        foreach ($presence as $user => $value) {
            $this->owner()->table('mailboxes')->where('dest_user', $user)->update(['presence' => $value]);
        }
        $this->owner()->table('tasks')->update(['state' => 'done', 'reason' => $reason, 'finished_at' => now()]);
    }

    private function url(string $end = ''): string
    {
        return "/migrations/{$this->id}/destination$end";
    }

    public function test_from_the_file_to_the_creation(): void
    {
        $this->import();
        $this->assertSame(0, $this->owner()->table('import_issues')->count());
        $this->get("/migrations/{$this->id}/accounts")->assertOk()->assertSee("Boîtes absentes à l'arrivée")->assertSee('2 comptes sans mot de passe')->assertDontSee('Créer les');
        $this->post($this->url('/create'), ['confirmed' => '1'])->assertSessionHasErrors('rule');

        $this->post($this->url(), self::ACCESS)->assertSessionHasNoErrors()->assertRedirect("/migrations/{$this->id}/accounts");
        $admin = $this->owner()->table('dest_admins')->first();
        $this->assertSame(['mail.new.example', 'boss@example.org'], [$admin->host, $admin->admin_user]);
        $this->assertSame('compare', $this->owner()->table('tasks')->value('kind'));
        $r = $this->owner()->selectOne("select encode(a.sealed, 'base64') s, encode(t.wrapped_private_key, 'base64') k from dest_admins a join tenants t on t.id = a.tenant_id");
        $private = sodium_crypto_box_seal_open(base64_decode($r->k), $this->masterPrivate);
        $pair = sodium_crypto_box_keypair_from_secretkey_and_publickey($private, sodium_crypto_box_publickey_from_secretkey($private));
        $this->assertSame(self::ACCESS['admin_password'], base64_decode(json_decode(sodium_crypto_box_seal_open(base64_decode($r->s), $pair), true)['password']));
        $page = $this->get("/migrations/{$this->id}/accounts")->assertSee('Lecture de la liste')->assertSee('data-live', false);
        $this->assertStringNotContainsString('s3cret', (string) $page->getContent());

        $this->compared(['a@example.org' => 'absent', 'b@example.org' => 'present', 'c@example.org' => 'present']);
        $this->get("/migrations/{$this->id}/accounts")->assertSee('Accès vérifié')->assertSee('la boîte existe déjà')->assertSee('Créer la boîte et la tester')->assertSee('1 autre compte est testé');
        $b = $this->owner()->table('mailboxes')->where('dest_user', 'b@example.org')->value('id');
        $this->post("/migrations/{$this->id}/accounts/$b/passwords", ['dest_password' => 'p', 'stay' => '1'])->assertRedirect("/migrations/{$this->id}/accounts");
        $this->assertSame(0, $this->owner()->table('runs')->count());

        $this->post($this->url('/create'), [])->assertSessionHasErrors('confirmed');
        $this->post($this->url('/create'), ['confirmed' => '1'])->assertSessionHasNoErrors()->assertRedirect("/migrations/{$this->id}/results");
        $this->assertSame('checking', $this->owner()->table('mailboxes')->where('dest_user', 'a@example.org')->value('state'));
        $this->assertSame(2, $this->owner()->table('runs')->count());
        $this->post($this->url('/create'), ['confirmed' => '1'])->assertSessionHasErrors('rule');
        // Nobody can start a test of the mailbox that is being created.
        $this->post("/migrations/{$this->id}/check");
        $this->assertSame(2, $this->owner()->table('runs')->count());
        $this->get("/migrations/{$this->id}/results")->assertOk()->assertSee('3 comptes encore en cours de test');

        $this->owner()->table('mailboxes')->where('dest_user', 'a@example.org')->update(['state' => 'failed', 'reason' => 'dest_box_limit']);
        $this->get("/migrations/{$this->id}/results")->assertSee('limite atteinte')->assertSee('Créer les boîtes manquantes');
        $this->owner()->table('mailboxes')->where('dest_user', 'a@example.org')->update(['reason' => 'dest_box_password_rules']);
        $this->get("/migrations/{$this->id}/results")->assertSee('name="stay"', false);
    }

    public function test_a_refused_access_is_explained(): void
    {
        $this->post($this->url(), ['admin_address' => 'https://mail.new.example:9998/'] + self::ACCESS)->assertSessionHasErrors('admin_address');
        $this->post($this->url(), ['admin_address' => 'http://10.0.0.1/'] + self::ACCESS)->assertSessionHasErrors('admin_address');
        $this->post($this->url(), ['admin_user' => 'admin'] + self::ACCESS)->assertSessionHasErrors('admin_user');
        $this->assertSame(0, $this->owner()->table('tasks')->count());
        $this->post($this->url(), self::ACCESS)->assertSessionHasNoErrors();
        $this->post($this->url(), self::ACCESS)->assertSessionHasErrors('rule');
        $this->compared([], 'admin_two_factor');
        $this->owner()->table('dest_admins')->delete();
        $this->get("/migrations/{$this->id}/accounts")->assertSee('utilise la double authentification');
        $this->post($this->url(), self::ACCESS)->assertSessionHasNoErrors();
        $this->delete($this->url())->assertRedirect();
        $this->assertSame(0, $this->owner()->table('dest_admins')->count());

        $this->owner()->update('update tasks set state = \'done\'');
        $this->owner()->insert("insert into auth_failures (account, tenant_id) select account_key('admin', 'mail.new.example', 'BOSS@example.org'), ? from generate_series(1, 5)", [$this->tenant]);
        $this->post($this->url(), self::ACCESS)->assertSessionHasErrors('rule');
        $this->assertSame(0, $this->owner()->table('dest_admins')->count());
    }

    public function test_the_access_follows_the_rules_of_the_destinations(): void
    {
        $this->owner()->statement("update settings set destination_mode = 'own', own_hosts = '{mail.new.example}'");
        $this->owner()->insert("insert into tenant_domains (domain, tenant_id) values ('example.org', ?)", [$this->tenant]);
        $this->post($this->url(), self::ACCESS)->assertSessionHasNoErrors();
        $this->compared([]);
        $this->post($this->url(), ['admin_address' => 'elsewhere.example'] + self::ACCESS)->assertSessionHasErrors('rule');
        $this->post($this->url(), ['admin_user' => 'boss@other.example'] + self::ACCESS)->assertSessionHasErrors('rule');
    }

    public function test_the_passwords_need_the_second_factor(): void
    {
        $this->import();
        $totp = new Google2FA;
        $secret = $totp->generateSecretKey();
        $this->owner()->table('users')->where('id', $this->ann->id)->update(['totp_secret' => Crypt::encryptString($secret)]);
        $this->signIn(auth()->getProvider()->retrieveById($this->ann->id));
        $box = $this->owner()->table('mailboxes')->where('dest_user', 'a@example.org')->first();
        $this->owner()->table('mailboxes')->where('id', $box->id)->update(['presence' => 'created']);
        $this->get("/migrations/{$this->id}/results")->assertDontSee('Récupérer');
        $this->owner()->insert("insert into secrets (mailbox_id, tenant_id, side, sealed, generated) values (?, ?, 'dest', 'x', true)", [$box->id, $this->tenant]);
        $this->get("/migrations/{$this->id}/results")->assertSee('Récupérer le nouveau mot de passe');

        $this->post($this->url('/passwords.csv'), ['code' => '000000'])->assertSessionHasErrors('code');
        $this->assertSame(0, $this->owner()->table('tasks')->count());
        $this->owner()->table('secrets')->where('mailbox_id', $box->id)->update(['handed_at' => now()]);
        $this->post($this->url('/passwords.csv'), ['code' => $totp->getCurrentOtp($secret)])->assertSessionHasErrors(['code' => __('destination.already_taken', [], 'fr')]);
        $this->assertSame(0, $this->owner()->table('tasks')->count());
        $this->get("/migrations/{$this->id}/results")->assertDontSee('Récupérer');
    }

    public function test_only_managers_of_the_tenant_on_a_platform_that_creates(): void
    {
        $actions = ['', '/create', '/passwords.csv'];
        $all = self::ACCESS + ['confirmed' => '1', 'code' => '000000'];
        $smarter = $this->id;
        $this->id = $this->make('imap');
        $this->get("/migrations/{$this->id}/accounts")->assertOk()->assertDontSee('Administrateur du domaine');
        foreach ($actions as $a) {
            $this->post($this->url($a), $all)->assertNotFound();
        }
        $this->id = $smarter;
        $this->signIn($this->user($this->tenant, 'viewer'));
        foreach ($actions as $a) {
            $this->post($this->url($a), $all)->assertForbidden();
        }
        $this->signIn($this->user($this->tenant('B')));
        foreach ($actions as $a) {
            $this->post($this->url($a), $all)->assertNotFound();
        }
        $this->delete($this->url())->assertNotFound();
        $this->assertSame(0, $this->owner()->table('tasks')->count() + $this->owner()->table('dest_admins')->count());
    }
}
