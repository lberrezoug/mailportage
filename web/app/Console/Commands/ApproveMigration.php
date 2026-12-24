<?php

namespace App\Console\Commands;

use App\Admin\Approvals;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;

#[Signature('mailportage:approve {migration? : Identifier, or nothing to list what is waiting}')]
#[Description('Approve the first migration of a customer')]
class ApproveMigration extends Command
{
    /** @param list<object> $rows chosen by customers: nothing in them may act on the terminal */
    private function show(array $rows): void
    {
        $clean = fn (mixed $v): string => OutputFormatter::escape((string) preg_replace('/\p{C}/u', '?', (string) $v));
        $this->table(['Migration', 'Customer', 'Name', 'From', 'To', 'Accounts'], array_map(fn (object $r): array => array_map($clean, [$r->id, $r->customer, $r->name, $r->sources, $r->dest_host, $r->accounts]), $rows));
    }

    public function handle(Approvals $approvals): int
    {
        $id = $this->argument('migration');
        if ($id === null) {
            $this->show($approvals->waiting());

            return self::SUCCESS;
        }
        $seen = $approvals->find((string) $id);
        if ($seen !== null) {
            $this->show([$seen]);
            if ($this->input->isInteractive() && ! $this->confirm('Approve these servers, and trust this customer from now on?')) {
                return self::FAILURE;
            }
            // What is approved is exactly what was shown.
            if ($approvals->approve($seen->id, $seen->version)) {
                $this->info('Approved: the copy starts in a few seconds.');

                return self::SUCCESS;
            }
        }
        $this->error('Nothing to approve with this identifier, or it changed meanwhile.');

        return self::FAILURE;
    }
}
