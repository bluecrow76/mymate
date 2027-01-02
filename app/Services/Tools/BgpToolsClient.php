<?php

namespace App\Services\Tools;

use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * Looks up an IP or ASN against bgp.tools' whois interface (their documented port-43
 * service, https://bgp.tools/kb/api) and parses the pipe-delimited verbose row into
 * fields. Results are cached - bgp.tools explicitly ask that their data not be hammered,
 * and the origin AS of an address rarely changes within the hour.
 *
 * The verbose ("-v") reply looks like:
 *   AS    | IP      | BGP Prefix  | CC | Registry | Allocated  | AS Name
 *   13335 | 1.1.1.1 | 1.1.1.0/24  | US | ARIN     | 2010-07-14 | Cloudflare, Inc.
 */
class BgpToolsClient
{
    /**
     * @return array{query: string, asn: ?string, name: ?string, prefix: ?string, ip: ?string, country: ?string, registry: ?string, allocated: ?string, raw: string}|null
     */
    public function lookup(string $input): ?array
    {
        $query = self::normalise($input);
        if ($query === null) {
            return null;
        }

        $minutes = (int) config('mymate.tools.bgp.cache_minutes', 60);

        return Cache::remember("tools:bgp:{$query}", now()->addMinutes($minutes), function () use ($query) {
            $raw = $this->whois($query);

            return $raw === null ? null : $this->parse($query, $raw);
        });
    }

    /** @var (Closure(string): ?string)|null stands in for the connection in tests */
    private static ?Closure $transport = null;

    public static function fakeTransport(?Closure $transport): void
    {
        self::$transport = $transport;
    }

    /**
     * Look up many addresses over one connection (their bulk mode, for automatic lookups). Keyed by
     * the address as asked; a null `asn` means nobody announces it. An address they say nothing
     * about is left out. Null when there was no usable answer at all. Not cached here.
     *
     * @param  list<string>  $ips
     * @return array<string, array{asn: ?int, prefix: ?string, name: ?string, country: ?string}>|null
     */
    public function bulk(array $ips): ?array
    {
        $asked = [];
        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP) !== false) {
                $asked[inet_pton($ip)] = $ip;
            }
        }
        if ($asked === []) {
            return [];
        }

        $raw = $this->exchange("begin\r\n".implode("\r\n", $asked)."\r\nend\r\n");
        $out = [];
        foreach (preg_split('/\r?\n/', (string) $raw) as $line) {
            $f = array_map('trim', explode('|', $line));
            $key = count($f) >= 7 ? @inet_pton($f[1]) : false;
            if ($key === false || ! isset($asked[$key]) || ! ctype_digit($f[0])) {
                continue;
            }
            $found = (int) $f[0] > 0;
            $out[$asked[$key]] = [
                'asn' => $found ? (int) $f[0] : null,
                'prefix' => $found && self::covers($f[2], $key) ? $f[2] : null,
                'name' => $found && $f[6] !== '' ? mb_substr(mb_scrub($f[6], 'UTF-8'), 0, 255) : null,
                'country' => $found && preg_match('/^[A-Z]{2}$/', $f[3]) ? $f[3] : null,
            ];
        }

        return $out === [] ? null : $out;
    }

    /** Whether $prefix is a well-formed network that holds the (packed) address. */
    private static function covers(string $prefix, string $packed): bool
    {
        [$net, $len] = explode('/', $prefix, 2) + [1 => ''];
        $base = filter_var($net, FILTER_VALIDATE_IP) !== false ? inet_pton($net) : '';
        if (strlen($base) !== strlen($packed) || ! ctype_digit($len) || (int) $len > strlen($packed) * 8 || (int) $len === 0) {
            return false;
        }
        $len = (int) $len;
        $mask = str_repeat("\xff", intdiv($len, 8)).($len % 8 ? chr(0xFF << (8 - $len % 8) & 0xFF) : '');
        $mask = str_pad($mask, strlen($packed), "\0");

        return ($packed & $mask) === $base;
    }

    /** Normalise user input to what bgp.tools expects: a bare IP, or "as<number>" for an ASN. */
    private static function normalise(string $input): ?string
    {
        $input = trim($input);

        if (filter_var($input, FILTER_VALIDATE_IP) !== false) {
            return $input;
        }

        // "AS13335", "as13335" or a bare number all mean the same ASN.
        if (preg_match('/^(?:as)?(\d{1,10})$/i', $input, $m)) {
            return 'as'.$m[1];
        }

        return null;
    }

    private function whois(string $query): ?string
    {
        // A leading space + "-v" asks their server for the verbose, column-headed answer.
        return $this->exchange(" -v {$query}\r\n");
    }

    private function exchange(string $request): ?string
    {
        if (self::$transport !== null) {
            return (self::$transport)($request);
        }

        $host = (string) config('mymate.tools.bgp.host', 'bgp.tools');
        $port = (int) config('mymate.tools.bgp.port', 43);
        $timeout = (int) config('mymate.tools.bgp.timeout', 6);

        $sock = @fsockopen($host, $port, $errno, $errstr, $timeout);
        if ($sock === false) {
            return null;
        }

        stream_set_timeout($sock, $timeout);

        fwrite($sock, $request);

        $out = '';
        while (! feof($sock)) {
            $chunk = fread($sock, 4096);
            if ($chunk === false) {
                break;
            }
            $out .= $chunk;

            $meta = stream_get_meta_data($sock);
            if ($meta['timed_out']) {
                break;
            }
        }

        fclose($sock);

        return $out === '' ? null : $out;
    }

    /**
     * @return array{query: string, asn: ?string, name: ?string, prefix: ?string, ip: ?string, country: ?string, registry: ?string, allocated: ?string, raw: string}
     */
    private function parse(string $query, string $raw): array
    {
        $rows = [];
        foreach (preg_split('/\r?\n/', $raw) as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue; // skip banner / comment lines
            }
            if (! str_contains($line, '|')) {
                continue;
            }
            $rows[] = array_map('trim', explode('|', $line));
        }

        $base = [
            'query' => $query, 'asn' => null, 'name' => null, 'prefix' => null,
            'ip' => null, 'country' => null, 'registry' => null, 'allocated' => null, 'raw' => trim($raw),
        ];

        // First pipe row is the header; the next is the data. Fall back to a lone data row.
        $header = $rows[0] ?? null;
        $data = $rows[1] ?? ($header && ! self::looksLikeHeader($header) ? $header : null);
        if ($header === null || $data === null) {
            return $base;
        }

        $map = [
            'as' => 'asn', 'ip' => 'ip', 'bgp prefix' => 'prefix', 'cc' => 'country',
            'registry' => 'registry', 'allocated' => 'allocated', 'as name' => 'name',
        ];
        foreach ($header as $i => $col) {
            $key = $map[strtolower($col)] ?? null;
            if ($key !== null && isset($data[$i]) && $data[$i] !== '') {
                $base[$key] = $data[$i];
            }
        }

        return $base;
    }

    /** @param list<string> $row */
    private static function looksLikeHeader(array $row): bool
    {
        return strtolower($row[0] ?? '') === 'as';
    }
}
