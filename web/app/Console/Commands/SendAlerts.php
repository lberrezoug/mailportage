<?php

namespace App\Console\Commands;

use App\Alerts\Watch;
use App\Http\Middleware\Branding;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

#[Signature('mailportage:alerts {--once : Look once, then stop}')]
#[Description('Write to the people concerned when something needs them')]
class SendAlerts extends Command
{
    public function handle(Watch $watch): int
    {
        if ($this->option('once')) {
            Branding::apply();
            $this->info($watch->look().' email(s) sent.');

            return self::SUCCESS;
        }
        // Docker starts it again: a fresh process every hour keeps nothing old.
        for ($end = time() + 3600; time() < $end; sleep(30)) {
            try {
                Branding::apply();
                $watch->look();
            } catch (Throwable $e) {
                report($e);
                DB::purge('admin');
                DB::purge('app');
            }
        }

        return self::SUCCESS;
    }
}
