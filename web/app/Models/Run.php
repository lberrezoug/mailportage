<?php

namespace App\Models;

/** One execution. Everything but "stop_requested" is written by the copy service. */
class Run extends TenantModel
{
    public $timestamps = false;

    protected $fillable = ['kind'];

    protected $casts = ['progress' => 'array', 'report' => 'array', 'stop_requested' => 'boolean', 'queued_at' => 'datetime',
        'not_before' => 'datetime', 'started_at' => 'datetime', 'finished_at' => 'datetime'];
}
