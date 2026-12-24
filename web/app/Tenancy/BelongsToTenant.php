<?php

namespace App\Tenancy;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** First of the two filters; the second one is in PostgreSQL. */
trait BelongsToTenant
{
    protected static function bootBelongsToTenant(): void
    {
        static::addGlobalScope('tenant', function (Builder $query): void {
            $query->where($query->getModel()->qualifyColumn('tenant_id'), app(Tenancy::class)->idOrFail());
        });
        static::creating(function (Model $model): void {
            $model->setAttribute('tenant_id', app(Tenancy::class)->idOrFail());
        });
    }
}
