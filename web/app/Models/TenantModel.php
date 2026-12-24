<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

abstract class TenantModel extends Model
{
    use BelongsToTenant, HasUuids;

    protected $connection = 'app';

    /** Random, so that an address never reveals an order or a count. */
    public function newUniqueId(): string
    {
        return (string) Str::uuid();
    }
}
