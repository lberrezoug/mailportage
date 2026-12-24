<?php

namespace App\Console\Commands;

use App\Admin\Customers;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('mailportage:customer {organisation} {name} {email} {--locale=en}')]
#[Description('Create a customer and invite its first manager')]
class CreateTenant extends Command
{
    public function handle(Customers $customers): int
    {
        app()->setLocale((string) $this->option('locale'));
        if ($customers->create((string) $this->argument('organisation'), (string) $this->argument('name'), (string) $this->argument('email')) === null) {
            $this->error('This address already has an account.');

            return self::FAILURE;
        }
        $this->info('Customer created, invitation sent.');

        return self::SUCCESS;
    }
}
