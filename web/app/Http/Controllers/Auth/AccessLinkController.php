<?php

namespace App\Http\Controllers\Auth;

use App\Auth\Accounts;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

/** Invitations and forgotten passwords: both end by choosing a password. */
final class AccessLinkController
{
    public function __construct(private readonly Accounts $accounts) {}

    private function user(string $token): User
    {
        return $this->accounts->provider()->retrieveByLink($token) ?? abort(410);
    }

    public function form(string $token): View
    {
        return view('auth.password', ['user' => $this->user($token), 'token' => $token]);
    }

    public function save(Request $request, string $token): RedirectResponse
    {
        $user = $this->user($token);
        $data = $request->validate(['password' => ['required', 'string', 'max:200', 'confirmed', Password::min(12)->uncompromised()]]);
        $this->accounts->setPassword($user, $data['password']);
        if ($user->totp_confirmed_at !== null) {
            return redirect('/login')->with('status', __('auth.password_saved'));
        }
        Auth::login($user);
        $request->session()->regenerate();

        return redirect('/two-factor');
    }

    public function forgotten(): View
    {
        return view('auth.forgotten');
    }

    public function sendReset(Request $request): RedirectResponse
    {
        $email = $request->validate(['email' => 'required|email|max:320'])['email'];
        $allowed = RateLimiter::attempt('reset:'.hash('sha256', strtolower($email)), 3, fn () => true, 3600)
            && RateLimiter::attempt('reset-ip:'.$request->ip(), 20, fn () => true, 3600);
        $user = $this->accounts->provider()->retrieveByCredentials(['email' => $email]);
        if ($allowed && $user !== null && $user->password !== null) {
            // After the answer: its duration must not tell whether the address exists.
            $id = $user->id;
            defer(function () use ($id): void {
                $accounts = app(Accounts::class);
                $user = $accounts->provider()->retrieveById($id);
                $user === null ?: $accounts->sendLink($user, 'reset');
            });
        }

        return redirect('/login')->with('status', __('auth.reset_sent'));
    }
}
