<?php

namespace App\Http\Controllers;

use App\Auth\Accounts;
use App\Exceptions\RuleBroken;
use App\Import\CsvWriter;
use App\Models\Transfer;
use App\Security\ServerName;
use App\Services\Destination;
use App\Services\Migrations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

final class DestinationController
{
    public function __construct(private readonly Destination $destination) {}

    private function find(string $id): Transfer
    {
        Gate::authorize('manage');
        $transfer = Transfer::query()->findOrFail($id);
        abort_unless(Destination::canCreate($transfer), 404);

        return $transfer;
    }

    public function access(Request $request, string $transfer): RedirectResponse
    {
        $transfer = $this->find($transfer);
        $data = $request->validate(['admin_address' => 'required|string|max:300', 'admin_user' => 'required|email|max:320', 'admin_password' => 'required|string|max:1000']);
        // The address is usually pasted from a browser; only the server name matters.
        $host = ServerName::normalise((string) preg_replace('~^https://|(:443)?(/.*)?$~i', '', trim($data['admin_address'])));
        if (! ServerName::valid($host)) {
            throw ValidationException::withMessages(['admin_address' => __('destination.address_invalid')]);
        }
        $this->destination->giveAccess($transfer, $host, trim($data['admin_user']), (string) $request->request->get('admin_password'));

        return redirect("/migrations/{$transfer->id}/accounts");
    }

    public function forget(string $transfer): RedirectResponse
    {
        $transfer = $this->find($transfer);
        $this->destination->forgetAccess($transfer);

        return redirect("/migrations/{$transfer->id}/accounts")->with('status', __('destination.forgotten'));
    }

    /** Creates what is missing, and tests the accounts that are already complete. */
    public function create(Request $request, string $transfer, Migrations $migrations): RedirectResponse
    {
        $transfer = $this->find($transfer);
        $request->validate(['confirmed' => 'accepted'], ['confirmed.accepted' => __('destination.confirm_first')]);
        $this->destination->create($transfer);
        $others = $transfer->mailboxes()->whereIn('state', ['draft', 'failed'])->pluck('id')->all();
        try {
            $others === [] || $migrations->queue($transfer, 'check', $others);
        } catch (RuleBroken) {
            // Those accounts miss a password: the next page says so.
        }

        return redirect("/migrations/{$transfer->id}/results");
    }

    public function passwords(Request $request, string $transfer, Accounts $accounts): Response
    {
        $transfer = $this->find($transfer);
        $code = $request->validate(['code' => 'required|string|max:40'])['code'];
        $user = $request->user();
        $key = 'passwords:'.$user->id;
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages(['code' => __('auth.wait', ['minutes' => (int) ceil(RateLimiter::availableIn($key) / 60)])]);
        }
        RateLimiter::hit($key, 900);
        if (! $accounts->verifySecondFactor($user, $code)) {
            throw ValidationException::withMessages(['code' => __('destination.code_refused')]);
        }
        RateLimiter::clear($key);
        if ($this->destination->waitingPasswords($transfer) === 0) {
            throw ValidationException::withMessages(['code' => __('destination.already_taken')]);
        }
        // The request waits for the copy service: one at a time for each customer.
        $list = Cache::lock('handover:'.$transfer->tenant_id, 40)->get(fn (): ?array => $this->destination->takePasswords($transfer));
        if (! is_array($list)) {
            throw ValidationException::withMessages(['code' => __('destination.no_answer')]);
        }

        return new Response(CsvWriter::write([[__('migrations.dest_account'), __('destination.password')], ...$list]), 200,
            ['Content-Type' => 'text/csv; charset=utf-8', 'Content-Disposition' => 'attachment; filename="mailportage-passwords.csv"', 'Cache-Control' => 'no-store']);
    }
}
