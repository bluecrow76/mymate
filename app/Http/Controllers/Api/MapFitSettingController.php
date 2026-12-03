<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\MapFitSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * How Fit to view frames a map (Settings > Engine > Maps). `show` is readable by any operator;
 * `update` is admin-only via RestrictWritesToAdmins. The map pages get the same values through
 * /api/map-config, and wallboards through their share.
 */
class MapFitSettingController extends Controller
{
    public function show(MapFitSettings $settings): JsonResponse
    {
        return response()->json(['data' => $settings->get()]);
    }

    public function update(Request $request, MapFitSettings $settings): JsonResponse
    {
        $l = MapFitSettings::LIMITS;
        $data = $request->validate([
            'padding' => ['required', 'integer', "between:{$l['padding'][0]},{$l['padding'][1]}"],
            'padding_high_contrast' => ['required', 'integer', "between:{$l['padding_high_contrast'][0]},{$l['padding_high_contrast'][1]}"],
            'align' => ['required', Rule::in(MapFitSettings::ALIGNS)],
            'top_gap_unit' => ['required', Rule::in(MapFitSettings::GAP_UNITS)],
            'top_gap' => ['required', 'integer', 'min:0'],
            'max_zoom' => ['required', 'integer', "between:{$l['max_zoom'][0]},{$l['max_zoom'][1]}"],
        ]);
        // The gap's range depends on its unit; "sides" ignores the number.
        if ($data['top_gap_unit'] !== 'sides') {
            [$min, $max] = $l[$data['top_gap_unit']];
            $request->validate(['top_gap' => ['integer', "between:{$min},{$max}"]]);
        }

        return response()->json(['data' => $settings->set($data)]);
    }
}
