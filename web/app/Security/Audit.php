<?php

namespace App\Security;

use App\Models\User;
use App\Tenancy\Tenancy;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** Append-only trace. Callers pass identifiers and counts, never a password. */
final class Audit
{
    public function __construct(private readonly Tenancy $tenancy) {}

    /** @param array<string, scalar|null> $details */
    public function record(string $action, ?string $target = null, array $details = [], ?User $actor = null): void
    {
        $actor ??= Auth::user();
        $db = DB::connection($actor?->isOperator() ? 'admin' : 'app');
        $db->insert('insert into audit_log (tenant_id, actor_id, actor, action, target, details, ip) values (?, ?, ?, ?, ?, ?, ?)', [
            // An operator acts on a customer: the trace belongs to that customer.
            $actor->tenant_id ?? $this->tenancy->id(), $actor?->id, $actor?->email ?? 'system', $action, $target,
            json_encode((object) $details, JSON_THROW_ON_ERROR), request()->ip(),
        ]);
    }
}
