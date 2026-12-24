<?php

namespace App\Admin;

use App\Models\Transfer;
use App\Security\Audit;
use App\Services\Overview;
use App\Tenancy\Tenancy;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use stdClass;

/** What happens in the whole service. Figures of a migration are those its customer sees. */
final class Supervision
{
    private const SHOWN = 50;

    public function __construct(private readonly Tenancy $tenancy, private readonly Audit $audit) {}

    public function settings(): stdClass
    {
        return DB::connection('admin')->selectOne('select *, array_to_json(own_hosts) hosts from settings');
    }

    /** @return list<stdClass> running copies by customer */
    public function places(): array
    {
        return DB::connection('admin')->select("select c.id, c.name, count(*) running, sum(r.memory_mb) memory_mb from runs r join tenants c on c.id = r.tenant_id
            where r.state = 'running' group by c.id order by running desc, c.name");
    }

    public function figures(): stdClass
    {
        $row = DB::connection('admin')->selectOne("select (select count(*) from tenants where status = 'active') customers,
            (select count(*) from runs where state = 'queued' and not_before <= now()) queued,
            (select count(*) from runs where state = 'done' and status = 'failed' and finished_at > now() - interval '1 hour') failed,
            (select coalesce(sum((progress->>'copied_bytes')::bigint / greatest(1, extract(epoch from now() - started_at))), 0)
               from runs where state = 'running' and kind = 'sync') rate,
            pg_database_size(current_database()) size, (select heartbeat_at from runner_status) seen,
            (select sent_at < now() - interval '5 minutes' from alerts where kind = 'watch') deaf");
        $row->seen = $row->seen === null ? null : Carbon::parse($row->seen);
        $row->alive = $row->seen !== null && $row->seen->diffInSeconds(now()) < 60;

        return $row;
    }

    /** @return list<stdClass> servers that failed too often for a customer */
    public function holds(): array
    {
        return array_map(function (stdClass $h): stdClass {
            $h->hold_until = Carbon::parse($h->hold_until);

            return $h;
        }, DB::connection('admin')->select('select h.tenant_id, c.name customer, h.host, h.errors, h.hold_until from host_health h join tenants c on c.id = h.tenant_id
            where h.hold_until > now() order by h.hold_until'));
    }

    public function release(string $tenant, string $host): void
    {
        DB::connection('admin')->update('update host_health set errors = 0, hold_until = null where tenant_id = ? and host = ?', [$tenant, $host]);
        $this->tenancy->run($tenant, fn () => $this->audit->record('server.released', $host));
    }

    /** @return array{list: list<array{customer: stdClass, overview: Overview}>, more: int} */
    public function active(): array
    {
        $rows = DB::connection('admin')->select("select t.id, t.tenant_id, c.name from transfers t join tenants c on c.id = t.tenant_id
            where t.state = 'approved' and exists (select 1 from mailboxes m join runs r on r.mailbox_id = m.id and r.state <> 'done' where m.transfer_id = t.id)
            order by t.updated_at desc limit ?", [self::SHOWN + 1]);

        return ['list' => array_map(fn (stdClass $r): array => ['customer' => $r, 'overview' => $this->overview($r->tenant_id, $r->id)], array_slice($rows, 0, self::SHOWN)),
            'more' => max(0, count($rows) - self::SHOWN)];
    }

    public function overview(string $tenant, string $transfer): Overview
    {
        return $this->tenancy->run($tenant, fn (): Overview => new Overview(Transfer::query()->findOrFail($transfer)));
    }

    /** New copies wait; the ones in progress go on. */
    public function pause(bool $paused): void
    {
        DB::connection('admin')->update('update settings set paused = ?', [$paused ? 'true' : 'false']);
        $this->audit->record($paused ? 'service.paused' : 'service.resumed');
    }

    /** Everything stops, and nothing starts again before somebody says so. */
    public function emergency(): int
    {
        $this->pause(true);
        $count = DB::connection('admin')->update("update runs set stop_requested = true where state <> 'done'");
        $this->audit->record('service.emergency_stop', null, ['count' => $count]);

        return $count;
    }
}
