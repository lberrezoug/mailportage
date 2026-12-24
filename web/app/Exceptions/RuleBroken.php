<?php

namespace App\Exceptions;

use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use RuntimeException;

/** A rule refused by the database, with a code the pages can translate. */
final class RuleBroken extends RuntimeException
{
    private const CODES = ['MP001' => 'destination_forbidden', 'MP002' => 'too_many_mailboxes', 'MP003' => 'unknown_mailbox',
        'MP004' => 'tenant_suspended', 'MP005' => 'not_attested', 'MP006' => 'not_approved', 'MP007' => 'passwords_missing',
        'MP008' => 'too_many_attempts', 'MP009' => 'microsoft_access_missing', 'MP010' => 'admin_access_missing',
        'MP011' => 'nothing_to_create', 'MP012' => 'task_running', 'MP013' => 'too_many_waiting', 'MP014' => 'copies_running',
        'MP015' => 'passwords_not_taken'];

    public static function from(QueryException $e): ?self
    {
        $code = self::CODES[(string) $e->getCode()] ?? null;

        // The original exception is not chained: it contains the query and its values.
        return $code === null ? null : new self($code);
    }

    public function render(Request $request): JsonResponse|RedirectResponse
    {
        if (! $request->expectsJson()) {
            return back()->withErrors(['rule' => __('messages.'.$this->getMessage())]);
        }

        return new JsonResponse(['error' => $this->getMessage(), 'message' => __('messages.'.$this->getMessage())], 422);
    }

    public function report(): bool
    {
        return true;
    }
}
