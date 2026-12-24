<?php

namespace Tests\Feature;

use App\Models\Transfer;
use App\Models\User;
use App\Reports\Missing;
use App\Services\Migrations;
use App\Tenancy\Tenancy;
use Illuminate\Support\Str;
use Tests\TestCase;

class ReportTest extends TestCase
{
    private string $tenant;

    private User $ann;

    private string $id;

    private string $box;

    private const REFUSED = '- msg INBOX.R&AOk-sum&AOk-s/12 {900} could not append ( Subject:[=cmd|x (1), [draft]], Date:["23-Dec-2026 10:00:00 +0000"], Size:[900], Flags:[\Seen] ) to folder INBOX.R&AOk-sum&AOk-s: 12 NO message too large';

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = $this->tenant('A');
        $this->ann = $this->user($this->tenant);
        [$transfer, $box] = $this->transfer($this->tenant, $this->ann);
        $this->id = $transfer->id;
        $this->box = $box->id;
        $this->signIn($this->ann);
    }

    private function signIn(User $user, string $language = 'en'): void
    {
        $this->actingAs($user)->withSession(['two_factor' => $user->id, 'language' => $language]);
    }

    /** What the copy service writes at the end of a copy. */
    private function copied(string $box, array $progress = [], array $report = [], string $at = '2026-12-20 10:00:00+00', string $status = 'success', ?string $reason = null): void
    {
        $progress += ['complete' => true, 'source_messages' => 1200, 'missing_on_dest' => 0, 'no_header' => 0, 'source_duplicates' => 0, 'copied' => 1200, 'copied_bytes' => 5000];
        $report += ['source_folders' => ['INBOX' => ['messages' => 1000, 'bytes' => 4000], 'Sent' => ['messages' => 200, 'bytes' => 1000]],
            'dest_folders' => ['INBOX' => ['messages' => 1003, 'bytes' => 4100], 'Sent Items' => ['messages' => 200, 'bytes' => 1000]],
            'to' => ['INBOX' => 'INBOX', 'Sent' => 'Sent Items'], 'plan' => ['skipped' => [['name' => 'Junk', 'reason' => 'junk']]], 'errors' => []];
        // As the owner, without the rules of a launch: only the outcome matters here.
        $this->owner()->statement('alter table runs disable trigger run_rules');
        $this->owner()->table('runs')->insert(['id' => (string) Str::uuid(), 'tenant_id' => $this->tenant, 'mailbox_id' => $box, 'kind' => 'sync', 'state' => 'done', 'status' => $status, 'reason' => $reason, 'source_host' => 'mail.old.example', 'dest_host' => 'mail.new.example',
            'finished_at' => $at, 'progress' => json_encode($progress), 'report' => json_encode($report)]);
        $this->owner()->statement('alter table runs enable trigger run_rules');
        $this->owner()->table('mailboxes')->where('id', $box)->update(['state' => $status, 'reason' => $reason]);
    }

    private function second(string $dest): string
    {
        return app(Tenancy::class)->run($this->tenant, fn () => app(Migrations::class)->saveMailbox(
            Transfer::query()->findOrFail($this->id), 'b@example.org', $dest, self::PASSWORD, self::PASSWORD)->id);
    }

    public function test_the_figures_are_those_of_the_last_complete_copy(): void
    {
        $this->get("/migrations/{$this->id}/report")->assertOk()->assertSee(__('report.verdict_nothing'))->assertDontSee('report.pdf');
        $this->copied($this->box, ['source_messages' => 900, 'copied' => 900, 'copied_bytes' => 4000], at: '2026-12-18 10:00:00+00');
        $this->copied($this->box, ['copied' => 300, 'copied_bytes' => 1000]);
        // Checks and failures that came before do not count.
        $this->copied($this->box, ['source_messages' => 7, 'copied' => 0, 'copied_bytes' => 0], at: '2026-12-19 10:00:00+00', status: 'failed');
        $this->owner()->table('mailboxes')->update(['state' => 'success']);

        $page = $this->get("/migrations/{$this->id}/report")->assertOk()->assertSee('Everything is copied')->assertSee('1,200')->assertSee('1 / 1')->assertSee('Junk');
        $page->assertViewHas('report', fn ($r): bool => $r->totals() === ['source' => 1200, 'found' => 1200, 'missing' => 0, 'duplicates' => 0, 'copied' => 1200, 'bytes' => 5000, 'done' => 1, 'accounts' => 1]);

        // One account without a finished copy: never "everything is copied".
        $this->second('second@example.org');
        $this->get("/migrations/{$this->id}/report")->assertOk()->assertDontSee('Everything is copied')->assertSee('Provisional report')->assertSee('1 / 2');
    }

    /** Each of these once looked like a copy without any gap. */
    public function test_everything_is_copied_is_never_said_too_early(): void
    {
        $verdict = function (string $expected, ?int $missing = null): void {
            $this->get("/migrations/{$this->id}/report")->assertOk()->assertViewHas('report', fn ($r): bool => [$r->verdict(), $missing ?? $r->totals()['missing']] === [$expected, $r->totals()['missing']]);
            $this->owner()->table('runs')->delete();
        };
        // Stopped or paused between two folders: the figures only cover what was reached.
        foreach ([['stopped', null], ['paused_quota', 'transfer_limit'], ['failed', 'too_many_errors']] as [$status, $reason]) {
            $this->copied($this->box, status: $status, reason: $reason);
            $verdict('nothing');
        }
        // The same after an older copy that had finished.
        $this->copied($this->box);
        $this->copied($this->box, at: '2026-12-21 10:00:00+00', status: 'failed', reason: 'source_auth');
        $verdict('partial');
        // The destination refused a whole folder, which imapsync then skips without counting its messages.
        $this->copied($this->box, ['errors' => 1], ['dest_folders' => ['INBOX' => ['messages' => 1000, 'bytes' => 1]]], status: 'warnings', reason: 'folder_refused');
        $verdict('gaps', 200);
        $this->copied($this->box, [], ['plan' => ['skipped' => [['name' => 'a*b', 'reason' => 'invalid_name']]]]);
        $verdict('gaps', 0);
        $this->copied($this->box, ['source_duplicates' => 2], status: 'warnings', reason: 'duplicates_ignored');
        $this->get("/migrations/{$this->id}/report")->assertViewHas('report', fn ($r): bool => $r->totals()['found'] === 1198);
        $verdict('duplicates', 0);
        // The account was corrected: the figures are those of another mailbox.
        $this->copied($this->box, [], ['source_user' => 'other@example.org']);
        $verdict('nothing');
        $this->copied($this->box, [], ['source_folders' => null, 'dest_folders' => null, 'truncated' => true]);
        $this->get("/migrations/{$this->id}/report")->assertSee('Too many folders to keep their details');
        $this->get("/migrations/{$this->id}/report.pdf")->assertOk();
        $verdict('complete', 0);
    }

    public function test_messages_not_copied_are_named(): void
    {
        $this->copied($this->box, ['missing_on_dest' => 2, 'no_header' => 1], ['errors' => [self::REFUSED, self::REFUSED, 'Host2 failure: something else']], status: 'warnings', reason: 'append_refused');
        $this->get("/migrations/{$this->id}/report")->assertOk()->assertSee('not everything could be copied')->assertSee('=cmd|x (1), [draft]')->assertSee('INBOX.Résumés')
            ->assertSee('NO message too large')->assertSee('2 other messages are not described here');

        $csv = $this->get("/migrations/{$this->id}/not-copied.csv")->assertOk()->getContent();
        $this->assertStringContainsString('INBOX.Résumés', $csv);
        $this->assertStringNotContainsString('"=cmd', $csv);
        $this->assertSame(1, substr_count($csv, 'message too large'));
    }

    public function test_lines_of_the_copy(): void
    {
        $m = Missing::read('a@example.org', '- msg INBOX/122 {0} S[40161] F[] I[23-Dec-2026] could not be fetched: * BYE Server shutting down.');
        $this->assertSame(['INBOX', '', 40161, '* BYE Server shutting down.'], [$m->folder, $m->subject, $m->size, $m->answer]);
        $this->assertNull(Missing::read('a@example.org', 'Host1 failure: Error login on [mail.old.example]'));
        $m = Missing::read('a@example.org', "- msg INBOX/1 {2} could not append ( Subject:[a\u{202E}b\x07], Date:[\"x\"], Size:[2], Flags:[] ) to folder INBOX: too big");
        $this->assertSame('a b ', $m->subject);
    }

    public function test_the_csv_compares_each_folder_with_its_own_destination(): void
    {
        $this->copied($this->box);
        $r = $this->get("/migrations/{$this->id}/report.csv")->assertOk()->assertHeader('Content-Disposition', 'attachment; filename="report-office.csv"');
        $this->assertStringContainsString('"Sent";"Sent Items";"200";"200"', str_replace(',', ';', $r->getContent()));
        $this->assertStringContainsString('"INBOX";"INBOX";"1000";"1003"', str_replace(',', ';', $r->getContent()));
    }

    public function test_the_pdf_in_both_languages_and_with_other_alphabets(): void
    {
        $arabic = $this->second('arabic@example.org');
        $this->copied($this->box, ['missing_on_dest' => 1], ['errors' => [self::REFUSED]], status: 'warnings', reason: 'append_refused');
        $folders = [];
        for ($i = 0; $i < 400; $i++) {
            $folders["Folder $i"] = ['messages' => $i, 'bytes' => $i];
        }
        $this->copied($arabic, [], ['source_folders' => ['&BkUGRAZB-' => ['messages' => 3, 'bytes' => 4], str_repeat('long name ', 40) => ['messages' => 1, 'bytes' => 1]] + $folders, 'to' => ['&BkUGRAZB-' => 'INBOX']]);
        foreach (['en', 'fr'] as $language) {
            $this->signIn($this->ann, $language);
            $pdf = $this->get("/migrations/{$this->id}/report.pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent();
            $this->assertStringStartsWith('%PDF-', $pdf);
            $this->assertStringContainsString('%%EOF', substr($pdf, -10));
            $this->assertStringNotContainsString(self::PASSWORD, $pdf);
            // Nothing in the file may open, run or fetch anything.
            $this->assertDoesNotMatchRegularExpression('~/(JavaScript|JS|Launch|EmbeddedFile|URI|OpenAction /S)\b~', $pdf);
        }
    }

    public function test_finishing_erases_the_passwords(): void
    {
        $this->copied($this->box);
        $secrets = fn (): int => $this->owner()->table('secrets')->count();
        $this->owner()->table('transfers')->update(['follow_until' => now()->addDays(5)]);
        $this->owner()->table('mailboxes')->update(['wanted' => true]);
        $this->get("/migrations/{$this->id}/report")->assertOk()->assertSee('Finish and delete the passwords');

        $this->signIn($this->user($this->tenant, 'viewer'));
        $this->get("/migrations/{$this->id}/report")->assertOk()->assertDontSee('Finish and delete');
        $this->get("/migrations/{$this->id}/report.pdf")->assertOk();
        $this->post("/migrations/{$this->id}/finish")->assertForbidden();
        $this->signIn($this->user($this->tenant('B')));
        $this->post("/migrations/{$this->id}/finish")->assertNotFound();
        $this->assertSame(2, $secrets());

        $this->signIn($this->ann);
        // A password that MailPortage has chosen, and that nobody has yet.
        $this->owner()->table('secrets')->where('side', 'dest')->update(['generated' => true]);
        $this->post("/migrations/{$this->id}/finish")->assertSessionHasErrors();
        $this->assertSame(2, $secrets());
        $this->owner()->table('secrets')->where('side', 'dest')->update(['handed_at' => now()]);

        $this->owner()->table('runs')->update(['state' => 'running', 'status' => null]);
        $this->post("/migrations/{$this->id}/finish")->assertSessionHasErrors();
        $this->assertSame(2, $secrets());
        $this->owner()->table('runs')->update(['state' => 'done', 'status' => 'success']);

        $this->post("/migrations/{$this->id}/finish")->assertSessionHasNoErrors()->assertRedirect("/migrations/{$this->id}/report");
        $this->assertSame(0, $secrets());
        $this->assertNull($this->owner()->table('transfers')->value('follow_until'));
        $this->assertFalse((bool) $this->owner()->table('mailboxes')->value('wanted'));
        $this->assertSame(1, $this->owner()->table('audit_log')->where('action', 'transfer.finished')->count());
        $this->get("/migrations/{$this->id}/report")->assertOk()->assertSee('No password of this migration is stored any more')->assertSee('1,200');
    }
}
