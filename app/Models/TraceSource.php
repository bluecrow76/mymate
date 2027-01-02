<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Where traces start. Only the My Mate server for now; agents and routers can join later. */
class TraceSource extends Model
{
    public const SERVER = 'server';

    protected $fillable = ['kind', 'agent_id', 'device_id', 'name'];

    /** This server. Made when first needed, so a factory reset can take it. */
    public static function server(): self
    {
        return self::query()->where('kind', self::SERVER)->first()
            ?? self::query()->createOrFirst(['kind' => self::SERVER], ['name' => 'My Mate server']);
    }
}
