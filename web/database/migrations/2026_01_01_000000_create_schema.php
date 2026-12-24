<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Tables, rules and rights live in one SQL file: they only make sense together. */
    public function up(): void
    {
        DB::connection($this->getConnection())->unprepared(file_get_contents(config('mailportage.schema')));
    }
};
