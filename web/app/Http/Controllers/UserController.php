<?php

namespace App\Http\Controllers;

use App\Auth\Accounts;
use App\Models\User;
use App\Security\Audit;
use App\Tenancy\Tenancy;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

final class UserController
{
    public function __construct(private readonly Accounts $accounts, private readonly Audit $audit, private readonly Tenancy $tenancy)
    {
        Gate::authorize('manage');
    }

    public function index(): View
    {
        return view('users.index', [
            'users' => User::query()->where('tenant_id', $this->tenancy->idOrFail())->orderBy('created_at')->get(),
            'organisation' => DB::connection('app')->table('tenants')->where('id', $this->tenancy->idOrFail())->value('name'),
        ]);
    }

    public function invite(Request $request): RedirectResponse
    {
        $data = $request->validate(['name' => 'required|string|max:200', 'email' => 'required|email|max:320', 'role' => 'required|in:manager,viewer']);
        $id = (string) Str::uuid();
        try {
            DB::connection('app')->table('users')->insert(['id' => $id, 'tenant_id' => $this->tenancy->idOrFail(), 'role' => $data['role'],
                'name' => $data['name'], 'email' => strtolower($data['email']), 'language' => app()->getLocale()]);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['email' => __('users.taken')]);
        }
        $this->accounts->sendLink($this->find($id), 'invitation');
        $this->audit->record('user.invited', $id, ['role' => $data['role']]);

        return redirect('/users')->with('status', __('users.invited', ['email' => $data['email']]));
    }

    public function resend(string $user): RedirectResponse
    {
        $user = $this->other($user);
        abort_if($user->password !== null, 404);
        $this->accounts->sendLink($user, 'invitation');
        $this->audit->record('user.invited_again', $user->id);

        return redirect('/users')->with('status', __('users.invited', ['email' => $user->email]));
    }

    public function resetTwoFactor(string $user): RedirectResponse
    {
        $user = $this->other($user);
        abort_if($user->totp_confirmed_at === null, 404);
        $this->accounts->resetTwoFactor($user);
        $this->audit->record('user.two_factor_reset', $user->id);

        return redirect('/users')->with('status', __('users.two_factor_reset', ['name' => $user->name]));
    }

    public function remove(string $user): RedirectResponse
    {
        $user = $this->other($user);
        $this->accounts->closeSessions($user);
        User::query()->where('tenant_id', $this->tenancy->idOrFail())->whereKey($user->id)->delete();
        $this->audit->record('user.removed', $user->id, ['email' => $user->email]);

        return redirect('/users')->with('status', __('users.removed', ['name' => $user->name]));
    }

    private function find(string $id): User
    {
        return User::query()->where('tenant_id', $this->tenancy->idOrFail())->findOrFail($id);
    }

    /** Nobody can lock themselves out, so an organisation always keeps a manager. */
    private function other(string $id): User
    {
        abort_if($id === request()->user()->id, 403);

        return $this->find($id);
    }
}
