<?php

namespace App\Http\Controllers\Auth;

use App\Auth\Accounts;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

final class SignInController
{
    private const WAIT = 900;

    public function __construct(private readonly Accounts $accounts) {}

    public function form(Request $request): View|RedirectResponse
    {
        return Auth::check() ? redirect('/') : view('auth.login', ['recovery' => $request->boolean('recovery')]);
    }

    public function signIn(Request $request): RedirectResponse
    {
        $data = $request->validate(['email' => 'required|string|max:320', 'password' => 'required|string|max:1000', 'code' => 'nullable|string|max:40']);
        $email = hash('sha256', strtolower($data['email']));
        // The strict limit includes the visitor's address: nobody can lock out somebody else.
        $keys = ["login:$email:".$request->ip() => 5, 'login-ip:'.$request->ip() => 30, "login-all:$email" => 50];
        foreach ($keys as $key => $max) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                throw ValidationException::withMessages(['email' => __('auth.wait', ['minutes' => (int) ceil(RateLimiter::availableIn($key) / 60)])]);
            }
        }
        // Counted before the check, so that parallel requests do not get extra tries.
        foreach (array_keys($keys) as $key) {
            RateLimiter::hit($key, self::WAIT);
        }
        // Other letters could be folded by the database only, and give a second set of attempts.
        $user = Str::isAscii($data['email']) ? $this->accounts->provider()->retrieveByCredentials($data) : null;
        if ($user === null) {
            $this->accounts->provider()->pretend($data['password']);
        }
        $valid = $user !== null && $this->accounts->provider()->validateCredentials($user, $data);
        $enrolled = $user?->totp_confirmed_at !== null;
        if ($valid && $enrolled) {
            // Whoever gets this far knows the password: from anywhere, few codes may be tried.
            $codes = 'login-code:'.$user->id;
            $valid = ! RateLimiter::tooManyAttempts($codes, 5);
            RateLimiter::hit($codes, self::WAIT);
            $valid = $valid && $this->accounts->verifySecondFactor($user, (string) ($data['code'] ?? ''));
            $valid && RateLimiter::clear($codes);
        }
        if (! $valid) {
            if ($user !== null) {
                $this->accounts->record($user, 'account.sign_in_refused');
            }
            throw ValidationException::withMessages(['email' => __('auth.failed')]);
        }
        RateLimiter::clear(array_key_first($keys));
        $this->open($request, $user, $enrolled);

        return redirect($enrolled ? '/' : '/two-factor');
    }

    private function open(Request $request, User $user, bool $enrolled): void
    {
        $this->accounts->enter($request, $user);
        if ($enrolled) {
            $request->session()->put('two_factor', $user->id);
            $this->accounts->signedIn($user);
        }
    }

    public function signOut(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/login');
    }

    public function language(Request $request, string $language): RedirectResponse
    {
        abort_unless(array_key_exists($language, (array) config('mailportage.languages')), 404);
        $request->session()->put('language', $language);
        if ($request->isMethod('POST')) {
            $this->accounts->speak($request->user(), $language);

            return back();
        }

        return redirect(Auth::check() ? '/' : '/login');
    }
}
