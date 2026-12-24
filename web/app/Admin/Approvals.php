<?php

namespace App\Admin;

use App\Models\Transfer;
use App\Security\Audit;
use App\Tenancy\Tenancy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

/** Migrations that wait for the service, from the pages or from the command line. */
final class Approvals
{
    /** Every source server is listed: an account may have its own. */
    private const WAITING = "select t.id, t.tenant_id, c.name customer, t.name, (select string_agg(h, ', ' order by h) from (select t.source_host h union
        select m.source_host from mailboxes m where m.transfer_id = t.id and m.source_host is not null) x) sources, t.dest_host,
        count(m.id) accounts, count(m.id) filter (where m.state = 'ready') ready, coalesce(sum(m.bytes), 0)::bigint bytes, coalesce(sum(m.messages), 0)::bigint messages,
        t.updated_at, t.updated_at::text version, t.review_note
        from transfers t join tenants c on c.id = t.tenant_id left join mailboxes m on m.transfer_id = t.id where t.state = 'awaiting_approval' and c.status = 'active'";

    public function __construct(private readonly Tenancy $tenancy, private readonly Audit $audit) {}

    /** @return list<stdClass> the oldest first */
    public function waiting(int $limit = 50): array
    {
        return DB::connection('admin')->select(self::WAITING.' group by t.id, c.id order by t.updated_at limit ?', [$limit]);
    }

    public function find(string $id): ?stdClass
    {
        return Str::isUuid($id) ? DB::connection('admin')->selectOne(self::WAITING.' and t.id = ? group by t.id, c.id', [$id]) : null;
    }

    /** @param string $version what the operator saw: anything changed since is not approved */
    public function approve(string $id, string $version): bool
    {
        $db = DB::connection('admin');
        $tenant = $db->transaction(function () use ($db, $id, $version): ?string {
            $tenant = $db->selectOne("update transfers set state = 'approved', review_note = null, updated_at = now()
                where id = ? and state = 'awaiting_approval' and updated_at::text = ? returning tenant_id", [$id, $version])?->tenant_id;
            $tenant === null ?: $db->update('update tenants set trusted = true where id = ?', [$tenant]);

            return $tenant;
        });
        $tenant === null ?: $this->tenancy->run($tenant, fn () => $this->audit->record('transfer.approved', $id));

        return $tenant !== null;
    }

    public function refuse(string $id, string $note): bool
    {
        $tenant = DB::connection('admin')->selectOne("update transfers set state = 'draft', review_note = ?, updated_at = now()
            where id = ? and state = 'awaiting_approval' returning tenant_id", [$note, $id])?->tenant_id;
        $tenant === null ?: $this->tenancy->run($tenant, function () use ($id): void {
            Transfer::query()->findOrFail($id)->mailboxes()->where('wanted', true)->update(['wanted' => false]);
            $this->audit->record('transfer.refused', $id);
        });

        return $tenant !== null;
    }
}
