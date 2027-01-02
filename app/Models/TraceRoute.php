<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A route: the addresses a trace passed, in order. Its hops are read with the query builder. */
class TraceRoute extends Model
{
    public $timestamps = false;

    protected $fillable = ['hash', 'hop_count', 'first_seen_at'];

    protected $casts = ['first_seen_at' => 'immutable_datetime'];
}
