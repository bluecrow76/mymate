<?php

namespace App\Models;

use App\Enums\TraceReason;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/** A trace kept in full: one around an alert, on a new route, started by hand, or that found a problem. */
class TraceRun extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'reason' => TraceReason::class,
        'started_at' => 'immutable_datetime',
        'healthy' => 'boolean',
        'reached' => 'boolean',
        'hops' => 'array',
        'baseline_at' => 'immutable_datetime',
        'baseline_hops' => 'array',
    ];

    public function target(): BelongsTo
    {
        return $this->belongsTo(TraceTarget::class);
    }

    /** Live alerts only: AlertEvent's own scope leaves out policies on trial. */
    public function alerts(): BelongsToMany
    {
        return $this->belongsToMany(AlertEvent::class, 'trace_run_alerts', 'run_id', 'alert_event_id');
    }
}
