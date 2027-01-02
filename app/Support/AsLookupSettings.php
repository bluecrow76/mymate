<?php

namespace App\Support;

use App\Models\Setting;
use Carbon\CarbonImmutable;

/**
 * AS lookups (Settings > Engine): whether My Mate works out who announces a public address, and
 * how. Off by default, and off means nothing is downloaded, looked up or sent.
 *
 *  - local: a list kept in this database, downloaded weekly or monthly, or uploaded. No address
 *    leaves the server, and a miss never falls back to the remote service.
 *  - remote: asks bgp.tools, which sends it the addresses.
 *
 * The manual bgp.tools lookup on the Tools page isn't covered by any of this.
 *
 * What last happened (list dates, errors) is kept apart from the choices, under its own key, so
 * an update finishing in a worker can't undo a save made meanwhile.
 */
class AsLookupSettings
{
    private const KEY = 'as_lookup';

    private const STATE_KEY = 'as_lookup.state';

    public const LOCAL = 'local';

    public const REMOTE = 'remote';

    public const INTERVALS = ['week', 'month'];

    /** Months after which the list counts as old; 0 = never. */
    public const WARN_MONTHS = [1, 3, 6, 9, 12, 0];

    /** @return array{enabled: bool, type: string, auto_update: bool, interval: string, warn_months: int, source_url: string} */
    public function all(): array
    {
        $c = (array) (Setting::where('key', self::KEY)->first()?->value ?? []);

        return [
            'enabled' => (bool) ($c['enabled'] ?? false),
            'type' => ($c['type'] ?? null) === self::REMOTE ? self::REMOTE : self::LOCAL,
            'auto_update' => (bool) ($c['auto_update'] ?? true),
            'interval' => in_array($c['interval'] ?? null, self::INTERVALS, true) ? $c['interval'] : 'month',
            'warn_months' => in_array($c['warn_months'] ?? null, self::WARN_MONTHS, true) ? $c['warn_months'] : 3,
            'source_url' => (string) ($c['source_url'] ?? config('mymate.as_lookup.source_url')),
        ];
    }

    /** @param array<string, mixed> $input */
    public function save(array $input): void
    {
        $value = array_intersect_key($input, $this->all()) + $this->all();
        $value['warn_months'] = (int) $value['warn_months'];
        Setting::updateOrCreate(['key' => self::KEY], ['type' => 'as_lookup', 'value' => $value]);
    }

    public function localOn(): bool
    {
        $c = $this->all();

        return $c['enabled'] && $c['type'] === self::LOCAL;
    }

    public function remoteOn(): bool
    {
        $c = $this->all();

        return $c['enabled'] && $c['type'] === self::REMOTE;
    }

    /** @return array<string, mixed> */
    public function state(): array
    {
        return (array) (Setting::where('key', self::STATE_KEY)->first()?->value ?? []);
    }

    /** @param array<string, mixed> $changes a null value removes the key */
    public function putState(array $changes): void
    {
        $state = array_filter($changes + $this->state(), static fn (mixed $v): bool => $v !== null);
        Setting::updateOrCreate(['key' => self::STATE_KEY], ['type' => 'as_lookup', 'value' => $state]);
    }

    public function date(string $key): ?CarbonImmutable
    {
        $v = $this->state()[$key] ?? null;

        return is_string($v) ? CarbonImmutable::parse($v) : null;
    }

    public function hasList(): bool
    {
        return isset($this->state()['loaded_at']);
    }

    /** When the next automatic download is due; null when there won't be one. */
    public function nextUpdate(): ?CarbonImmutable
    {
        if (! $this->localOn() || ! $this->all()['auto_update']) {
            return null;
        }
        if (($retry = $this->date('retry_at')) !== null) {
            return $retry;
        }
        $checked = $this->hasList() ? $this->date('checked_at') : null;
        if ($checked === null) {
            return CarbonImmutable::now();
        }

        return $this->all()['interval'] === 'week' ? $checked->addWeek() : $checked->addMonthNoOverflow();
    }

    public function updateDue(): bool
    {
        $next = $this->nextUpdate();

        return $next !== null && ! $next->isFuture();
    }

    /** The list was published longer ago than the admin's limit. */
    public function isOld(): bool
    {
        $months = $this->all()['warn_months'];
        $published = $this->date('published_at');

        return $months > 0 && $published !== null && $published->addMonthsNoOverflow($months)->isPast();
    }

    /** An update is queued or under way. One that was killed stops counting after a while. */
    public function updating(): bool
    {
        $since = $this->date('updating_since');

        return $since !== null && $since->addSeconds((int) config('mymate.as_lookup.job_timeout', 900) * 2)->isFuture();
    }
}
