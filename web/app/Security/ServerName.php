<?php

namespace App\Security;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Friendly first check of a server name typed by a customer. The real barrier
 * is the gateway of the copy service, which checks the address it connects to.
 */
final class ServerName implements ValidationRule
{
    public static function normalise(string $value): string
    {
        return rtrim(strtolower(trim($value)), '.');
    }

    public static function valid(string $host): bool
    {
        $label = '[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?';

        return strlen($host) <= 253 && preg_match("/^($label\\.)+(?=[a-z])$label\$/D", $host) === 1;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! self::valid(self::normalise($value))) {
            $fail('messages.invalid_server')->translate();
        }
    }
}
