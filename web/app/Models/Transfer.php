<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

/** One migration project: a source, a destination and their mailboxes. */
class Transfer extends TenantModel
{
    protected $fillable = ['name', 'source_profile', 'source_host', 'source_port', 'dest_profile', 'dest_host', 'dest_port',
        'include_junk', 'include_bin', 'after_cutover', 'follow_days'];

    protected $casts = ['include_junk' => 'boolean', 'include_bin' => 'boolean', 'after_cutover' => 'boolean',
        'follow_until' => 'datetime', 'attested_at' => 'datetime'];

    /** @return HasMany<Mailbox, $this> */
    public function mailboxes(): HasMany
    {
        return $this->hasMany(Mailbox::class);
    }
}
