<?php

namespace App\Security;

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** Append-only trace. Callers pass identifiers and counts, never a password. */
final class Audit
{
    /** @param array<string, scalar|null> $details */
    public function record(string $action, ?string $target = null, array $details = [], ?User $actor = null): void
    {
        $actor ??= Auth::user();
        $db = DB::connection($actor?->isOperator() ? 'admin' : 'app');
        $db->insert('insert into audit_log (tenant_id, actor_id, actor, action, target, details, ip) values (?, ?, ?, ?, ?, ?, ?)', [
            $actor?->tenant_id, $actor?->id, $actor?->email ?? 'system', $action, $target,
            json_encode((object) $details, JSON_THROW_ON_ERROR), request()->ip(),
        ]);
    }
}
