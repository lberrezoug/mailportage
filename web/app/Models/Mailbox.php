<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Mailbox extends TenantModel
{
    protected $fillable = ['source_user', 'dest_user', 'source_host', 'priority', 'wanted'];

    protected $casts = ['last_success_at' => 'datetime', 'wanted' => 'boolean'];

    /** @return list<string> */
    public function warningCodes(): array
    {
        return array_values(array_filter(explode(',', trim((string) $this->warnings, '{}'))));
    }

    /** @return BelongsTo<Transfer, $this> */
    public function transfer(): BelongsTo
    {
        return $this->belongsTo(Transfer::class);
    }

    /** @return HasMany<Run, $this> */
    public function runs(): HasMany
    {
        return $this->hasMany(Run::class);
    }
}
