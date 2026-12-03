<?php

namespace App\Support;

use App\Models\Setting;

/**
 * How Fit to view frames a map: the padding around the contents (a normal and a high-contrast
 * value), whether the contents are centred or sit at the top under the toolbar, the gap above them
 * when at the top, and the closest it zooms in. App-wide - one `settings` row (key
 * {@see self::KEY}) that admins edit in Settings > Engine, falling back to `mymate.map.fit`.
 *
 * Everything is clamped here, so a hand-edited env value or row can never make the map unusable.
 */
class MapFitSettings
{
    private const KEY = 'map.fit';

    public const ALIGNS = ['centre', 'top'];

    /** sides: the same as the gap Fit to view leaves at the sides; pct: % of the canvas height; px: pixels. */
    public const GAP_UNITS = ['sides', 'pct', 'px'];

    public const LIMITS = [
        'padding' => [0, 100],
        'padding_high_contrast' => [0, 100],
        'max_zoom' => [50, 400],
        'pct' => [0, 50],
        'px' => [0, 400],
    ];

    /** @return array{padding:int,padding_high_contrast:int,align:string,top_gap_unit:string,top_gap:int,max_zoom:int} */
    public function get(): array
    {
        $saved = Setting::where('key', self::KEY)->first()?->value;

        return $this->normalise(is_array($saved) ? $saved + $this->defaults() : $this->defaults());
    }

    /**
     * @param  array<string,mixed>  $values
     * @return array{padding:int,padding_high_contrast:int,align:string,top_gap_unit:string,top_gap:int,max_zoom:int}
     */
    public function set(array $values): array
    {
        $value = $this->normalise($values + $this->get());
        Setting::updateOrCreate(['key' => self::KEY], ['value' => $value, 'type' => 'json']);

        return $value;
    }

    /** @return array<string,mixed> the config/env defaults, with MYMATE_MAP_FIT_TOP_GAP ("sides", "5%", "24px") split up */
    private function defaults(): array
    {
        $cfg = (array) config('mymate.map.fit', []);
        $gap = strtolower(trim((string) ($cfg['top_gap'] ?? 'sides')));
        [$unit, $amount] = match (true) {
            (bool) preg_match('/^(\d+)\s*%$/', $gap, $m) => ['pct', (int) $m[1]],
            (bool) preg_match('/^(\d+)\s*(px)?$/', $gap, $m) => ['px', (int) $m[1]],
            default => ['sides', 0],
        };

        return [
            'padding' => $cfg['padding'] ?? 30,
            'padding_high_contrast' => $cfg['padding_high_contrast'] ?? 8,
            'align' => $cfg['align'] ?? 'centre',
            'top_gap_unit' => $unit,
            'top_gap' => $amount,
            'max_zoom' => $cfg['max_zoom'] ?? 200,
        ];
    }

    /**
     * @param  array<string,mixed>  $v
     * @return array{padding:int,padding_high_contrast:int,align:string,top_gap_unit:string,top_gap:int,max_zoom:int}
     */
    private function normalise(array $v): array
    {
        $clamp = fn (mixed $n, string $limit) => max(self::LIMITS[$limit][0], min(self::LIMITS[$limit][1], (int) $n));
        $align = in_array($v['align'] ?? null, self::ALIGNS, true) ? $v['align'] : 'centre';
        $unit = in_array($v['top_gap_unit'] ?? null, self::GAP_UNITS, true) ? $v['top_gap_unit'] : 'sides';

        return [
            'padding' => $clamp($v['padding'] ?? 30, 'padding'),
            'padding_high_contrast' => $clamp($v['padding_high_contrast'] ?? 8, 'padding_high_contrast'),
            'align' => $align,
            'top_gap_unit' => $unit,
            'top_gap' => $unit === 'sides' ? 0 : $clamp($v['top_gap'] ?? 0, $unit),
            'max_zoom' => $clamp($v['max_zoom'] ?? 200, 'max_zoom'),
        ];
    }
}
