<?php

namespace App\Services\AsLookup;

/** Who announces an address. */
final class AsInfo
{
    public function __construct(
        public readonly int $asn,
        public readonly string $name,
        public readonly ?string $country = null,
    ) {}
}
