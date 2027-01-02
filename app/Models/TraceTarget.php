<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One device address traced from one source, with its last healthy trace and last change of route. */
class TraceTarget extends Model
{
    protected $guarded = [];

    protected $casts = [
        'active' => 'boolean',
        'next_run_at' => 'immutable_datetime',
        'last_run_at' => 'immutable_datetime',
        'last_healthy_at' => 'immutable_datetime',
        'last_healthy_hops' => 'array',
        'changed_at' => 'immutable_datetime',
        'changed_from_at' => 'immutable_datetime',
        'changed_from_hops' => 'array',
    ];

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(TraceSource::class);
    }

    public function runs(): HasMany
    {
        return $this->hasMany(TraceRun::class, 'target_id');
    }
}
