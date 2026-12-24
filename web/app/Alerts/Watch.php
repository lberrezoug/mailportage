<?php

namespace App\Alerts;

use App\Admin\Supervision;
use App\Mail\Notice;
use App\Models\Mailbox;
use App\Services\Reasons;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use stdClass;
use Throwable;

/**
 * Looks at the service from time to time and writes to the people concerned.
 * A situation is announced once, and again only if it ended in the meantime.
 */
final class Watch
{
    /** Minutes a situation must last: a customer correcting ten accounts gets one email, not ten. */
    private const PATIENCE = ['attention' => 10];

    private const LINES = 20;

    /** Emails a day to the service because of one customer: it could otherwise bury the important ones. */
    private const PER_CUSTOMER = 10;

    public function __construct(private readonly Supervision $supervision) {}

    /** @return int number of emails sent */
    public function look(): int
    {
        $db = DB::connection('admin');
        $now = $this->situations();
        $known = [];
        foreach ($db->table('alerts')->where('kind', '<>', 'watch')->get() as $row) {
            $known["{$row->kind} {$row->subject}"] = $row;
        }
        $sent = 0;
        foreach ($known as $key => $row) {
            if (! isset($now[$key])) {
                $db->table('alerts')->where('kind', $row->kind)->where('subject', $row->subject)->delete();
                $sent += $row->sent_at === null ? 0 : $this->ended($row);
            }
        }
        foreach ($now as $key => $s) {
            $row = $known[$key] ?? null;
            if ($row === null) {
                $db->table('alerts')->insert(['kind' => $s->kind, 'subject' => $s->subject, 'tenant_id' => $s->tenant_id]);
            }
            $since = $row === null ? now() : Carbon::parse($row->first_at);
            $again = $row?->sent_at !== null && $s->size > $row->size && Carbon::parse($row->sent_at)->diffInHours(now()) >= 24;
            if (($row?->sent_at !== null && ! $again) || $since->diffInMinutes(now()) < (self::PATIENCE[$s->kind] ?? 0)) {
                continue;
            }
            $count = $this->write($s);
            if ($count !== null) {
                $sent += $count;
                $db->table('alerts')->where('kind', $s->kind)->where('subject', $s->subject)->update(['sent_at' => now(), 'size' => $s->size]);
            }
        }
        $db->statement("insert into alerts (kind, subject, sent_at) values ('watch', '', now()) on conflict (kind, subject) do update set sent_at = now()");

        return $sent;
    }

    /** @return array<string, stdClass> */
    private function situations(): array
    {
        $rows = DB::connection('admin')->select("
            select 'approval' kind, t.id::text subject, t.tenant_id, c.name customer, t.name, '' host, count(m.id)::int size
              from transfers t join tenants c on c.id = t.tenant_id left join mailboxes m on m.transfer_id = t.id
              where t.state = 'awaiting_approval' and c.status = 'active' group by t.id, c.id
            union all select 'silent', '', null, '', '', '', 0 from runner_status where heartbeat_at < now() - interval '3 minutes'
            union all select 'server', h.tenant_id || ' ' || h.host, h.tenant_id, c.name, '', h.host, 0
              from host_health h join tenants c on c.id = h.tenant_id cross join settings s where h.errors >= s.errors_before_hold and h.hold_until > now() - interval '1 hour' and c.status = 'active'
            union all select 'refused', t.id::text, t.tenant_id, c.name, t.name, '', 0
              from transfers t join tenants c on c.id = t.tenant_id where t.state = 'draft' and t.review_note is not null and c.status = 'active'
            union all select 'attention', t.id::text, t.tenant_id, c.name, t.name, '', count(m.id)::int
              from transfers t join tenants c on c.id = t.tenant_id join mailboxes m on m.transfer_id = t.id and m.state = 'failed'
              where t.state = 'approved' and c.status = 'active' group by t.id, c.id
            union all select 'finished', t.id::text, t.tenant_id, c.name, t.name, '', count(m.id)::int
              from transfers t join tenants c on c.id = t.tenant_id join mailboxes m on m.transfer_id = t.id
              where t.state = 'approved' and c.status = 'active' group by t.id, c.id
              having bool_and(exists (select 1 from runs r where r.mailbox_id = m.id and r.kind = 'sync' and r.status in ('success', 'warnings')))");
        $out = [];
        foreach ($rows as $r) {
            $out["{$r->kind} {$r->subject}"] = $r;
        }

        return $out;
    }

    /** An approval request that is over: the customer learns that the copy starts. */
    private function ended(stdClass $row): int
    {
        if ($row->kind !== 'approval') {
            return 0;
        }
        $t = DB::connection('admin')->selectOne("select t.id subject, t.tenant_id, t.name, c.name customer from transfers t join tenants c on c.id = t.tenant_id
            where t.id::text = ? and t.state = 'approved' and c.status = 'active'", [$row->subject]);

        return $t === null ? 0 : ($this->write((object) ((array) $t + ['kind' => 'approved', 'host' => '', 'size' => 0])) ?? 0);
    }

    /** @return int|null emails sent, null when none could leave and it must be tried again */
    private function write(stdClass $s): ?int
    {
        $service = in_array($s->kind, ['approval', 'silent', 'server'], true);
        $limited = $service && $s->tenant_id !== null ? "alerts:{$s->tenant_id}" : null;
        if ($limited !== null && RateLimiter::tooManyAttempts($limited, self::PER_CUSTOMER)) {
            return 0; // still shown on the page Supervision
        }
        $people = DB::connection('admin')->select('select email, language from users where alerts and disabled_at is null and password is not null and '
            .($service ? "role = 'operator'" : "role = 'manager' and tenant_id = ?"), $service ? [] : [$s->tenant_id]);
        $path = match ($s->kind) {
            'approval' => "/admin/migrations/{$s->subject}", 'silent', 'server' => '/admin',
            'refused' => "/migrations/{$s->subject}/results", 'finished' => "/migrations/{$s->subject}/report", default => "/migrations/{$s->subject}",
        };
        $sent = 0;
        $before = app()->getLocale();
        foreach ($people as $p) {
            app()->setLocale(array_key_exists($p->language, (array) config('mailportage.languages')) ? $p->language : 'en');
            $words = ['customer' => $s->customer, 'name' => $s->name, 'host' => $s->host] + (in_array($s->kind, ['approval', 'attention', 'finished'], true) ? ['count' => $s->size] : []);
            try {
                Mail::to($p->email)->send(new Notice($s->kind, $words, $path, $this->lines($s)));
                $sent++;
            } catch (Throwable $e) {
                report($e);
            }
        }
        app()->setLocale($before);
        if ($sent > 0 && $limited !== null) {
            RateLimiter::hit($limited, 86400); // a broken mail server uses up nothing
        }

        return $people !== [] && $sent === 0 ? null : $sent;
    }

    /** @return list<string> */
    private function lines(stdClass $s): array
    {
        if ($s->kind === 'refused') {
            return [(string) DB::connection('admin')->table('transfers')->where('id', $s->subject)->value('review_note')];
        }
        if ($s->kind !== 'attention') {
            return [];
        }
        $overview = $this->supervision->overview($s->tenant_id, $s->subject);
        $failed = $overview->in('failed');
        $lines = $failed->take(self::LINES)->map(fn (Mailbox $m): string => $m->dest_user.' : '.Reasons::explain($overview->transfer, $m->reason)['title'])->all();

        return $failed->count() > self::LINES ? [...$lines, '...'] : array_values($lines);
    }
}
