<?php

namespace App\Http\Controllers;

use App\Import\CsvWriter;
use App\Import\ImportRefused;
use App\Import\MailboxImport;
use App\Models\Mailbox;
use App\Models\Run;
use App\Models\Transfer;
use App\Security\Audit;
use App\Security\ServerName;
use App\Security\Vault;
use App\Services\Destination;
use App\Services\Migrations;
use App\Services\Overview;
use App\Services\Reasons;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use InvalidArgumentException;

final class MigrationController
{
    public function __construct(private readonly Migrations $migrations, private readonly Audit $audit, private readonly Destination $destination) {}

    private function find(string $id): Transfer
    {
        return Transfer::query()->findOrFail($id);
    }

    private function mailbox(Transfer $transfer, string $id): Mailbox
    {
        return $transfer->mailboxes()->findOrFail($id);
    }

    public function index(): View
    {
        return view('migrations.index', ['overviews' => Transfer::query()->latest()->get()->map(fn (Transfer $t): Overview => new Overview($t))]);
    }

    public function create(): View
    {
        Gate::authorize('manage');

        return view('migrations.create');
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('manage');
        $profiles = array_keys((array) config('providers'));
        $rules = ['name' => ['required', 'string', 'max:200', 'not_regex:/\p{C}/u'], 'attested' => 'accepted', 'follow' => 'required|boolean',
            'include_junk' => 'boolean', 'include_bin' => 'boolean', 'after_cutover' => 'boolean'];
        foreach (['source', 'dest'] as $side) {
            $known = config('providers.'.$request->string($side.'_profile').'.host') !== null;
            $rules += [$side.'_profile' => ['required', Rule::in($profiles)], $side.'_port' => ['nullable', Rule::in(['993', '143'])],
                $side.'_host' => $known ? ['nullable'] : ['required', new ServerName]];
        }
        $data = $request->validate($rules);
        foreach (['source', 'dest'] as $side) {
            $fixed = config("providers.{$data[$side.'_profile']}.host");
            $data[$side.'_host'] = $fixed ?? $data[$side.'_host'];
            $data[$side.'_port'] = $fixed !== null ? 993 : (int) ($data[$side.'_port'] ?? 993);
        }
        $data['follow_days'] = $data['follow'] ? 14 : 0;
        foreach (['include_junk', 'include_bin', 'after_cutover'] as $box) {
            $data[$box] = (bool) ($data[$box] ?? false);
        }
        $transfer = $this->migrations->create($request->user(), $data, true);

        return redirect("/migrations/{$transfer->id}/prepare");
    }

    public function prepare(string $transfer): View
    {
        Gate::authorize('manage');
        $transfer = $this->find($transfer);

        return view('migrations.prepare', ['transfer' => $transfer,
            'access' => DB::connection('app')->table('microsoft_apps')->where('transfer_id', $transfer->id)->get(['side', 'client_id'])->keyBy('side')]);
    }

    public function microsoft(Request $request, string $transfer, string $side): RedirectResponse
    {
        Gate::authorize('manage');
        $transfer = $this->find($transfer);
        abort_unless(($side === 'source' ? $transfer->source_profile : $transfer->dest_profile) === 'microsoft', 404);
        $data = $request->validate(['directory' => 'required|string|max:100', 'client' => 'required|string|max:100', 'secret' => 'required|string|max:300']);
        try {
            app(Vault::class)->storeMicrosoft($transfer, $side, trim($data['directory']), trim($data['client']), trim($data['secret']));
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['secret' => __('migrations.microsoft_invalid')]);
        }
        $this->audit->record('microsoft.access_saved', $transfer->id, ['side' => $side]);

        return back()->with('status', __('migrations.microsoft_saved'));
    }

    public function script(): Response
    {
        return new Response((string) file_get_contents(base_path('../scripts/microsoft365.ps1')), 200,
            ['Content-Type' => 'text/plain; charset=utf-8', 'Content-Disposition' => 'attachment; filename="microsoft365.ps1"']);
    }

    public function accounts(string $transfer): View
    {
        Gate::authorize('manage');
        $transfer = $this->find($transfer);

        return view('migrations.accounts', ['transfer' => $transfer, 'overview' => new Overview($transfer), 'creates' => Destination::canCreate($transfer),
            'admin' => $this->destination->admin($transfer), 'task' => $this->destination->task($transfer),
            'issues' => DB::connection('app')->table('import_issues')->where('transfer_id', $transfer->id)->orderBy('line')->get()]);
    }

    public function template(string $transfer): Response
    {
        $transfer = $this->find($transfer);
        $columns = ['email_source', 'mot_de_passe_source', 'email_destination', 'mot_de_passe_destination', 'utilisateur_source', 'serveur_source', 'priorite'];
        if (app()->getLocale() !== 'fr') {
            $columns = ['source_email', 'source_password', 'destination_email', 'destination_password', 'source_user', 'source_server', 'priority'];
        }
        if ($transfer->source_profile === 'microsoft') {
            unset($columns[1]);
        }
        if ($transfer->dest_profile === 'microsoft') {
            unset($columns[3]);
        }

        return $this->csv([array_values($columns)], 'mailportage.csv');
    }

    /** @param iterable<list<string|int|null>> $rows */
    private function csv(iterable $rows, string $name): Response
    {
        return new Response(CsvWriter::write($rows), 200, ['Content-Type' => 'text/csv; charset=utf-8', 'Content-Disposition' => "attachment; filename=\"$name\""]);
    }

    public function import(Request $request, string $transfer, MailboxImport $import): RedirectResponse
    {
        Gate::authorize('manage');
        $transfer = $this->find($transfer);
        $file = $request->validate(['file' => 'required|file|max:2048'])['file'];
        $bytes = (string) file_get_contents($file->getRealPath());
        // The file holds passwords: it is gone before anything else happens.
        unlink($file->getRealPath());
        try {
            $result = $import->run($transfer, $bytes);
        } catch (ImportRefused $e) {
            $columns = implode(', ', array_map(fn (string $c): string => __("import.column.$c"), $e->details['columns'] ?? []));
            throw ValidationException::withMessages(['file' => __('import.'.$e->getMessage(), ['columns' => $columns, 'max' => $e->details['max'] ?? 0])]);
        }

        $this->destination->refresh($transfer);

        return redirect("/migrations/{$transfer->id}/accounts")->with('status', trans_choice('import.saved', $result['saved'], ['count' => $result['saved']]));
    }

    /** Adds one account, or corrects a line of the file. */
    public function addAccount(Request $request, string $transfer): RedirectResponse
    {
        Gate::authorize('manage');
        $transfer = $this->find($transfer);
        $data = $request->validate(['source_user' => 'required|string|max:320', 'dest_user' => 'required|email|max:320', 'source_password' => 'nullable|string|max:1000',
            'dest_password' => 'nullable|string|max:1000', 'issue' => 'nullable|uuid']);
        $passwords = $this->passwords($transfer, $request, required: true);
        $this->migrations->saveMailbox($transfer, $data['source_user'], $data['dest_user'], $passwords['source'], $passwords['dest']);
        if (isset($data['issue'])) {
            DB::connection('app')->table('import_issues')->where('transfer_id', $transfer->id)->where('id', $data['issue'])->delete();
        }

        $this->destination->refresh($transfer);

        return redirect("/migrations/{$transfer->id}/accounts")->with('status', __('migrations.account_saved', ['account' => $data['dest_user']]));
    }

    /** @return array{source: string|null, dest: string|null} */
    private function passwords(Transfer $transfer, Request $request, bool $required): array
    {
        $out = [];
        foreach (['source' => $transfer->source_profile, 'dest' => $transfer->dest_profile] as $side => $profile) {
            // Read from the raw request: Laravel trims the other fields, a password must stay as typed.
            $typed = $request->request->get($side.'_password');
            $typed = is_string($typed) ? $typed : '';
            if ($typed === '' && ! $required) {
                $out[$side] = null;

                continue;
            }
            [$out[$side], $code] = MailboxImport::password($profile, $typed);
            if ($code !== null && ! ($required && MailboxImport::mayBeCreated($transfer, $side, $code))) {
                throw ValidationException::withMessages([$side.'_password' => Reasons::explain($transfer, $side.'_'.$code)['title'].'. '.Reasons::explain($transfer, $side.'_'.$code)['action']]);
            }
        }

        return $out;
    }

    public function check(Request $request, string $transfer): RedirectResponse
    {
        Gate::authorize('manage');
        $transfer = $this->find($transfer);
        $ids = $request->validate(['mailboxes' => 'sometimes|array|max:2000', 'mailboxes.*' => 'uuid'])['mailboxes'] ?? null;
        $this->migrations->queue($transfer, 'check', $ids);

        return redirect("/migrations/{$transfer->id}/results");
    }

    public function results(string $transfer): View
    {
        Gate::authorize('manage');
        $transfer = $this->find($transfer);

        $tenant = DB::connection('app')->table('tenants')->where('id', $transfer->tenant_id)->first(['trusted', 'always_approve']);

        return view('migrations.results', ['transfer' => $transfer, 'overview' => new Overview($transfer),
            'needsApproval' => $transfer->state !== 'approved' && (! $tenant->trusted || $tenant->always_approve)]);
    }

    public function launch(Request $request, string $transfer): RedirectResponse
    {
        Gate::authorize('manage');
        $transfer = $this->find($transfer);
        $accepted = $request->validate(['accepted' => 'sometimes|array|max:2000', 'accepted.*' => 'uuid'])['accepted'] ?? [];
        $ready = $transfer->mailboxes()->where('state', 'ready')
            ->where(fn ($q) => $q->whereRaw("warnings = '{}'")->orWhereIn('id', $accepted))->pluck('id')->all();
        if ($ready === []) {
            throw ValidationException::withMessages(['launch' => __('migrations.nothing_ready')]);
        }
        $state = $this->migrations->launch($transfer, $ready);

        return redirect("/migrations/{$transfer->id}")->with('status', trans_choice($state === 'approved' ? 'migrations.launched' : 'migrations.waiting_approval', count($ready), ['count' => count($ready)]));
    }

    public function show(Request $request, string $transfer): View|RedirectResponse
    {
        $transfer = $this->find($transfer);
        $overview = new Overview($transfer);
        if (! $overview->launched() && Gate::allows('manage')) {
            return redirect("/migrations/{$transfer->id}/".($overview->mailboxes->isEmpty() ? 'prepare' : ($overview->in('draft')->count() === $overview->mailboxes->count() ? 'accounts' : 'results')));
        }

        $groups = ['doing' => ['running', 'checking', 'paused_quota'], 'failed' => ['failed'], 'waiting' => ['queued', 'draft', 'ready', 'stopped'], 'done' => Overview::FINISHED];
        $filters = ['all' => $overview->mailboxes->count()] + array_map(fn (array $states): int => $overview->in(...$states)->count(), $groups);
        $filter = array_key_exists((string) $request->query('show'), $filters) ? (string) $request->query('show') : 'all';
        $q = trim(mb_substr((string) $request->query('q'), 0, 200));
        $found = ($filter === 'all' ? $overview->mailboxes : $overview->in(...$groups[$filter]))
            ->filter(fn (Mailbox $m): bool => $q === '' || mb_stripos($m->dest_user.' '.$m->source_user, $q) !== false)->values();
        if ($filter === 'all' && $q === '') {
            // The accounts to correct already have their own list above.
            $found = $found->reject(fn (Mailbox $m): bool => $m->state === 'failed')->values();
        }
        $shown = $request->boolean('all') ? $found : $found->take(12);

        return view('migrations.show', ['transfer' => $transfer, 'overview' => $overview, 'filters' => $filters, 'filter' => $filter, 'q' => $q,
            'shown' => $shown, 'more' => $found->count() - $shown->count()]);
    }

    /** "failed" = only the accounts in failure or stopped, "all" = copy what is new everywhere. */
    public function again(Request $request, string $transfer): RedirectResponse
    {
        Gate::authorize('manage');
        $transfer = $this->find($transfer);
        $what = $request->validate(['what' => 'required|in:failed,all'])['what'];
        $states = $what === 'failed' ? ['failed', 'stopped'] : ['success', 'warnings', 'failed', 'stopped'];
        $ids = $transfer->mailboxes()->whereIn('state', $states)->pluck('id')->all();
        $count = $ids === [] ? 0 : $this->migrations->queue($transfer, 'sync', $ids);

        return redirect("/migrations/{$transfer->id}")->with('status', trans_choice('migrations.queued', $count, ['count' => $count]));
    }

    public function stop(string $transfer): RedirectResponse
    {
        Gate::authorize('manage');
        $transfer = $this->find($transfer);
        $transfer->mailboxes()->where('wanted', true)->update(['wanted' => false]);
        $this->migrations->stop($transfer);

        return redirect("/migrations/{$transfer->id}")->with('status', __('migrations.stopping'));
    }

    public function account(string $transfer, string $mailbox): View
    {
        $transfer = $this->find($transfer);
        $overview = new Overview($transfer);
        $mailbox = $overview->mailboxes->firstWhere('id', $mailbox) ?? abort(404);

        return view('migrations.account', ['transfer' => $transfer, 'overview' => $overview, 'mailbox' => $mailbox,
            'runs' => $mailbox->runs()->orderByDesc('queued_at')->limit(20)->get(['id', 'kind', 'state', 'status', 'reason', 'queued_at', 'started_at', 'finished_at', 'progress', 'report', 'not_before']),
            'log' => Run::query()->where('mailbox_id', $mailbox->id)->whereNotNull('log')->orderByDesc('queued_at')->value('id')]);
    }

    /** New passwords, then a test or a copy depending on where the account stands. */
    public function correct(Request $request, string $transfer, string $mailbox): RedirectResponse
    {
        Gate::authorize('manage');
        $transfer = $this->find($transfer);
        $box = $this->mailbox($transfer, $mailbox);
        $passwords = $this->passwords($transfer, $request, required: false);
        if ($passwords['source'] === null && $passwords['dest'] === null) {
            throw ValidationException::withMessages(['password' => __('migrations.type_password')]);
        }
        foreach ($passwords as $side => $password) {
            if ($password !== null) {
                app(Vault::class)->store($transfer, $box, $side, $password);
            }
        }
        DB::connection('app')->table('import_issues')->where('mailbox_id', $box->id)->delete();
        $this->audit->record('mailbox.password_changed', $box->id);
        if ($request->boolean('stay')) {
            return redirect("/migrations/{$transfer->id}/accounts")->with('status', __('migrations.account_saved', ['account' => $box->dest_user]));
        }

        return $this->restart($transfer, $box);
    }

    public function restartAccount(string $transfer, string $mailbox): RedirectResponse
    {
        Gate::authorize('manage');
        $transfer = $this->find($transfer);

        return $this->restart($transfer, $this->mailbox($transfer, $mailbox));
    }

    private function restart(Transfer $transfer, Mailbox $box): RedirectResponse
    {
        $copied = $transfer->state === 'approved' && $box->runs()->where('kind', 'sync')->exists();
        $this->migrations->queue($transfer, $copied ? 'sync' : 'check', [$box->id]);

        return ($copied ? back() : redirect("/migrations/{$transfer->id}/results"))->with('status', __($copied ? 'migrations.restarted' : 'migrations.testing', ['account' => $box->dest_user]));
    }

    public function stopAccount(string $transfer, string $mailbox): RedirectResponse
    {
        Gate::authorize('manage');
        $transfer = $this->find($transfer);
        $box = $this->mailbox($transfer, $mailbox);
        $box->update(['wanted' => false]);
        $this->migrations->stop($transfer, $box->id);

        return back()->with('status', __('migrations.stopping'));
    }

    public function removeAccount(string $transfer, string $mailbox): RedirectResponse
    {
        Gate::authorize('manage');
        $transfer = $this->find($transfer);
        $box = $this->mailbox($transfer, $mailbox);
        $this->migrations->stop($transfer, $box->id);
        $box->delete();
        $this->audit->record('mailbox.removed', $box->id, ['account' => $box->dest_user]);

        return back()->with('status', __('migrations.account_removed', ['account' => $box->dest_user]));
    }

    /** The accounts to correct, to send to the people concerned. No password. */
    public function problems(string $transfer): Response
    {
        $transfer = $this->find($transfer);
        $rows = [[__('migrations.source_account'), __('migrations.dest_account'), __('migrations.problem'), __('migrations.what_to_do')]];
        foreach ((new Overview($transfer))->in('failed') as $m) {
            $why = Reasons::explain($transfer, $m->reason);
            $rows[] = [$m->source_user, $m->dest_user, $why['title'], $why['action']];
        }

        return $this->csv($rows, 'mailportage-problems.csv');
    }
}
