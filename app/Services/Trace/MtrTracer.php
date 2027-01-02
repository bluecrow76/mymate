<?php

namespace App\Services\Trace;

use App\Services\Tools\Binaries;
use App\Support\EngineLog;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/** Traces with mtr, one process per address, all at once. */
class MtrTracer implements Tracer
{
    public function __construct(
        private readonly int $rounds = 10,
        private readonly int $timeout = 90,
        private readonly ?string $defaultSource = null,
    ) {}

    public function trace(array $targets): array
    {
        $running = [];
        foreach ($targets as $key => $t) {
            $source = $t['source'] ?? $this->defaultSource;
            $p = new Process([
                Binaries::mtr(), '--raw', '-b', '-i', '1', '-c', (string) $this->rounds,
                ...($source !== null ? ['-a', $source] : []), '--', $t['address'],
            ]);
            $p->setTimeout($this->timeout);
            $p->start();
            $running[$key] = $p;
        }

        $out = [];
        foreach ($running as $key => $p) {
            try {
                $p->wait();
            } catch (ProcessTimedOutException) {
                // What it had found by then is still worth something.
            }
            $parser = new MtrRawParser($targets[$key]['address']);
            foreach (explode("\n", $p->getOutput()) as $line) {
                $parser->feed($line);
            }
            $hops = $parser->hops();
            if (array_filter($hops, static fn (TraceHop $h): bool => $h->address !== null) === []) {
                EngineLog::warning('traceroute: no hop answered', ['ip' => $targets[$key]['address'], 'error' => substr(trim($p->getErrorOutput()), 0, 300)]);
                $hops = null;
            }
            $out[$key] = $hops;
        }

        return $out;
    }
}
