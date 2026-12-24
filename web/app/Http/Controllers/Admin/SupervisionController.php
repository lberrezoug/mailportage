<?php

namespace App\Http\Controllers\Admin;

use App\Admin\Approvals;
use App\Admin\Journal;
use App\Admin\Supervision;
use App\Services\Migrations;
use App\Tenancy\Tenancy;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use stdClass;

final class SupervisionController
{
    public function __construct(private readonly Supervision $supervision, private readonly Approvals $approvals, private readonly Tenancy $tenancy) {}

    public function index(): View
    {
        return view('admin.supervision', ['settings' => $this->supervision->settings(), 'places' => $this->supervision->places(), 'figures' => $this->supervision->figures(),
            'holds' => $this->supervision->holds(), 'waiting' => $this->approvals->waiting(), 'active' => $this->supervision->active()]);
    }

    private function find(string $id): stdClass
    {
        return DB::connection('admin')->selectOne('select t.id, t.tenant_id, c.name customer, t.attested_name, t.attested_at, t.created_at
            from transfers t join tenants c on c.id = t.tenant_id where t.id = ?', [$id]) ?? abort(404);
    }

    public function migration(string $transfer): View
    {
        $row = $this->find($transfer);

        return view('admin.migration', ['row' => $row, 'overview' => $this->supervision->overview($row->tenant_id, $row->id), 'waiting' => $this->approvals->find($transfer)]);
    }

    public function approve(Request $request, string $transfer): RedirectResponse
    {
        $version = $request->validate(['version' => 'required|string|max:60'])['version'];
        if (! $this->approvals->approve($transfer, $version)) {
            throw ValidationException::withMessages(['version' => __('admin.changed_meanwhile')]);
        }

        return redirect('/admin')->with('status', __('admin.approved'));
    }

    public function refuse(Request $request, string $transfer): RedirectResponse
    {
        $note = $request->validate(['note' => ['required', 'string', 'max:500']])['note'];
        abort_unless($this->approvals->refuse($transfer, $note), 404);

        return redirect('/admin')->with('status', __('admin.refused'));
    }

    public function stop(string $transfer, Migrations $migrations): RedirectResponse
    {
        $row = $this->find($transfer);
        $this->tenancy->run($row->tenant_id, function () use ($row, $migrations): void {
            $t = $this->supervision->overview($row->tenant_id, $row->id)->transfer;
            $t->mailboxes()->where('wanted', true)->update(['wanted' => false]);
            $migrations->stop($t);
        });

        return back()->with('status', __('migrations.stopping'));
    }

    public function pause(Request $request): RedirectResponse
    {
        $paused = $request->validate(['paused' => 'required|boolean'])['paused'];
        $this->supervision->pause((bool) $paused);

        return redirect('/admin')->with('status', __($paused ? 'admin.paused_done' : 'admin.resumed_done'));
    }

    public function emergency(): RedirectResponse
    {
        $count = $this->supervision->emergency();

        return redirect('/admin')->with('status', trans_choice('admin.emergency_done', $count, ['count' => $count]));
    }

    public function release(Request $request): RedirectResponse
    {
        $data = $request->validate(['customer' => 'required|uuid', 'host' => 'required|string|max:253']);
        $this->supervision->release($data['customer'], $data['host']);

        return redirect('/admin')->with('status', __('admin.released', ['host' => $data['host']]));
    }

    public function journal(Request $request, Journal $journal): View
    {
        $data = $request->validate(['q' => 'nullable|string|max:200', 'before' => 'nullable|integer']);
        $entries = $journal->entries(null, trim($data['q'] ?? ''), isset($data['before']) ? (int) $data['before'] : null);

        return view('admin.journal', ['entries' => array_slice($entries, 0, Journal::PAGE), 'q' => $data['q'] ?? '',
            'next' => count($entries) > Journal::PAGE ? $entries[Journal::PAGE - 1]->id : null]);
    }
}
