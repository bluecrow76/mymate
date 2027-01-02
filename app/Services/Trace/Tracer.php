<?php

namespace App\Services\Trace;

interface Tracer
{
    /**
     * Trace several addresses at the same time and wait for them all.
     *
     * @param  array<int|string, array{address: string, source: ?string}>  $targets  `source` is the
     *                                                                               local address to trace from
     * @return array<int|string, ?list<TraceHop>> by the same keys; null when the trace couldn't run
     */
    public function trace(array $targets): array;
}
