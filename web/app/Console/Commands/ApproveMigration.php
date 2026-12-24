<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Console\Formatter\OutputFormatter;

#[Signature('mailportage:approve {migration? : Identifier, or nothing to list what is waiting}')]
#[Description('Approve the first migration of a customer')]
class ApproveMigration extends Command
{
    /** Every source server is listed: an account may have its own. */
    private const WAITING = "select t.id, c.name customer, t.name, (select string_agg(h, ', ' order by h) from (select t.source_host h union
        select m.source_host from mailboxes m where m.transfer_id = t.id and m.source_host is not null) x) sources, t.dest_host,
        (select count(*) from mailboxes m where m.transfer_id = t.id) accounts, t.updated_at::text as version
        from transfers t join tenants c on c.id = t.tenant_id where t.state = 'awaiting_approval'";

    /** @param list<object> $rows chosen by customers: nothing in them may act on the terminal */
    private function show(array $rows): void
    {
        $clean = fn (mixed $v): string => OutputFormatter::escape((string) preg_replace('/\p{C}/u', '?', (string) $v));
        $this->table(['Migration', 'Customer', 'Name', 'From', 'To', 'Accounts'], array_map(fn (object $r): array => array_map($clean, array_values(array_diff_key((array) $r, ['version' => 1]))), $rows));
    }

    public function handle(): int
    {
        $db = DB::connection('admin');
        $id = $this->argument('migration');
        if ($id === null) {
            $this->show($db->select(self::WAITING.' order by t.updated_at'));

            return self::SUCCESS;
        }
        $seen = Str::isUuid($id) ? $db->select(self::WAITING.' and t.id = ?', [$id]) : [];
        if ($seen !== []) {
            $this->show($seen);
            // What is approved is exactly what was shown: see "version" below.
            if ($this->input->isInteractive() && ! $this->confirm('Approve these servers, and trust this customer from now on?')) {
                return self::FAILURE;
            }
        }
        $tenant = $seen === [] ? null : $db->transaction(function () use ($db, $id, $seen): ?string {
            $tenant = $db->selectOne("update transfers set state = 'approved', updated_at = now() where id = ? and state = 'awaiting_approval' and updated_at::text = ? returning tenant_id", [$id, $seen[0]->version])?->tenant_id;
            if ($tenant !== null) {
                $db->update('update tenants set trusted = true where id = ?', [$tenant]);
                $db->insert("insert into audit_log (tenant_id, actor, action, target) values (?, 'operator (command line)', 'transfer.approved', ?)", [$tenant, $id]);
            }

            return $tenant;
        });
        $tenant === null ? $this->error('Nothing to approve with this identifier, or it changed meanwhile.') : $this->info('Approved: the copy starts in a few seconds.');

        return $tenant === null ? self::FAILURE : self::SUCCESS;
    }
}
