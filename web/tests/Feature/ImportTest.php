<?php

namespace Tests\Feature;

use App\Exceptions\RuleBroken;
use App\Import\CsvReader;
use App\Import\CsvWriter;
use App\Import\ImportRefused;
use App\Import\MailboxImport;
use App\Models\Transfer;
use App\Models\User;
use App\Security\Vault;
use App\Services\Migrations;
use App\Tenancy\Tenancy;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ImportTest extends TestCase
{
    private const HEAD = 'email_source;mot_de_passe_source;email_destination;mot_de_passe_destination;utilisateur_source (facultatif);serveur_source (facultatif);priorité (facultatif)';

    private Transfer $transfer;

    private User $user;

    private function import(string $bytes, string $source = 'imap', string $dest = 'imap'): array
    {
        if (! isset($this->transfer)) {
            $tenant = $this->tenant('A');
            $this->user = $this->user($tenant);
            $this->actingAs($this->user);
            app(Tenancy::class)->enter($tenant);
            $this->transfer = app(Migrations::class)->create($this->user, ['name' => 'x', 'source_profile' => $source, 'source_host' => 'mail.old.example', 'source_port' => 993,
                'dest_profile' => $dest, 'dest_host' => 'mail.new.example', 'dest_port' => 993], true);
        }

        return app(MailboxImport::class)->run($this->transfer, $bytes);
    }

    /** Opens the stored passwords as the copy service would. */
    private function stored(string $address, string $side): ?string
    {
        $r = $this->owner()->selectOne("select encode(s.sealed, 'base64') s, encode(t.wrapped_private_key, 'base64') k from secrets s
            join mailboxes m on m.id = s.mailbox_id join tenants t on t.id = s.tenant_id where m.dest_user = ? and s.side = ?", [$address, $side]);
        if ($r === null) {
            return null;
        }
        $private = sodium_crypto_box_seal_open(base64_decode($r->k), $this->masterPrivate);
        $pair = sodium_crypto_box_keypair_from_secretkey_and_publickey($private, sodium_crypto_box_publickey_from_secretkey($private));

        return base64_decode(json_decode(sodium_crypto_box_seal_open(base64_decode($r->s), $pair), true)['password']);
    }

    /** @return array<int, string> codes by line */
    private function issues(): array
    {
        return $this->owner()->table('import_issues')->orderBy('line')->get()->mapWithKeys(fn ($i) => [$i->line => trim($i->codes, '{}')])->all();
    }

    /** @return iterable<string, array{string}> */
    public static function formats(): iterable
    {
        $text = self::HEAD."\r\na@example.org;\"é;,\"\"#\$\\ x \";b@example.org;pâss\r\n";
        yield 'UTF-8' => [$text];
        yield 'UTF-8 with BOM' => ["\xEF\xBB\xBF".$text];
        yield 'Windows-1252 (French Excel)' => [mb_convert_encoding($text, 'Windows-1252', 'UTF-8')];
        yield 'UTF-16 (Excel Unicode text)' => ["\xFF\xFE".mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')];
        yield 'commas' => ["Source email,Source password,Destination email,Destination password\na@example.org,\"é;,\"\"#\$\\ x \",b@example.org,pâss"];
        yield 'tabs' => ["destination\tmot de passe destination\tsource\tmot de passe source\nb@example.org\tpâss\ta@example.org\t\"é;,\"\"#\$\\ x \"\n\n"];
    }

    #[DataProvider('formats')]
    public function test_passwords_are_kept_exactly_in_every_format(string $file): void
    {
        $this->assertSame(['saved' => 1, 'issues' => 0], $this->import($file));
        $this->assertSame('é;,"#$\\ x ', $this->stored('b@example.org', 'source'));
        $this->assertSame('pâss', $this->stored('b@example.org', 'dest'));
    }

    public function test_every_kind_of_wrong_line_is_explained(): void
    {
        $lines = [
            2 => 'ok@example.org;p;ok@example.org;p;;;5',
            3 => 'not-an-address;p;c@example.org;p',
            4 => 'd@example.org;p;d@example;p',
            5 => 'e@example.org;1,23E+11;e@example.org;p',
            6 => 'f@example.org;p;f@example.org;#NOM?',
            7 => 'g@example.org;;g@example.org;p',
            8 => 'h@example.org;p;OK@example.org;p',
            9 => 'i@example.org;a;b;i@example.org;p;;;;;x',
            10 => 'j@example.org;p;j@example.org;p;;127.0.0.1',
            11 => 'k@example.org;p;k@example.org;p;;;first',
            12 => 'l@example.org;p;l@example.org;p;;mail.new.example',
            13 => '',
            14 => 'm@example.org;0012;m@example.org;p;login only;imap.other.example;',
        ];
        $this->assertSame(['saved' => 2, 'issues' => 10], $this->import(self::HEAD."\n".implode("\n", $lines)));
        $this->assertSame([
            3 => 'source_address_invalid', 4 => 'dest_address_invalid', 5 => 'source_password_damaged', 6 => 'dest_password_damaged', 7 => 'source_password_missing',
            8 => 'dest_repeated', 9 => 'cells_shifted,dest_address_invalid', 10 => 'source_server_invalid', 11 => 'priority_invalid', 12 => 'same_mailbox',
        ], $this->issues());
        $this->assertSame(2, (int) $this->owner()->table('import_issues')->where('line', 8)->value('other_line'));
        $this->assertSame('0012', $this->stored('m@example.org', 'source'));
        $box = $this->owner()->table('mailboxes')->where('dest_user', 'm@example.org')->first();
        $this->assertSame(['login only', 'imap.other.example'], [$box->source_user, $box->source_host]);
        // Only the damaged password has to be typed again.
        $this->assertNull($this->stored('e@example.org', 'source'));
        $this->assertSame('p', $this->stored('e@example.org', 'dest'));
        $this->assertNotNull($this->owner()->table('import_issues')->where('line', 5)->value('mailbox_id'));
    }

    public function test_google_app_passwords(): void
    {
        $file = self::HEAD."\na@example.org;abcd efgh ijkl mnop;a@example.org;any\nb@example.org;MyUsualPassword1!;b@example.org;any\nc@example.org;abcd\u{a0}efgh\u{a0}ijkl\u{a0}mnop;c@example.org;any";
        $this->assertSame(['saved' => 2, 'issues' => 1], $this->import($file, 'google'));
        $this->assertSame('abcdefghijklmnop', $this->stored('a@example.org', 'source'));
        $this->assertSame('abcdefghijklmnop', $this->stored('c@example.org', 'source'));
        $this->assertSame([3 => 'source_not_an_app_password'], $this->issues());
    }

    public function test_microsoft_needs_no_password_but_an_access(): void
    {
        $this->assertSame(['saved' => 1, 'issues' => 0], $this->import("email_source;email_destination;mot_de_passe_destination\na@example.org;b@example.org;p", 'microsoft'));
        app(Migrations::class)->requestLaunch($this->transfer);
        try {
            app(Migrations::class)->queue($this->transfer, 'check');
            $this->fail('accepted');
        } catch (RuleBroken $e) {
            $this->assertSame('microsoft_access_missing', $e->getMessage());
        }
        $id = '11111111-2222-4333-8444-555555555555';
        foreach ([[$id, $id], ['nope', 'a-real-secret~value'], [$id, 'short']] as [$directory, $secret]) {
            try {
                app(Vault::class)->storeMicrosoft($this->transfer, 'source', $directory, $id, $secret);
                $this->fail('accepted');
            } catch (\InvalidArgumentException) {
            }
        }
        app(Vault::class)->storeMicrosoft($this->transfer, 'source', $id, $id, 'a-real-secret~value');
        $this->assertSame(1, app(Migrations::class)->queue($this->transfer, 'check'));
        $this->assertStringNotContainsString('a-real-secret', json_encode($this->owner()->select('select * , encode(sealed, \'escape\') from microsoft_apps')));
    }

    /** Required test 7 on the real import. */
    public function test_hostile_files_have_no_effect(): void
    {
        $file = self::HEAD."\n--delete2@example.org;\$(rm -rf /);`id`@example.org;\"'; drop table runs; --\"\n=cmd|'/c calc'!A1@example.org;p;x@example.org;p\n"
            ."<script>alert(1)</script>@example.org;p;y@example.org;p\nz@example.org;--password1=x;z@example.org;--delete2\n\"a\nb@example.org\";p;w@example.org;p";
        $this->import($file);
        $this->assertSame('$(rm -rf /)', $this->stored('`id`@example.org', 'source'));
        $this->assertSame('--delete2', $this->stored('z@example.org', 'dest'));
        $issues = $this->issues();
        $this->assertSame('source_address_invalid', $issues[4]);
        $this->assertSame('quote_not_closed', $issues[6]);
        $csv = CsvWriter::write([['=1+1', '+x', '-x', '@x', "\t=x", 'ok', -5, 'a,=1+1,"b', null]]);
        $this->assertSame("\xEF\xBB\xBF\"'=1+1\";\"'+x\";\"'-x\";\"'@x\";\"'\t=x\";\"ok\";\"-5\";\"a,=1+1,\"\"b\";\"\"\r\n", $csv);
    }

    public function test_an_unclosed_quote_does_not_leak_the_passwords_that_follow(): void
    {
        $this->import(self::HEAD."\na@example.org;\"secret-one;a@example.org;p\nb@example.org;secret-two;b@example.org;p");
        $this->assertSame([2 => 'quote_not_closed'], $this->issues());
        $this->assertStringNotContainsString('secret-', json_encode($this->owner()->select('select * from import_issues')));
    }

    public function test_whole_files_that_cannot_be_used(): void
    {
        $refused = function (string $bytes, string $code): void {
            try {
                (new CsvReader)->read($bytes, ['source_email', 'source_password', 'dest_email', 'dest_password']);
                $this->fail($code);
            } catch (ImportRefused $e) {
                $this->assertSame($code, $e->getMessage());
            }
        };
        $refused('', 'file_empty');
        $refused(self::HEAD."\n;;;;\n", 'file_empty');
        $refused("PK\x03\x04rest", 'file_is_excel');
        $refused(str_repeat('x', CsvReader::MAX_BYTES + 1), 'file_too_large');
        $refused("a;b;c\n1;2;3", 'columns_missing');
        $refused("source;source;destination\n1;2;3", 'columns_repeated');
        $refused(self::HEAD.str_repeat("\na@b.org;p;c@d.org;p", CsvReader::MAX_ROWS + 1), 'too_many_rows');
        $refused("\x00\x01\x02", 'file_unreadable');
    }

    public function test_a_second_import_updates_without_duplicates(): void
    {
        $this->import(self::HEAD."\na@example.org;one;a@example.org;p\nbad;p;b@example.org;p");
        $this->assertSame(['saved' => 2, 'issues' => 0], $this->import(self::HEAD."\na@example.org;two;A@example.org;p\nb@example.org;p;b@example.org;p"));
        $this->assertSame([], $this->issues());
        $this->assertSame(2, $this->owner()->table('mailboxes')->count());
        $this->assertSame('two', $this->stored('A@example.org', 'source'));
    }
}
