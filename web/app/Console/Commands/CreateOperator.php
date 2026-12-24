<?php

namespace App\Console\Commands;

use App\Auth\Accounts;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

#[Signature('mailportage:operator {name} {email} {--locale=en}')]
#[Description('Invite an administrator of the service')]
class CreateOperator extends Command
{
    public function handle(Accounts $accounts): int
    {
        app()->setLocale((string) $this->option('locale'));
        $id = (string) Str::uuid();
        try {
            DB::connection('admin')->insert("insert into users (id, role, name, email, language) values (?, 'operator', ?, ?, ?)", [$id, $this->argument('name'), strtolower((string) $this->argument('email')), app()->getLocale()]);
        } catch (UniqueConstraintViolationException) {
            $this->error('This address already has an account.');

            return self::FAILURE;
        }
        $user = $accounts->provider()->retrieveById($id);
        assert($user instanceof User);
        $accounts->sendLink($user, 'invitation');
        $this->info('Administrator created, invitation sent.');

        return self::SUCCESS;
    }
}
