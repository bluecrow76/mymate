<?php

namespace App\Services\Trace;

/** One hop of a finished trace. */
final class TraceHop
{
    /**
     * @param  string|null  $address  null when nothing answered
     * @param  list<string>  $addresses  every address that answered here: with shared load it can be several
     */
    public function __construct(
        public readonly ?string $address,
        public readonly array $addresses = [],
        public readonly ?string $name = null,
        public readonly ?float $avgMs = null,
        public readonly float $lossPct = 100.0,
    ) {}
}
