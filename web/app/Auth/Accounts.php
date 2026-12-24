<?php

namespace App\Auth;

use App\Mail\AccountLink;
use App\Models\User;
use App\Security\Audit;
use App\Tenancy\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

/** People who sign in: invitations, passwords and second factor. */
final class Accounts
{
    public function __construct(private readonly Tenancy $tenancy, private readonly Audit $audit, private readonly Google2FA $totp) {}

    public function provider(): TenantUserProvider
    {
        $provider = Auth::getProvider();
        assert($provider instanceof TenantUserProvider);

        return $provider;
    }

    /** @param array<string, mixed> $values */
    private function update(User $user, array $values): int
    {
        $values['updated_at'] = now();

        return $user->isOperator()
            ? DB::connection('admin')->table('users')->where('id', $user->id)->update($values)
            : $this->tenancy->run((string) $user->tenant_id, fn () => DB::connection('app')->table('users')->where('id', $user->id)->update($values));
    }

    /** Opens the session of this person. Nothing is kept from another one but the language just chosen. */
    public function enter(Request $request, User $user): void
    {
        $chosen = $request->session()->get('language');
        $request->session()->invalidate();
        Auth::login($user);
        $request->session()->put('language', $chosen ?? $user->language);
        $chosen === null ?: $this->speak($user, $chosen);
    }

    /** Language of the emails, and of the next visits. */
    public function speak(User $user, string $language): void
    {
        $this->update($user, ['language' => $language]);
    }

    public function wantAlerts(User $user, bool $wanted): void
    {
        $this->update($user, ['alerts' => $wanted]);
    }

    public function record(User $user, string $action): void
    {
        $write = fn () => $this->audit->record($action, $user->id, actor: $user);
        $user->isOperator() ? $write() : $this->tenancy->run((string) $user->tenant_id, $write);
    }

    /** Addresses sent by email never depend on the request: a visitor chooses its Host header. */
    public static function address(string $path): string
    {
        return rtrim((string) config('app.url'), '/').$path;
    }

    /** Sends a one-time link. Only its hash is stored. */
    public function sendLink(User $user, string $kind): void
    {
        $token = Str::random(64);
        $expires = $kind === 'invitation' ? now()->addDays(3) : now()->addHour();
        $this->update($user, ['link_kind' => $kind, 'link_hash' => hash('sha256', $token), 'link_expires_at' => $expires]);
        Mail::to($user->email)->send(new AccountLink($kind, self::address("/access/$token")));
    }

    public function setPassword(User $user, #[\SensitiveParameter] string $password): void
    {
        $this->update($user, ['password' => Hash::make($password), 'link_kind' => null, 'link_hash' => null, 'link_expires_at' => null]);
        $this->closeSessions($user);
        $this->record($user, 'account.password_set');
    }

    /** @return list<string> recovery codes, shown once */
    public function enableTwoFactor(User $user, #[\SensitiveParameter] string $secret, string $code): ?array
    {
        $step = $this->totp->verifyKeyNewer($secret, $code, 0);
        if ($step === false) {
            return null;
        }
        $codes = array_map(fn (): string => strtolower(Str::password(5, symbols: false).'-'.Str::password(5, symbols: false)), range(1, 8));
        $this->update($user, ['totp_secret' => Crypt::encryptString($secret), 'totp_confirmed_at' => now(), 'totp_last_step' => (int) $step,
            'recovery_codes' => json_encode(array_map(fn (string $c): string => hash('sha256', $c), $codes), JSON_THROW_ON_ERROR)]);
        $this->record($user, 'account.two_factor_enabled');

        return $codes;
    }

    /** Accepts a current code never used before, or one recovery code. */
    public function verifySecondFactor(User $user, string $code): bool
    {
        $code = strtolower((string) preg_replace('/\s+/', '', $code));
        if (preg_match('/^\d{6}$/D', $code) === 1) {
            $step = $this->totp->verifyKeyNewer(Crypt::decryptString((string) $user->totp_secret), $code, (int) $user->totp_last_step);
            if ($step === false) {
                return false;
            }

            // The condition makes the use unique even with two requests at once.
            return $this->conditional($user, 'totp_last_step < ?', [(int) $step], ['totp_last_step' => (int) $step]);
        }
        /** @var list<string> $left */
        $left = json_decode((string) $user->recovery_codes, true) ?: [];
        $kept = array_values(array_diff($left, [hash('sha256', $code)]));
        if (count($kept) === count($left) || ! $this->conditional($user, 'recovery_codes = ?', [$user->recovery_codes], ['recovery_codes' => json_encode($kept)])) {
            return false;
        }
        $this->record($user, 'account.recovery_code_used');

        return true;
    }

    /**
     * @param  list<mixed>  $bindings
     * @param  array<string, mixed>  $values
     */
    private function conditional(User $user, string $where, array $bindings, array $values): bool
    {
        $run = fn (string $connection): bool => DB::connection($connection)->table('users')->where('id', $user->id)->whereRaw($where, $bindings)->update($values) === 1;

        return $user->isOperator() ? $run('admin') : $this->tenancy->run((string) $user->tenant_id, fn () => $run('app'));
    }

    public function signedIn(User $user): void
    {
        $this->update($user, ['last_login_at' => now()]);
        $this->record($user, 'account.signed_in');
    }

    public function resetTwoFactor(User $user): void
    {
        $this->update($user, ['totp_secret' => null, 'totp_confirmed_at' => null, 'totp_last_step' => 0, 'recovery_codes' => null]);
        $this->closeSessions($user);
        Mail::to($user->email)->send(new AccountLink('two_factor_reset', self::address('/login')));
    }

    public function closeSessions(User $user): void
    {
        DB::connection('app')->table('sessions')->where('user_id', $user->id)->delete();
    }
}
