<?php

namespace App\Enums;

/** Why a stored trace was taken, or kept in full. */
enum TraceReason: string
{
    case Scheduled = 'scheduled';
    case First = 'first';             // the device's first trace
    case NewRoute = 'new_route';      // a scheduled trace on a route not seen before
    case AlertStart = 'alert_start';
    case AlertOpen = 'alert_open';
    case Recovered = 'recovered';
    case Manual = 'manual';
}
