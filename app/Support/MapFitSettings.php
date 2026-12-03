<?php

namespace App\Support;

use App\Models\Setting;

/**
 * How Fit to view frames a map, in three sets (Settings > Engine > Maps):
 *
 * - `map`: the Map page (the button, a map's first open, Tidy). Defaults from `mymate.map.fit`.
 * - `wall`: logical wallboards.
 * - `geo`: geographic mode, on the Map page and on geographic wallboards.
 *
 * `wall` and `geo` are null while they're "Same as Map page". Each set has the padding around the
 * contents (normal and high contrast), a vertical and a horizontal alignment with the gap on the
 * aligned side, and the closest it zooms in (not for geo, whose 4x limit is fixed in the browser).
 *
 * One `settings` row (key {@see self::KEY}). Everything is clamped here, so a hand-edited env value
 * or row can never make a map unusable.
 */
class MapFitSettings
{
    private const KEY = 'map.fit';

    public const SETS = ['map', 'wall', 'geo'];

    public const VERTICAL = ['top', 'centre', 'bottom'];

    public const HORIZONTAL = ['left', 'centre', 'right'];

    /** padding: the gap Fit to view leaves on the tight side; pct: % of the canvas; px: pixels. */
    public const GAP_UNITS = ['padding', 'pct', 'px'];

    public const LIMITS = [
        'padding' => [0, 100],
        'padding_high_contrast' => [0, 100],
        'max_zoom' => [50, 400],
        'pct' => [0, 50],
        'px' => [0, 400],
    ];

    /**
     * The saved sets, `wall`/`geo` null when they follow the Map page.
     *
     * @return array{map: array<string,mixed>, wall: ?array<string,mixed>, geo: ?array<string,mixed>}
     */
    public function get(): array
    {
        $saved = Setting::where('key', self::KEY)->first()?->value;
        $saved = is_array($saved) ? $saved : [];
        // A row from before the three sets (one flat set with `align`/`top_gap`) is the Map page's.
        if (! array_key_exists('map', $saved) && array_key_exists('padding', $saved)) {
            $saved = ['map' => self::fromFlat($saved)];
        }

        return [
            'map' => $this->normalise(($saved['map'] ?? []) + $this->defaults()),
            'wall' => is_array($saved['wall'] ?? null) ? $this->normalise($saved['wall'] + $this->defaults()) : null,
            'geo' => is_array($saved['geo'] ?? null) ? $this->normalise($saved['geo'] + $this->defaults(), false) : null,
        ];
    }

    /** What Reset to defaults loads: the Map page defaults (config/env), the others following it. */
    public function defaultSets(): array
    {
        return ['map' => $this->normalise($this->defaults()), 'wall' => null, 'geo' => null];
    }

    /** The set a surface uses, with "Same as Map page" resolved. */
    public function resolved(string $set): array
    {
        $all = $this->get();
        $fit = $all[$set] ?? $all['map'];

        return $set === 'geo' ? array_diff_key($fit, ['max_zoom' => true]) : $fit;
    }

    /**
     * @param  array{map: array<string,mixed>, wall?: ?array<string,mixed>, geo?: ?array<string,mixed>}  $sets
     */
    public function set(array $sets): array
    {
        $value = [
            'map' => $this->normalise($sets['map'] + $this->defaults()),
            'wall' => isset($sets['wall']) ? $this->normalise($sets['wall'] + $this->defaults()) : null,
            'geo' => isset($sets['geo']) ? $this->normalise($sets['geo'] + $this->defaults(), false) : null,
        ];
        Setting::updateOrCreate(['key' => self::KEY], ['value' => $value, 'type' => 'json']);

        return $this->get();
    }

    /** @return array<string,mixed> the Map page defaults from config/env, gaps like "24px" split up */
    private function defaults(): array
    {
        $cfg = (array) config('mymate.map.fit', []);
        [$vUnit, $vGap] = self::parseGap($cfg['vertical_gap'] ?? 'padding');
        [$hUnit, $hGap] = self::parseGap($cfg['horizontal_gap'] ?? 'padding');

        return [
            'padding' => $cfg['padding'] ?? 30,
            'padding_high_contrast' => $cfg['padding_high_contrast'] ?? 8,
            'vertical_align' => $cfg['vertical_align'] ?? 'centre',
            'vertical_gap_unit' => $vUnit,
            'vertical_gap' => $vGap,
            'horizontal_align' => $cfg['horizontal_align'] ?? 'centre',
            'horizontal_gap_unit' => $hUnit,
            'horizontal_gap' => $hGap,
            'max_zoom' => $cfg['max_zoom'] ?? 200,
        ];
    }

    /** "padding" (or anything unreadable), "5%", "24px" or "24" -> [unit, amount]. */
    private static function parseGap(mixed $raw): array
    {
        $gap = strtolower(trim((string) $raw));

        return match (true) {
            (bool) preg_match('/^(\d+)\s*%$/', $gap, $m) => ['pct', (int) $m[1]],
            (bool) preg_match('/^(\d+)\s*(px)?$/', $gap, $m) => ['px', (int) $m[1]],
            default => ['padding', 0],
        };
    }

    /** The single flat set saved before there were three. */
    private static function fromFlat(array $v): array
    {
        $unit = $v['top_gap_unit'] ?? 'sides';

        return [
            'padding' => $v['padding'] ?? null,
            'padding_high_contrast' => $v['padding_high_contrast'] ?? null,
            'vertical_align' => $v['align'] ?? 'centre',
            'vertical_gap_unit' => $unit === 'sides' ? 'padding' : $unit,
            'vertical_gap' => $v['top_gap'] ?? 0,
            'max_zoom' => $v['max_zoom'] ?? null,
        ];
    }

    /** @param array<string,mixed> $v */
    private function normalise(array $v, bool $withMaxZoom = true): array
    {
        $clamp = fn (mixed $n, string $limit) => max(self::LIMITS[$limit][0], min(self::LIMITS[$limit][1], (int) $n));
        $pick = fn (mixed $x, array $allowed) => in_array($x, $allowed, true) ? $x : 'centre';
        $unit = fn (mixed $x) => in_array($x, self::GAP_UNITS, true) ? $x : 'padding';

        $out = [
            'padding' => $clamp($v['padding'] ?? 30, 'padding'),
            'padding_high_contrast' => $clamp($v['padding_high_contrast'] ?? 8, 'padding_high_contrast'),
            'vertical_align' => $pick($v['vertical_align'] ?? null, self::VERTICAL),
            'vertical_gap_unit' => $vu = $unit($v['vertical_gap_unit'] ?? null),
            'vertical_gap' => $vu === 'padding' ? 0 : $clamp($v['vertical_gap'] ?? 0, $vu),
            'horizontal_align' => $pick($v['horizontal_align'] ?? null, self::HORIZONTAL),
            'horizontal_gap_unit' => $hu = $unit($v['horizontal_gap_unit'] ?? null),
            'horizontal_gap' => $hu === 'padding' ? 0 : $clamp($v['horizontal_gap'] ?? 0, $hu),
        ];
        if ($withMaxZoom) {
            $out['max_zoom'] = $clamp($v['max_zoom'] ?? 200, 'max_zoom');
        }

        return $out;
    }
}
