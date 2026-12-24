<?php

namespace App\Auth;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\UserProvider;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Finds a person before the tenant is known, through two narrow database
 * functions. Every other access to the users table is filtered by tenant.
 */
final class TenantUserProvider implements UserProvider
{
    public function __construct(private readonly Hasher $hasher) {}

    private function first(string $sql, string $value): ?User
    {
        $row = DB::connection('app')->selectOne($sql, [$value]);

        return $row === null ? null : (new User)->newFromBuilder((array) $row);
    }

    public function retrieveById($identifier): ?User
    {
        return preg_match('/^[0-9a-f-]{36}$/', (string) $identifier) === 1
            ? $this->first('select * from auth_user_by_id(?)', $identifier) : null;
    }

    public function retrieveByLink(string $token): ?User
    {
        return $this->first('select * from auth_user_by_link(?)', hash('sha256', $token));
    }

    public function retrieveByToken($identifier, $token): ?User
    {
        return null; // "Remember me" is not offered: these accounts protect mailboxes.
    }

    public function updateRememberToken(Authenticatable $user, $token): void {}

    public function retrieveByCredentials(array $credentials): ?User
    {
        return isset($credentials['email']) ? $this->first('select * from auth_user_by_email(?)', (string) $credentials['email']) : null;
    }

    public function validateCredentials(Authenticatable $user, array $credentials): bool
    {
        $hash = $user->getAuthPassword();
        if (! is_string($hash) || $hash === '') {
            return $this->pretend((string) ($credentials['password'] ?? ''));
        }

        return $this->hasher->check((string) ($credentials['password'] ?? ''), $hash);
    }

    /** Same work as for a real account: the duration must not tell whether it exists. */
    public function pretend(#[\SensitiveParameter] string $password): false
    {
        static $hash = null;
        $hash ??= Cache::rememberForever('nobody', fn (): string => $this->hasher->make(bin2hex(random_bytes(16))));
        $this->hasher->check($password, $hash);

        return false;
    }

    public function rehashPasswordIfRequired(Authenticatable $user, array $credentials, bool $force = false): void {}
}
