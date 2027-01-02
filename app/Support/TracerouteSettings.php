<?php

namespace App\Support;

use App\Models\Setting;

/** Stored traceroutes (Settings > Engine). Off by default. */
class TracerouteSettings
{
    private const KEY = 'traceroutes';

    /** Minutes between traces of a healthy device; 0 = only around alerts. */
    public const INTERVALS = [60, 180, 360, 720, 1440, 0];

    /** Days; 0 = forever. */
    public const HEALTHY_DAYS = [30, 90, 180, 365, 730, 0];

    public const ALERT_DAYS = [90, 180, 400, 730, 0];

    /** @return array{enabled: bool, interval_minutes: int, healthy_days: int, alert_days: int} */
    public function all(): array
    {
        $c = (array) (Setting::where('key', self::KEY)->first()?->value ?? []);
        $pick = static fn (string $key, array $allowed, int $default): int => in_array($c[$key] ?? null, $allowed, true) ? $c[$key] : $default;

        return [
            'enabled' => (bool) ($c['enabled'] ?? false),
            'interval_minutes' => $pick('interval_minutes', self::INTERVALS, 360),
            'healthy_days' => $pick('healthy_days', self::HEALTHY_DAYS, 90),
            'alert_days' => $pick('alert_days', self::ALERT_DAYS, 400),
        ];
    }

    public function enabled(): bool
    {
        return $this->all()['enabled'];
    }

    /** @param array<string, mixed> $input */
    public function save(array $input): void
    {
        $value = array_intersect_key($input, $this->all()) + $this->all();
        foreach (['interval_minutes', 'healthy_days', 'alert_days'] as $key) {
            $value[$key] = (int) $value[$key];
        }
        $value['enabled'] = (bool) $value['enabled'];
        Setting::updateOrCreate(['key' => self::KEY], ['type' => 'traceroutes', 'value' => $value]);
    }
}
