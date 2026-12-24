<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

#[Signature('mailportage:approve {migration? : Identifier, or nothing to list what is waiting}')]
#[Description('Approve the first migration of a customer')]
class ApproveMigration extends Command
{
    public function handle(): int
    {
        $db = DB::connection('admin');
        $id = $this->argument('migration');
        if ($id === null) {
            $this->table(['Migration', 'Customer', 'Name', 'From', 'To', 'Accounts'], array_map(fn (object $r): array => (array) $r, $db->select(
                "select t.id, c.name customer, t.name, t.source_host, t.dest_host, (select count(*) from mailboxes m where m.transfer_id = t.id) accounts
                 from transfers t join tenants c on c.id = t.tenant_id where t.state = 'awaiting_approval' order by t.updated_at")));

            return self::SUCCESS;
        }
        $tenant = $db->transaction(function () use ($db, $id): ?string {
            $tenant = $db->selectOne("update transfers set state = 'approved', updated_at = now() where id = ? and state = 'awaiting_approval' returning tenant_id", [$id])?->tenant_id;
            if ($tenant !== null) {
                $db->update('update tenants set trusted = true where id = ?', [$tenant]);
                $db->insert("insert into audit_log (tenant_id, actor, action, target) values (?, 'operator (command line)', 'transfer.approved', ?)", [$tenant, $id]);
            }

            return $tenant;
        });
        $tenant === null ? $this->error('Nothing to approve with this identifier.') : $this->info('Approved: the copy starts in a few seconds.');

        return $tenant === null ? self::FAILURE : self::SUCCESS;
    }
}
