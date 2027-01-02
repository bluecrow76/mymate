<?php

namespace App\Services\AsLookup;

use App\Services\Tools\BgpToolsClient;
use App\Support\AsLookupSettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Who announces these addresses, by the way the admin chose ({@see AsLookupSettings}). Returns only
 * the addresses it has an answer for. Private, shared (100.64.0.0/10) and reserved addresses are
 * never looked up, so they're never sent anywhere either.
 *
 * Local reads the list in this database and stops there: an address it doesn't have stays unknown.
 * Remote asks bgp.tools about addresses it hasn't an answer for from the last month, many per
 * connection as they ask, and leaves the service alone for a few minutes after it fails to answer.
 */
class AsLookup
{
    private const PAUSE = 'as_lookup.remote_pause';

    public function __construct(
        private readonly AsLookupSettings $settings,
        private readonly BgpToolsClient $bgpTools,
    ) {}

    /**
     * @param  iterable<string>  $ips
     * @return array<string, AsInfo>
     */
    public function find(iterable $ips): array
    {
        $public = [];
        foreach ($ips as $ip) {
            if (self::isPublic($ip)) {
                $public[$ip] = true;
            }
        }
        $public = array_map(strval(...), array_keys($public));

        return match (true) {
            $public === [] => [],
            $this->settings->localOn() => $this->local($public),
            $this->settings->remoteOn() => $this->remote($public),
            default => [],
        };
    }

    public static function isPublic(string $ip): bool
    {
        // FILTER_FLAG_GLOBAL_RANGE: not private, shared, documentation, loopback or otherwise reserved.
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false
            && ! str_starts_with(inet_pton($ip), str_repeat("\0", 10)."\xff\xff"); // IPv4-mapped IPv6
    }

    /** Ask the remote service about one well-known address, to see whether it answers. */
    public function checkRemote(): bool
    {
        Cache::forget(self::PAUSE);

        return $this->ask(['1.1.1.1']) !== null;
    }

    /**
     * @param  list<string>  $ips
     * @return array<string, AsInfo>
     */
    private function local(array $ips): array
    {
        $out = [];
        foreach (array_chunk($ips, 1000) as $chunk) {
            $rows = DB::select(<<<'SQL'
                SELECT q.ip AS asked, r.asn, n.name, n.country
                FROM unnest(?::text[]) AS q(ip)
                CROSS JOIN LATERAL (
                    SELECT last_ip, asn FROM as_ranges WHERE first_ip <= q.ip::inet ORDER BY first_ip DESC LIMIT 1
                ) r
                LEFT JOIN as_names n ON n.asn = r.asn
                WHERE r.last_ip >= q.ip::inet
            SQL, ['{'.implode(',', $chunk).'}']);
            $out += $this->infos($rows);
        }

        return $out;
    }

    /**
     * @param  list<string>  $ips
     * @return array<string, AsInfo>
     */
    private function remote(array $ips): array
    {
        $out = [];
        foreach (array_chunk($ips, 500) as $chunk) {
            $known = $this->answered($chunk);
            $missing = array_values(array_diff($chunk, array_column($known, 'asked')));
            if ($missing !== [] && ! Cache::has(self::PAUSE) && $this->ask($missing) !== null) {
                $known = $this->answered($chunk);
            }
            $out += $this->infos(array_filter($known, static fn (object $r): bool => $r->asn !== null));
        }

        return $out;
    }

    /**
     * @param  list<string>  $ips
     * @return list<object>
     */
    private function answered(array $ips): array
    {
        return DB::select(<<<'SQL'
            SELECT q.ip AS asked, a.asn, a.name, a.country
            FROM unnest(?::text[]) AS q(ip)
            CROSS JOIN LATERAL (
                SELECT asn, name, country FROM as_answers
                WHERE prefix >>= q.ip::inet AND checked_at > ?
                ORDER BY masklen(prefix) DESC LIMIT 1
            ) a
        SQL, ['{'.implode(',', $ips).'}', self::oldest()]);
    }

    /**
     * Ask bgp.tools and keep the answers. Null when it didn't answer.
     *
     * @param  list<string>  $ips
     */
    private function ask(array $ips): ?int
    {
        $answers = $this->bgpTools->bulk($ips);
        if ($answers === null) {
            Cache::put(self::PAUSE, true, now()->addMinutes(5));
            $this->settings->putState(['remote_failed_at' => $this->settings->state()['remote_failed_at'] ?? now()->toIso8601String()]);

            return null;
        }

        $rows = [];
        foreach ($answers as $ip => $a) {
            $prefix = $a['prefix'] ?? $ip.(str_contains($ip, ':') ? '/128' : '/32');
            $rows[$prefix] = ['prefix' => $prefix, 'asn' => $a['asn'], 'name' => $a['name'], 'country' => $a['country'], 'checked_at' => now()];
        }
        DB::table('as_answers')->upsert(array_values($rows), ['prefix'], ['asn', 'name', 'country', 'checked_at']);
        DB::table('as_answers')->where('checked_at', '<=', self::oldest())->delete();
        $this->settings->putState(['remote_answered_at' => now()->toIso8601String(), 'remote_failed_at' => null]);

        return count($rows);
    }

    private static function oldest(): string
    {
        return now()->subDays((int) config('mymate.as_lookup.answer_days', 30))->toDateTimeString();
    }

    /**
     * @param  iterable<object>  $rows
     * @return array<string, AsInfo>
     */
    private function infos(iterable $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            $out[$r->asked] = new AsInfo((int) $r->asn, $r->name ?? "AS{$r->asn}", $r->country);
        }

        return $out;
    }
}
