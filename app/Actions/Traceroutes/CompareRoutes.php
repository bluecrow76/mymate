<?php

namespace App\Actions\Traceroutes;

/**
 * Line up two traces of the same device, hop by hop. Hops that kept their address are matched
 * first (longest common run), so an extra hop in the middle doesn't make everything after it look
 * changed. What's left between two matches pairs up in order. A hop that didn't answer on one side
 * isn't a change: routers often don't.
 */
class CompareRoutes
{
    /**
     * @param  list<array{ip: ?string, avg_ms: ?float}>  $before
     * @param  list<array{ip: ?string, avg_ms: ?float}>  $after
     * @return list<array{before: ?int, after: ?int, state: 'same'|'changed'|'new'|'gone'}> indexes into both lists
     */
    public function __invoke(array $before, array $after): array
    {
        $n = count($before);
        $m = count($after);
        $len = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                $len[$i][$j] = self::match($before[$i], $after[$j]) ? $len[$i + 1][$j + 1] + 1 : max($len[$i + 1][$j], $len[$i][$j + 1]);
            }
        }

        $rows = [];
        $i = $j = 0;
        $gapI = $gapJ = [];
        $flush = function () use (&$rows, &$gapI, &$gapJ, $before, $after): void {
            for ($k = 0; $k < max(count($gapI), count($gapJ)); $k++) {
                $b = $gapI[$k] ?? null;
                $a = $gapJ[$k] ?? null;
                $rows[] = ['before' => $b, 'after' => $a, 'state' => match (true) {
                    $b === null => 'new',
                    $a === null => 'gone',
                    $before[$b]['ip'] === null || $after[$a]['ip'] === null => 'same',
                    default => 'changed',
                }];
            }
            $gapI = $gapJ = [];
        };
        while ($i < $n && $j < $m) {
            if (self::match($before[$i], $after[$j])) {
                $flush();
                $rows[] = ['before' => $i++, 'after' => $j++, 'state' => 'same'];
            } elseif ($len[$i + 1][$j] >= $len[$i][$j + 1]) {
                $gapI[] = $i++;
            } else {
                $gapJ[] = $j++;
            }
        }
        while ($i < $n) {
            $gapI[] = $i++;
        }
        while ($j < $m) {
            $gapJ[] = $j++;
        }
        $flush();

        return $rows;
    }

    /**
     * The row (index) where the slowdown starts: from there to the device, every hop that answered
     * is slower by at least half of what the device is. Null when the device isn't clearly slower.
     *
     * @param  list<array{before: ?int, after: ?int, state: string}>  $rows
     * @param  list<array{ip: ?string, avg_ms: ?float}>  $before
     * @param  list<array{ip: ?string, avg_ms: ?float}>  $after
     */
    public static function slowerFrom(array $rows, array $before, array $after): ?int
    {
        $delta = (end($after)['avg_ms'] ?? null) !== null && (end($before)['avg_ms'] ?? null) !== null
            ? end($after)['avg_ms'] - end($before)['avg_ms'] : 0;
        if ($delta < 2 || $delta < 0.1 * end($before)['avg_ms']) {
            return null;
        }
        $from = null;
        $reference = null; // the last hop's own time on the old route, for hops that have no counterpart
        foreach ($rows as $k => $r) {
            $b = $r['before'] !== null ? $before[$r['before']]['avg_ms'] : null;
            $a = $r['after'] !== null ? $after[$r['after']]['avg_ms'] : null;
            $reference = $b ?? $reference;
            if ($a === null || $reference === null) {
                continue;
            }
            if ($a - $reference >= $delta / 2) {
                $from ??= $k;
            } else {
                $from = null;
            }
        }

        return $from;
    }

    /** @param array{ip: ?string} $a @param array{ip: ?string} $b */
    private static function match(array $a, array $b): bool
    {
        return $a['ip'] !== null && $a['ip'] === $b['ip'];
    }
}
