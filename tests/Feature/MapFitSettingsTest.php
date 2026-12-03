<?php

namespace Tests\Feature;

use App\Models\Map;
use App\Models\MapShare;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * How Fit to view frames a map (Settings > Engine > Maps): defaults from config/env, admin edits,
 * validation, and delivery to the map pages (map-config) and wallboards (their share).
 */
class MapFitSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const DEFAULTS = [
        'padding' => 30, 'padding_high_contrast' => 8, 'align' => 'centre',
        'top_gap_unit' => 'sides', 'top_gap' => 0, 'max_zoom' => 200,
    ];

    private function valid(array $overrides = []): array
    {
        return array_merge(self::DEFAULTS, $overrides);
    }

    public function test_defaults_match_what_the_app_did_before(): void
    {
        $this->actingAsUser();

        $this->getJson('/api/settings/map-fit')->assertOk()->assertExactJson(['data' => self::DEFAULTS]);
        $this->getJson('/api/map-config')->assertOk()->assertJsonPath('data.fit', self::DEFAULTS);
    }

    public function test_env_defaults_are_read_and_the_top_gap_is_parsed(): void
    {
        $this->actingAsUser();
        $fit = fn () => $this->getJson('/api/settings/map-fit')->assertOk()->json('data');

        config(['mymate.map.fit.align' => 'top', 'mymate.map.fit.top_gap' => '5%', 'mymate.map.fit.padding' => '12']);
        $this->assertSame(['top', 'pct', 5, 12], [$fit()['align'], $fit()['top_gap_unit'], $fit()['top_gap'], $fit()['padding']]);

        config(['mymate.map.fit.top_gap' => '24px']);
        $this->assertSame(['px', 24], [$fit()['top_gap_unit'], $fit()['top_gap']]);

        config(['mymate.map.fit.top_gap' => '40']);
        $this->assertSame(['px', 40], [$fit()['top_gap_unit'], $fit()['top_gap']]);

        config(['mymate.map.fit.top_gap' => 'sides']);
        $this->assertSame(['sides', 0], [$fit()['top_gap_unit'], $fit()['top_gap']]);
    }

    public function test_bad_env_values_are_clamped_or_fall_back(): void
    {
        $this->actingAsUser();
        config([
            'mymate.map.fit.padding' => 500, 'mymate.map.fit.max_zoom' => 5,
            'mymate.map.fit.align' => 'left', 'mymate.map.fit.top_gap' => 'lots', 'mymate.map.fit.padding_high_contrast' => -3,
        ]);

        $this->getJson('/api/settings/map-fit')->assertOk()
            ->assertJsonPath('data.padding', 100)
            ->assertJsonPath('data.padding_high_contrast', 0)
            ->assertJsonPath('data.max_zoom', 50)
            ->assertJsonPath('data.align', 'centre')
            ->assertJsonPath('data.top_gap_unit', 'sides');
    }

    public function test_an_admin_saves_it_and_the_map_pages_get_it(): void
    {
        $this->actingAsUser();
        $saved = $this->valid(['padding' => 12, 'align' => 'top', 'top_gap_unit' => 'px', 'top_gap' => 300, 'max_zoom' => 150]);

        $this->putJson('/api/settings/map-fit', $saved)->assertOk()->assertExactJson(['data' => $saved]);

        $this->getJson('/api/settings/map-fit')->assertOk()->assertExactJson(['data' => $saved]);
        $this->getJson('/api/map-config')->assertOk()->assertJsonPath('data.fit', $saved);
    }

    public function test_the_same_as_sides_gap_ignores_any_number_sent(): void
    {
        $this->actingAsUser();

        $this->putJson('/api/settings/map-fit', $this->valid(['align' => 'top', 'top_gap_unit' => 'sides', 'top_gap' => 999]))
            ->assertOk()->assertJsonPath('data.top_gap', 0);
    }

    public function test_out_of_range_and_unknown_values_are_refused(): void
    {
        $this->actingAsUser();
        $put = fn (array $o) => $this->putJson('/api/settings/map-fit', $this->valid($o));

        $put(['padding' => 101])->assertStatus(422)->assertJsonValidationErrors('padding');
        $put(['padding_high_contrast' => -1])->assertStatus(422)->assertJsonValidationErrors('padding_high_contrast');
        $put(['max_zoom' => 401])->assertStatus(422)->assertJsonValidationErrors('max_zoom');
        $put(['align' => 'left'])->assertStatus(422)->assertJsonValidationErrors('align');
        $put(['top_gap_unit' => 'em'])->assertStatus(422)->assertJsonValidationErrors('top_gap_unit');
        // The gap's range depends on its unit.
        $put(['top_gap_unit' => 'pct', 'top_gap' => 51])->assertStatus(422)->assertJsonValidationErrors('top_gap');
        $put(['top_gap_unit' => 'px', 'top_gap' => 401])->assertStatus(422)->assertJsonValidationErrors('top_gap');
        $put(['top_gap_unit' => 'pct', 'top_gap' => 50])->assertOk();
    }

    public function test_operators_can_read_but_not_change_it(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => false]));

        $this->getJson('/api/settings/map-fit')->assertOk();
        $this->getJson('/api/map-config')->assertOk()->assertJsonPath('data.fit.padding', 30);
        $this->putJson('/api/settings/map-fit', $this->valid(['padding' => 10]))->assertForbidden();
    }

    public function test_wallboards_get_it_with_their_share(): void
    {
        $this->actingAsUser();
        $this->putJson('/api/settings/map-fit', $this->valid(['align' => 'top', 'padding' => 15]))->assertOk();
        auth()->forgetGuards();

        $share = MapShare::create(['map_id' => Map::factory()->create()->id, 'token' => MapShare::newToken(), 'enabled' => true]);

        $this->getJson("/api/public/wall/{$share->token}/map")->assertOk()
            ->assertJsonPath('share.fit.align', 'top')
            ->assertJsonPath('share.fit.padding', 15);
    }
}
