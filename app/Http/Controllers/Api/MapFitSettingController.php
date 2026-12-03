<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\MapFitSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * How Fit to view frames a map (Settings > Engine > Maps): the Map page, Wallboards and
 * Geographic mode sets, the last two null while "Same as Map page". `show` is readable by any
 * operator and carries `defaults` for the card's Reset to defaults; `update` is admin-only via
 * RestrictWritesToAdmins. Maps get their resolved set through /api/map-config, wallboards through
 * their share.
 */
class MapFitSettingController extends Controller
{
    public function show(MapFitSettings $settings): JsonResponse
    {
        return response()->json(['data' => $settings->get(), 'defaults' => $settings->defaultSets()]);
    }

    public function update(Request $request, MapFitSettings $settings): JsonResponse
    {
        $request->validate([
            'map' => ['required', 'array'],
            'wall' => ['present', 'nullable', 'array'],
            'geo' => ['present', 'nullable', 'array'],
        ]);

        $rules = [];
        foreach (MapFitSettings::SETS as $set) {
            if ($set !== 'map' && $request->input($set) === null) {
                continue;
            }
            $rules += self::rules($set, $set !== 'geo');
        }
        $data = $request->validate($rules);

        // Each gap's range depends on its unit; "padding" ignores the number.
        $errors = [];
        foreach (MapFitSettings::SETS as $set) {
            foreach (['vertical', 'horizontal'] as $dir) {
                $unit = $data[$set]["{$dir}_gap_unit"] ?? 'padding';
                if ($unit === 'padding') {
                    continue;
                }
                [$min, $max] = MapFitSettings::LIMITS[$unit];
                $gap = $data[$set]["{$dir}_gap"];
                if ($gap < $min || $gap > $max) {
                    $errors["{$set}.{$dir}_gap"] = "Use {$min} to {$max}".($unit === 'pct' ? '%.' : 'px.');
                }
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return response()->json([
            'data' => $settings->set(['map' => $data['map'], 'wall' => $data['wall'] ?? null, 'geo' => $data['geo'] ?? null]),
            'defaults' => $settings->defaultSets(),
        ]);
    }

    /** @return array<string, list<mixed>> */
    private static function rules(string $set, bool $withMaxZoom): array
    {
        $l = MapFitSettings::LIMITS;
        $rules = [
            "$set.padding" => ['required', 'integer', "between:{$l['padding'][0]},{$l['padding'][1]}"],
            "$set.padding_high_contrast" => ['required', 'integer', "between:{$l['padding_high_contrast'][0]},{$l['padding_high_contrast'][1]}"],
            "$set.vertical_align" => ['required', Rule::in(MapFitSettings::VERTICAL)],
            "$set.vertical_gap_unit" => ['required', Rule::in(MapFitSettings::GAP_UNITS)],
            "$set.vertical_gap" => ['required', 'integer', 'min:0'],
            "$set.horizontal_align" => ['required', Rule::in(MapFitSettings::HORIZONTAL)],
            "$set.horizontal_gap_unit" => ['required', Rule::in(MapFitSettings::GAP_UNITS)],
            "$set.horizontal_gap" => ['required', 'integer', 'min:0'],
        ];
        if ($withMaxZoom) {
            $rules["$set.max_zoom"] = ['required', 'integer', "between:{$l['max_zoom'][0]},{$l['max_zoom'][1]}"];
        }

        return $rules;
    }
}
