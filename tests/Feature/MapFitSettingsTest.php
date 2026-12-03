<?php

namespace Tests\Feature;

use App\Models\Map;
use App\Models\MapShare;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * How Fit to view frames a map (Settings > Engine > Maps): the Map page, Wallboards and
 * Geographic mode sets, env defaults for the Map page, "Same as Map page", validation, and
 * delivery to the map pages (map-config) and wallboards (their share).
 */
class MapFitSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const MAP = [
        'padding' => 30, 'padding_high_contrast' => 8,
        'vertical_align' => 'centre', 'vertical_gap_unit' => 'padding', 'vertical_gap' => 0,
        'horizontal_align' => 'centre', 'horizontal_gap_unit' => 'padding', 'horizontal_gap' => 0,
        'max_zoom' => 200,
    ];

    private function geo(array $overrides = []): array
    {
        return array_diff_key(array_merge(self::MAP, $overrides), ['max_zoom' => true]);
    }

    private function sets(array $map = [], ?array $wall = null, ?array $geo = null): array
    {
        return ['map' => array_merge(self::MAP, $map), 'wall' => $wall, 'geo' => $geo];
    }

    public function test_defaults_match_what_the_app_did_before_and_the_others_follow_the_map_page(): void
    {
        $this->actingAsUser();
        $defaults = ['map' => self::MAP, 'wall' => null, 'geo' => null];

        $this->getJson('/api/settings/map-fit')->assertOk()
            ->assertExactJson(['data' => $defaults, 'defaults' => $defaults]);
        $this->getJson('/api/map-config')->assertOk()
            ->assertJsonPath('data.fit', self::MAP)
            ->assertJsonPath('data.fit_geo', $this->geo());
    }

    public function test_env_defaults_set_the_map_page_and_parse_the_gaps(): void
    {
        $this->actingAsUser();
        config([
            'mymate.map.fit.vertical_align' => 'top', 'mymate.map.fit.vertical_gap' => '5%',
            'mymate.map.fit.horizontal_align' => 'left', 'mymate.map.fit.horizontal_gap' => '24px',
            'mymate.map.fit.padding' => '12',
        ]);

        $map = $this->getJson('/api/settings/map-fit')->assertOk()->json('defaults.map');
        $this->assertSame(['top', 'pct', 5], [$map['vertical_align'], $map['vertical_gap_unit'], $map['vertical_gap']]);
        $this->assertSame(['left', 'px', 24], [$map['horizontal_align'], $map['horizontal_gap_unit'], $map['horizontal_gap']]);
        $this->assertSame(12, $map['padding']);

        config(['mymate.map.fit.vertical_gap' => '40', 'mymate.map.fit.horizontal_gap' => 'padding']);
        $map = $this->getJson('/api/settings/map-fit')->assertOk()->json('data.map');
        $this->assertSame(['px', 40], [$map['vertical_gap_unit'], $map['vertical_gap']]);
        $this->assertSame(['padding', 0], [$map['horizontal_gap_unit'], $map['horizontal_gap']]);
    }

    public function test_bad_env_values_are_clamped_or_fall_back(): void
    {
        $this->actingAsUser();
        config([
            'mymate.map.fit.padding' => 500, 'mymate.map.fit.max_zoom' => 5, 'mymate.map.fit.padding_high_contrast' => -3,
            'mymate.map.fit.vertical_align' => 'middle', 'mymate.map.fit.horizontal_align' => 'top', 'mymate.map.fit.vertical_gap' => 'lots',
        ]);

        $this->getJson('/api/settings/map-fit')->assertOk()
            ->assertJsonPath('data.map.padding', 100)
            ->assertJsonPath('data.map.padding_high_contrast', 0)
            ->assertJsonPath('data.map.max_zoom', 50)
            ->assertJsonPath('data.map.vertical_align', 'centre')
            ->assertJsonPath('data.map.horizontal_align', 'centre')
            ->assertJsonPath('data.map.vertical_gap_unit', 'padding');
    }

    public function test_an_admin_saves_all_three_sets_and_each_surface_gets_its_own(): void
    {
        $this->actingAsUser();
        $map = ['padding' => 12, 'vertical_align' => 'top', 'vertical_gap_unit' => 'px', 'vertical_gap' => 300, 'max_zoom' => 150];
        $wall = array_merge(self::MAP, ['padding' => 5, 'horizontal_align' => 'left', 'horizontal_gap_unit' => 'pct', 'horizontal_gap' => 50]);
        $geo = $this->geo(['vertical_align' => 'bottom']);

        $this->putJson('/api/settings/map-fit', $this->sets($map, $wall, $geo))->assertOk()
            ->assertJsonPath('data.map.vertical_gap', 300)
            ->assertJsonPath('data.wall', $wall)
            ->assertJsonPath('data.geo', $geo);

        $this->getJson('/api/map-config')->assertOk()
            ->assertJsonPath('data.fit', array_merge(self::MAP, $map))
            ->assertJsonPath('data.fit_geo', $geo);
    }

    public function test_same_as_map_page_resolves_to_the_map_page_set(): void
    {
        $this->actingAsUser();
        $this->putJson('/api/settings/map-fit', $this->sets(['padding' => 17, 'horizontal_align' => 'right']))->assertOk()
            ->assertJsonPath('data.wall', null)
            ->assertJsonPath('data.geo', null);

        $fit = $this->getJson('/api/map-config')->assertOk()->json('data');
        $this->assertSame(17, $fit['fit']['padding']);
        $this->assertSame(17, $fit['fit_geo']['padding']);
        $this->assertSame('right', $fit['fit_geo']['horizontal_align']);
        $this->assertArrayNotHasKey('max_zoom', $fit['fit_geo']); // geographic mode keeps its own 4x
    }

    public function test_a_gap_set_to_padding_ignores_any_number_sent(): void
    {
        $this->actingAsUser();

        $this->putJson('/api/settings/map-fit', $this->sets(['vertical_align' => 'top', 'vertical_gap_unit' => 'padding', 'vertical_gap' => 999]))
            ->assertOk()->assertJsonPath('data.map.vertical_gap', 0);
    }

    public function test_out_of_range_and_unknown_values_are_refused(): void
    {
        $this->actingAsUser();
        $put = fn (array $body) => $this->putJson('/api/settings/map-fit', $body);

        $put($this->sets(['padding' => 101]))->assertStatus(422)->assertJsonValidationErrors('map.padding');
        $put($this->sets(['max_zoom' => 401]))->assertStatus(422)->assertJsonValidationErrors('map.max_zoom');
        $put($this->sets(['vertical_align' => 'middle']))->assertStatus(422)->assertJsonValidationErrors('map.vertical_align');
        $put($this->sets(['horizontal_align' => 'top']))->assertStatus(422)->assertJsonValidationErrors('map.horizontal_align');
        $put($this->sets(['vertical_gap_unit' => 'em']))->assertStatus(422)->assertJsonValidationErrors('map.vertical_gap_unit');
        // The gap's range depends on its unit, in every set.
        $put($this->sets(['vertical_gap_unit' => 'pct', 'vertical_gap' => 51]))->assertStatus(422)->assertJsonValidationErrors('map.vertical_gap');
        $put($this->sets(wall: array_merge(self::MAP, ['horizontal_gap_unit' => 'px', 'horizontal_gap' => 401])))->assertStatus(422)->assertJsonValidationErrors('wall.horizontal_gap');
        $put($this->sets(geo: $this->geo(['padding' => -1])))->assertStatus(422)->assertJsonValidationErrors('geo.padding');
        $put(['map' => self::MAP])->assertStatus(422)->assertJsonValidationErrors(['wall', 'geo']);
        $put($this->sets(['vertical_gap_unit' => 'pct', 'vertical_gap' => 50]))->assertOk();
    }

    public function test_a_row_saved_before_the_three_sets_still_reads_as_the_map_page(): void
    {
        $this->actingAsUser();
        Setting::create(['key' => 'map.fit', 'type' => 'json', 'value' => [
            'padding' => 15, 'padding_high_contrast' => 5, 'align' => 'top', 'top_gap_unit' => 'sides', 'top_gap' => 0, 'max_zoom' => 300,
        ]]);

        $this->getJson('/api/settings/map-fit')->assertOk()
            ->assertJsonPath('data.map.padding', 15)
            ->assertJsonPath('data.map.vertical_align', 'top')
            ->assertJsonPath('data.map.vertical_gap_unit', 'padding')
            ->assertJsonPath('data.map.max_zoom', 300)
            ->assertJsonPath('data.wall', null);
    }

    public function test_operators_can_read_but_not_change_it(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => false]));

        $this->getJson('/api/settings/map-fit')->assertOk();
        $this->getJson('/api/map-config')->assertOk()->assertJsonPath('data.fit.padding', 30);
        $this->putJson('/api/settings/map-fit', $this->sets(['padding' => 10]))->assertForbidden();
    }

    public function test_wallboards_get_the_wallboard_and_geographic_sets(): void
    {
        $this->actingAsUser();
        $wall = array_merge(self::MAP, ['vertical_align' => 'top', 'padding' => 15]);
        $this->putJson('/api/settings/map-fit', $this->sets(['padding' => 40], $wall, null))->assertOk();
        auth()->forgetGuards();

        $share = MapShare::create(['map_id' => Map::factory()->create()->id, 'token' => MapShare::newToken(), 'enabled' => true]);

        $this->getJson("/api/public/wall/{$share->token}/map")->assertOk()
            ->assertJsonPath('share.fit', $wall)
            ->assertJsonPath('share.fit_geo.padding', 40); // geographic mode follows the Map page here
    }
}
