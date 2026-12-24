<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Str;

/**
 * @property string $id
 * @property ?string $tenant_id
 * @property string $role
 */
class User extends Authenticatable
{
    use HasUuids;

    protected $connection = 'app';

    protected $guarded = ['*'];

    protected $hidden = ['password', 'totp_secret', 'recovery_codes', 'remember_token', 'link_hash'];

    protected $casts = ['totp_confirmed_at' => 'datetime', 'last_login_at' => 'datetime', 'disabled_at' => 'datetime', 'alerts' => 'boolean'];

    public function newUniqueId(): string
    {
        return (string) Str::uuid();
    }

    public function isManager(): bool
    {
        return $this->role === 'manager';
    }

    public function isOperator(): bool
    {
        return $this->role === 'operator';
    }
}
