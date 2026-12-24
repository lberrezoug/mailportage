<?php

namespace Tests\Feature;

use App\Models\Transfer;
use App\Models\User;
use App\Services\Reasons;
use App\Tenancy\Tenancy;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MigrationPagesTest extends TestCase
{
    private string $tenant;

    private User $ann;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = $this->tenant('A');
        $this->ann = $this->user($this->tenant);
        $this->signIn($this->ann);
    }

    private function signIn(User $user): void
    {
        $this->actingAs($user)->withSession(['two_factor' => $user->id, 'language' => 'fr']);
    }

    private function make(array $with = []): string
    {
        $r = $this->post('/migrations', $with + ['name' => 'Siège', 'source_profile' => 'google', 'dest_profile' => 'imap', 'dest_host' => 'Mail.New.example', 'dest_port' => '993', 'follow' => '1', 'attested' => '1']);
        $r->assertSessionHasNoErrors()->assertRedirect();

        return explode('/', (string) parse_url((string) $r->headers->get('Location'), PHP_URL_PATH))[2];
    }

    private function send(string $id, string $csv)
    {
        return $this->post("/migrations/$id/import", ['file' => UploadedFile::fake()->createWithContent('x.csv', $csv)]);
    }

    /** What the copy service would write. */
    private function service(string $dest, array $values): void
    {
        $this->owner()->table('mailboxes')->where('dest_user', $dest)->update($values);
        $this->owner()->table('runs')->where('state', '<>', 'done')->whereIn('mailbox_id', $this->owner()->table('mailboxes')->where('dest_user', $dest)->select('id'))
            ->update(['state' => 'done', 'status' => 'failed', 'started_at' => now(), 'finished_at' => now()]);
    }

    private const FILE = "email_source;mot_de_passe_source;email_destination;mot_de_passe_destination\n"
        ."a@example.org;abcd efgh ijkl mnop;a@example.org; two  spaces \n"
        ."b@example.org;abcdefghijklmnop;b@example.org;p\n"
        ."c@example.org;MyUsual1!;c@example.org;p\n"
        ."d@example;abcdefghijklmnop;d@example.org;p\n";

    public function test_the_whole_path_with_corrections(): void
    {
        $this->get('/migrations')->assertOk()->assertSee('Aucune migration');
        $id = $this->make();
        $row = $this->owner()->table('transfers')->first();
        $this->assertSame(['imap.gmail.com', 993, 'mail.new.example', 14, $this->ann->name], [$row->source_host, $row->source_port, $row->dest_host, $row->follow_days, $row->attested_name]);
        $this->get("/migrations/$id")->assertRedirect("/migrations/$id/prepare");
        $this->get("/migrations/$id/prepare")->assertOk()->assertSee('validation en deux étapes')->assertSee('Aucune limite de messages par dossier')->assertDontSee('500 Mo');

        $this->send($id, self::FILE)->assertRedirect("/migrations/$id/accounts");
        $page = $this->get("/migrations/$id/accounts")->assertOk()->assertSee('2 lignes à corriger')->assertSee('Ligne 4')->assertSee("ce n'est pas un mot de passe d'application")->assertSee('Ligne 5');
        $this->assertStringNotContainsString('MyUsual1!', (string) $page->getContent());

        // Correct the wrong address on the spot.
        $issue = $this->owner()->table('import_issues')->where('line', 5)->value('id');
        $fix = ['issue' => $issue, 'source_user' => 'd@example.org', 'dest_user' => 'd@example.org', 'source_password' => 'too short', 'dest_password' => 'p'];
        $this->post("/migrations/$id/accounts", $fix)->assertSessionHasErrors('source_password');
        $this->post("/migrations/$id/accounts", ['source_password' => 'abcd efgh ijkl mnop'] + $fix)->assertSessionHasNoErrors();
        $this->assertSame(1, $this->owner()->table('import_issues')->count());

        // The account without a password does not hold back the test of the others.
        $this->post("/migrations/$id/check")->assertRedirect("/migrations/$id/results");
        $this->assertSame(3, $this->owner()->table('runs')->count());
        $this->get("/migrations/$id/results")->assertOk()->assertSee('3 comptes encore en cours de test')->assertSee('data-live', false)->assertDontSee('Lancer');

        $this->service('a@example.org', ['state' => 'ready', 'messages' => 1200, 'bytes' => 3_400_000_000]);
        $this->service('b@example.org', ['state' => 'ready', 'warnings' => '{all_mail_hidden}']);
        $this->service('d@example.org', ['state' => 'failed', 'reason' => 'dest_auth']);
        $page = $this->get("/migrations/$id/results")->assertOk()->assertSee('Destination : mot de passe refusé')->assertSee('Messages archivés invisibles')->assertSee('Attendre les corrections')->assertSee('Lancer 1 compte')->assertSee('3,4');
        $this->assertStringContainsString('name="dest_password"', (string) $page->getContent());
        $csv = $this->get("/migrations/$id/problems.csv")->assertOk()->getContent();
        $this->assertStringContainsString('d@example.org', (string) $csv);

        // Start only what is ready: the doubtful one was not ticked.
        $this->post("/migrations/$id/launch")->assertRedirect("/migrations/$id");
        $this->assertSame(['a@example.org'], $this->queued());
        $this->assertNotNull($this->owner()->table('transfers')->value('follow_until'));
        $this->get("/migrations/$id")->assertOk()->assertSee('En attente')->assertSee('d@example.org');

        // A password refused after the launch: correct it, the copy starts again.
        $this->service('a@example.org', ['state' => 'failed', 'reason' => 'source_auth']);
        $box = $this->owner()->table('mailboxes')->where('dest_user', 'a@example.org')->value('id');
        $this->get("/migrations/$id")->assertSee('Source : mot de passe refusé')->assertSee('Enregistrer et relancer');
        $this->post("/migrations/$id/accounts/$box/passwords", [])->assertSessionHasErrors('password');
        $this->post("/migrations/$id/accounts/$box/passwords", ['source_password' => 'qrst uvwx yzab cdef'])->assertSessionHasNoErrors();
        $this->assertSame(['a@example.org'], $this->queued());
        $this->get("/migrations/$id/accounts/$box")->assertOk()->assertSee('Historique');

        $this->post("/migrations/$id/stop")->assertRedirect("/migrations/$id");
        $this->assertTrue((bool) $this->owner()->table('runs')->where('state', 'queued')->value('stop_requested'));
    }

    /** @return list<string> */
    private function queued(): array
    {
        return $this->owner()->table('runs')->join('mailboxes', 'mailboxes.id', '=', 'mailbox_id')->where('runs.state', 'queued')->where('kind', 'sync')->pluck('dest_user')->all();
    }

    public function test_spaces_of_a_password_survive_the_form(): void
    {
        $id = $this->make(['source_profile' => 'imap', 'source_host' => 'mail.old.example']);
        $this->post("/migrations/$id/accounts", ['source_user' => 'a@example.org', 'dest_user' => 'a@example.org', 'source_password' => ' two  spaces ', 'dest_password' => ' '])->assertSessionHasNoErrors();
        $r = $this->owner()->selectOne("select encode(s.sealed, 'base64') s, encode(t.wrapped_private_key, 'base64') k from secrets s join tenants t on t.id = s.tenant_id where side = 'source'");
        $private = sodium_crypto_box_seal_open(base64_decode($r->k), $this->masterPrivate);
        $pair = sodium_crypto_box_keypair_from_secretkey_and_publickey($private, sodium_crypto_box_publickey_from_secretkey($private));
        $this->assertSame(' two  spaces ', base64_decode(json_decode(sodium_crypto_box_seal_open(base64_decode($r->s), $pair), true)['password']));
    }

    public function test_an_approval_starts_what_was_waiting(): void
    {
        $this->owner()->update('update tenants set trusted = false');
        $id = $this->make();
        $this->send($id, self::FILE);
        $this->service('a@example.org', ['state' => 'ready']);
        $this->post("/migrations/$id/launch")->assertRedirect("/migrations/$id");
        $this->assertSame([], $this->queued());
        $this->get("/migrations/$id")->assertOk()->assertSee('En attente de validation');
        $this->artisan('mailportage:approve', ['migration' => $id])->expectsConfirmation('Approve these servers, and trust this customer from now on?', 'yes')->assertSuccessful();
        $this->owner()->select('select queue_waiting()');
        $this->assertSame(['a@example.org'], $this->queued());
        $this->assertTrue((bool) $this->owner()->table('tenants')->value('trusted'));
    }

    public function test_an_approval_covers_the_servers_that_were_reviewed(): void
    {
        $this->owner()->update('update tenants set trusted = false');
        $id = $this->make(['source_profile' => 'imap', 'source_host' => 'mail.old.example', 'name' => 'Office <error>x</error>']);
        $head = "email_source;mot_de_passe_source;email_destination;mot_de_passe_destination;serveur_source\n";
        $this->send($id, $head.'a@example.org;p;a@example.org;p;other.example');
        $this->service('a@example.org', ['state' => 'ready']);
        $this->post("/migrations/$id/launch");
        $this->artisan('mailportage:approve')->expectsOutputToContain('mail.old.example, other.example')->expectsOutputToContain('<error>x</error>')->assertSuccessful();
        $state = fn (): string => $this->owner()->table('transfers')->value('state');
        // A server that was already listed changes nothing, a new one needs a new request.
        $this->send($id, $head.'b@example.org;p;b@example.org;p;other.example');
        $this->assertSame('awaiting_approval', $state());
        $this->owner()->update("update transfers set state = 'approved'");
        $this->send($id, $head.'c@example.org;p;c@example.org;p;third.example');
        $this->assertSame('draft', $state());
        $this->post('/migrations', ['name' => "a\e[2Jb"])->assertSessionHasErrors('name');
    }

    public function test_new_messages_are_copied_every_day_during_the_follow_up(): void
    {
        $id = $this->make();
        $this->send($id, self::FILE);
        $this->service('a@example.org', ['state' => 'ready']);
        $this->post("/migrations/$id/launch");
        $this->service('a@example.org', ['state' => 'success']);
        $this->owner()->select('select queue_waiting()');
        $this->assertSame([], $this->queued());
        $this->owner()->update("update runs set finished_at = now() - interval '25 hours'");
        $this->owner()->select('select queue_waiting()');
        $this->assertSame(['a@example.org'], $this->queued());
        $this->service('a@example.org', ['state' => 'success']);
        $this->owner()->update("update runs set finished_at = now() - interval '25 hours'");
        $this->owner()->update("update transfers set follow_until = now() - interval '1 minute'");
        $this->owner()->select('select queue_waiting()');
        $this->assertSame([], $this->queued());
    }

    public function test_microsoft_side(): void
    {
        $id = $this->make(['dest_profile' => 'microsoft', 'dest_host' => '']);
        $this->assertSame('outlook.office365.com', $this->owner()->table('transfers')->value('dest_host'));
        $this->get("/migrations/$id/prepare")->assertOk()->assertSee('Identifiant de l&#039;annuaire', false);
        $uuid = '11111111-2222-4333-8444-555555555555';
        $this->post("/migrations/$id/microsoft/source", ['directory' => $uuid, 'client' => $uuid, 'secret' => 'abc~defghijk'])->assertNotFound();
        $this->post("/migrations/$id/microsoft/dest", ['directory' => 'x', 'client' => $uuid, 'secret' => 'abc~defghijk'])->assertSessionHasErrors('secret');
        $this->post("/migrations/$id/microsoft/dest", ['directory' => $uuid, 'client' => $uuid, 'secret' => ' abc~defghijk '])->assertSessionHasNoErrors();
        $this->get("/migrations/$id/prepare")->assertSee('Accès enregistré')->assertDontSee('abc~def');
        $head = (string) $this->get("/migrations/$id/template.csv")->getContent();
        $this->assertStringContainsString('mot_de_passe_source', $head);
        $this->assertStringNotContainsString('mot_de_passe_destination', $head);
        $this->get('/migrations/microsoft365.ps1')->assertOk()->assertSee('IMAP.AccessAsApp');
    }

    public function test_wrong_forms_are_explained(): void
    {
        $base = ['name' => 'x', 'source_profile' => 'imap', 'source_host' => 'mail.old.example', 'dest_profile' => 'imap', 'dest_host' => 'mail.new.example', 'follow' => '0', 'attested' => '1'];
        $this->post('/migrations', ['source_host' => '127.0.0.1'] + $base)->assertSessionHasErrors('source_host');
        $this->post('/migrations', ['dest_host' => ''] + $base)->assertSessionHasErrors('dest_host');
        $this->post('/migrations', ['source_port' => '22'] + $base)->assertSessionHasErrors('source_port');
        $this->post('/migrations', ['dest_profile' => 'other'] + $base)->assertSessionHasErrors('dest_profile');
        $this->post('/migrations', ['attested' => '0'] + $base)->assertSessionHasErrors('attested');
        $id = $this->make();
        $this->send($id, "PK\x03\x04")->assertSessionHasErrors('file');
        $this->send($id, "a;b\n1;2")->assertSessionHasErrors(['file' => 'Colonnes manquantes : email source, email destination, mot de passe source, mot de passe destination. Repartez du modèle.']);
        $this->post("/migrations/$id/launch")->assertSessionHasErrors('launch');
    }

    public function test_other_tenants_and_viewers(): void
    {
        $id = $this->make();
        $this->send($id, self::FILE);
        $box = $this->owner()->table('mailboxes')->value('id');
        $pages = ['', '/prepare', '/accounts', '/results', "/accounts/$box", '/template.csv', '/problems.csv', '/report', '/report.pdf', '/report.csv', '/not-copied.csv'];
        $actions = ['/finish', '/import', '/accounts', '/check', '/launch', '/again', '/stop', "/accounts/$box/passwords", "/accounts/$box/restart", "/accounts/$box/stop"];

        $viewer = $this->user($this->tenant, 'viewer');
        $this->signIn($viewer);
        $this->get('/migrations')->assertOk()->assertSee('Siège')->assertDontSee('Nouvelle migration');
        $this->get("/migrations/$id")->assertOk()->assertDontSee('name="source_password"', false);
        $this->get("/migrations/$id/accounts/$box")->assertOk()->assertDontSee('name="source_password"', false);
        foreach ($actions as $a) {
            $this->post("/migrations/$id$a")->assertForbidden();
        }

        $this->signIn($this->user($this->tenant('B')));
        $this->get('/migrations')->assertOk()->assertDontSee('Siège');
        foreach ($pages as $p) {
            $this->get("/migrations/$id$p")->assertNotFound();
        }
        foreach ($actions as $a) {
            $this->post("/migrations/$id$a", ['what' => 'all', 'file' => UploadedFile::fake()->createWithContent('x.csv', self::FILE), 'source_user' => 'x', 'dest_user' => 'x@example.org'])->assertNotFound();
        }
        $this->delete("/migrations/$id/accounts/$box")->assertNotFound();
        $this->assertSame(0, $this->owner()->table('runs')->count());
    }

    public function test_every_reason_has_words_in_both_languages(): void
    {
        $id = $this->make();
        $transfer = app(Tenancy::class)->run($this->tenant, fn () => Transfer::query()->findOrFail($id));
        $sources = implode("\n", array_map('file_get_contents', [...glob(base_path('../internal/engine/*.go')), base_path('../internal/outcome/outcome.go'), base_path('../internal/service/service.go'), base_path('../internal/service/tasks.go'), base_path('../internal/smartermail/smartermail.go'),
            base_path('../internal/msoauth/msoauth.go'), base_path('../internal/folders/folders.go'), base_path('../database/schema.sql')]));
        preg_match_all('/Reason: "([a-z_]+)"|failed\("([a-z_]+)"\)|return "([a-z_]+)", (?:true|false)|"AADSTS\d+":\s+"([a-z_]+)"|EXCEPTION \'([a-z_]+)\'|fail\(s\.name\+"_([a-z_]+)"|p\.Warnings, "([a-z_]+)"|1\d\d: "([a-z_]+)"|"failed", "([a-z_]+)"|failure\("([a-z_]+)"\)|t, b, "([a-z_]+)"/', $sources, $m, PREG_SET_ORDER);
        $codes = array_unique(array_map(fn (array $x): string => end($x), $m));
        $this->assertGreaterThan(45, count($codes));
        foreach (['en', 'fr'] as $language) {
            app()->setLocale($language);
            foreach ($codes as $code) {
                if (in_array($code, ['destination', 'unknown_mailbox', 'too_many_mailboxes', 'task_running', 'nothing_to_create', 'too_many_waiting', 'copies_running', 'passwords_not_taken'], true)) {
                    continue;
                }
                $this->assertStringNotContainsString($code, Reasons::explain($transfer, $code)['action'], "$language: $code");
            }
        }
        foreach (['migrations', 'results', 'import', 'prepare', 'reasons', 'ui', 'destination', 'messages', 'admin', 'audit', 'auth', 'users', 'alerts', 'report'] as $file) {
            $this->assertSame(array_keys(Arr::dot(require lang_path("en/$file.php"))), array_keys(Arr::dot(require lang_path("fr/$file.php"))), $file);
        }
        DB::connection('app');
    }
}
