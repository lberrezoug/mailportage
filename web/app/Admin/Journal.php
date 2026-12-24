<?php

namespace App\Admin;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use stdClass;

/** Reads the audit log, newest first. */
final class Journal
{
    public const PAGE = 50;

    private static function detail(string $key, mixed $value): string
    {
        $word = fn (string $name): ?string => Lang::has($name) ? (string) __($name) : null;
        $value = is_bool($value) ? __($value ? 'audit.yes' : 'audit.no') : ($word("audit.value_$value") ?? $value);

        return ($word("audit.detail_$key") ?? $key).(app()->getLocale() === 'fr' ? ' : ' : ': ').$value;
    }

    /** @return list<stdClass> one more than asked when there is a next page */
    public function entries(?string $tenant = null, string $search = '', ?int $before = null, int $limit = self::PAGE): array
    {
        $rows = DB::connection('admin')->select("select a.id, a.at, a.actor, a.action, a.details, host(a.ip) ip, a.tenant_id, c.name customer,
              (select t.name from transfers t where t.id::text = a.target) migration
            from audit_log a left join tenants c on c.id = a.tenant_id
            where (?::uuid is null or a.tenant_id = ?::uuid) and (?::bigint is null or a.id < ?::bigint)
              and (? = '' or strpos(lower(concat_ws(' ', a.actor, a.action, c.name, a.details::text, host(a.ip))), lower(?)) > 0)
            order by a.id desc limit ?", [$tenant, $tenant, $before, $before, $search, $search, $limit + 1]);

        return array_map(function (stdClass $r): stdClass {
            $r->at = Carbon::parse($r->at);
            $key = 'audit.'.str_replace('.', '_', $r->action);
            $r->label = Lang::has($key) ? __($key) : $r->action;
            $details = array_filter((array) json_decode($r->details, true), fn (mixed $v): bool => is_scalar($v) && $v !== '');
            $r->more = implode(', ', array_map(self::detail(...), array_keys($details), $details));
            $r->actor = match ($r->actor) {
                'system' => __('audit.by_command'), 'service' => __('audit.by_service'), default => $r->actor
            };

            return $r;
        }, $rows);
    }
}
