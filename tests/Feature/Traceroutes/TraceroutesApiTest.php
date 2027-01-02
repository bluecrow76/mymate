<?php

namespace Tests\Feature\Traceroutes;

use App\Enums\DeviceType;
use App\Enums\TraceReason;
use App\Jobs\RunTraceroutesJob;
use App\Models\Map;
use App\Models\TraceTarget;
use App\Models\User;
use App\Support\PollStats;
use App\Support\TracerouteSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Laravel\Horizon\Contracts\MetricsRepository;
use Laravel\Horizon\Contracts\WorkloadRepository;
use Tests\TestCase;

class TraceroutesApiTest extends TestCase
{
    use RefreshDatabase;
    use TraceFixture;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Queue::fake();
        $this->travelTo('2027-01-10 06:00:00');
    }

    public function test_settings_are_off_as_installed_and_admin_only(): void
    {
        $this->actingAsUser();
        $this->getJson('/api/settings/traceroutes')->assertOk()
            ->assertJsonPath('data.enabled', false)->assertJsonPath('data.interval_minutes', 360)
            ->assertJsonPath('data.healthy_days', 90)->assertJsonPath('data.alert_days', 400);

        $this->device();
        $this->putJson('/api/settings/traceroutes', ['enabled' => true, 'interval_minutes' => 60, 'healthy_days' => 0, 'alert_days' => 730])
            ->assertOk()->assertJsonPath('data.figures.routers', 1)->assertJsonPath('data.healthy_days', 0);
        $this->putJson('/api/settings/traceroutes', ['enabled' => true, 'interval_minutes' => 5, 'healthy_days' => 1, 'alert_days' => 1])
            ->assertJsonValidationErrors(['interval_minutes', 'healthy_days', 'alert_days']);

        $this->actingAs(User::factory()->create());
        $this->getJson('/api/settings/traceroutes')->assertForbidden();
        $this->putJson('/api/settings/traceroutes', [])->assertForbidden();
    }

    public function test_a_shorter_interval_takes_effect_straight_away(): void
    {
        $this->actingAsUser();
        $t = $this->target();
        $t->update(['last_run_at' => now(), 'next_run_at' => now()->addDay()]);

        $this->putJson('/api/settings/traceroutes', ['enabled' => true, 'interval_minutes' => 60, 'healthy_days' => 90, 'alert_days' => 400])->assertOk();

        $this->assertTrue($t->refresh()->next_run_at->lte(now()->addHour()));
    }

    public function test_the_tab_shows_up_when_there_is_something_to_show(): void
    {
        $this->actingAsUser();
        $device = $this->device();
        $url = "/api/devices/{$device->id}/summary";

        $this->getJson($url)->assertJsonPath('data.traceroutes', false);
        $this->record($this->target($device), ['10.0.0.1', self::ADDRESS]);
        $this->getJson($url)->assertJsonPath('data.traceroutes', true);
    }

    public function test_a_change_during_a_problem_lines_up_with_the_last_healthy_trace(): void
    {
        $this->actingAsUser();
        $device = $this->device();
        $vpn = $this->device(['name' => 'vpn-b', 'mgmt_ip' => '10.0.5.12']);
        $t = $this->target($device);
        $this->record($t, ['10.0.0.1', '10.0.5.11', '198.51.100.1', self::ADDRESS], [0.4, 0.9, 10, 20]);
        $other = $this->target($this->device(['name' => 'other', 'mgmt_ip' => '203.0.113.50']));
        $this->record($other, ['10.0.5.11', '203.0.113.50']);
        $this->travel(6)->hours();
        $this->record($other, ['10.0.5.12', '203.0.113.50']);
        $event = $this->problem($device);
        $run = $this->record($t, ['10.0.0.1', '10.0.5.12', null, '198.51.100.1', self::ADDRESS], [0.4, 0.9, null, 28, 39], TraceReason::AlertStart, [$event->id]);

        $data = $this->getJson("/api/devices/{$device->id}/traceroutes")->assertOk()->json('data');

        $this->assertSame('changed', $data['summary']['state']);
        $this->assertTrue($data['summary']['problem']);
        $this->assertEquals(19, $data['summary']['delta_ms']);
        $this->assertSame(1, $data['summary']['changed_row']);
        $this->assertSame(1, $data['summary']['others_changed']);
        $this->assertSame(['same', 'changed', 'new', 'same', 'same'], array_column($data['comparison']['rows'], 'state'));
        $this->assertSame(['id' => $vpn->id, 'name' => 'vpn-b'], $data['comparison']['now']['hops'][1]['device']);
        $this->assertSame(3, $data['comparison']['slower_from_row']);
        $this->assertCount(2, $data['routes']);
        $this->assertSame([$event->id], $data['runs'][0]['alert_ids']);

        $this->getJson("/api/devices/{$device->id}/traceroutes/{$run->id}")->assertOk()->assertJsonPath('data.before.avg_ms', 20);
        $this->getJson("/api/devices/{$vpn->id}/traceroutes/{$run->id}")->assertNotFound();
        $this->getJson('/api/alert-events')->assertJsonPath('data.0.trace_run_id', $run->id);
    }

    public function test_states_without_a_change(): void
    {
        $this->actingAsUser();
        $device = $this->device();
        $url = "/api/devices/{$device->id}/traceroutes";
        $this->getJson($url)->assertJsonPath('data.summary', null)->assertJsonPath('data.automatic', true);

        $t = $this->target($device);
        $this->record($t, ['10.0.0.1', '198.51.100.1', self::ADDRESS], [1, 10, 20]);
        $this->getJson($url)->assertJsonPath('data.summary.state', 'stable')->assertJsonPath('data.comparison.before', null);

        $event = $this->problem($device);
        $this->record($t, ['10.0.0.1', '198.51.100.1', self::ADDRESS], [1, 25, 38], TraceReason::AlertStart, [$event->id]);
        $this->getJson($url)->assertJsonPath('data.summary.state', 'slower')->assertJsonPath('data.comparison.slower_from_row', 1);

        $this->travel(1)->minutes();
        $this->record($t, ['10.0.0.1', null], [], TraceReason::AlertOpen, [$event->id]);
        $this->getJson($url)->assertJsonPath('data.summary.state', 'unreached')->assertJsonPath('data.summary.last_answer', 1);
    }

    public function test_a_healthy_change_is_shown_against_the_old_route_for_a_day(): void
    {
        $this->actingAsUser();
        $device = $this->device();
        $t = $this->target($device);
        $this->record($t, ['10.0.0.1', self::ADDRESS]);
        $this->travel(6)->hours();
        $this->record($t, ['10.0.0.2', self::ADDRESS]);
        $url = "/api/devices/{$device->id}/traceroutes";

        $this->getJson($url)->assertJsonPath('data.summary.state', 'changed')->assertJsonPath('data.summary.problem', false)
            ->assertJsonPath('data.comparison.before.hops.0.ip', '10.0.0.1');
        $this->travel(25)->hours();
        $this->getJson($url)->assertJsonPath('data.summary.state', 'stable');
    }

    public function test_any_operator_can_trace_now_any_device_the_server_reaches(): void
    {
        $switch = $this->device(['device_type' => DeviceType::Switch]);
        $this->actingAs(User::factory()->create());

        $this->postJson("/api/devices/{$switch->id}/traceroutes")->assertStatus(202)->assertJsonPath('data.running', true);
        $this->postJson("/api/devices/{$switch->id}/traceroutes")->assertStatus(202);

        Queue::assertPushedOn('traceroute', RunTraceroutesJob::class);
        Queue::assertPushed(RunTraceroutesJob::class, 1);
        $this->assertFalse(TraceTarget::query()->sole()->active);
        app(TracerouteSettings::class)->save(['enabled' => true]);
        $this->artisan('mymate:traceroutes')->run();
        Queue::assertPushed(RunTraceroutesJob::class, 1);

        $this->postJson('/api/devices/'.$this->device(['name' => 'static', 'mgmt_ip' => null])->id.'/traceroutes')->assertStatus(422);
    }

    public function test_a_restricted_operator_sees_no_other_devices(): void
    {
        $device = $this->device();
        $hidden = $this->device(['name' => 'core', 'mgmt_ip' => '10.0.0.1']);
        $this->record($this->target($device), ['10.0.0.1', self::ADDRESS]);
        $map = Map::factory()->create();
        $map->devices()->attach($device->id, ['x' => 0, 'y' => 0]);
        $user = User::factory()->create();
        $user->forceFill(['restricted' => true])->save();
        $user->maps()->attach($map);
        $this->actingAs($user->fresh());

        $this->getJson("/api/devices/{$device->id}/traceroutes")->assertOk()->assertJsonPath('data.comparison.now.hops.0.device', null);
        $this->getJson("/api/devices/{$hidden->id}/traceroutes")->assertNotFound();
    }

    public function test_the_polling_load_says_whether_traces_keep_up(): void
    {
        $this->actingAsUser();
        $load = function (float $wait = 0): array {
            $this->mock(WorkloadRepository::class)->shouldReceive('get')->andReturn([['name' => 'traceroute', 'length' => 3, 'wait' => $wait, 'processes' => 1]]);
            $data = $this->getJson('/api/settings/polling-load')->assertOk()->json('data');

            return [$data['traceroutes'], collect($data['pools'])->firstWhere('queue', 'traceroute')];
        };
        $this->assertSame([null, null], $load());

        app(TracerouteSettings::class)->save(['enabled' => true]);
        $t = $this->target();
        $t->update(['next_run_at' => now()->subMinute()]);
        PollStats::recordFailure('traceroute');
        $this->mock(MetricsRepository::class)->shouldReceive('runtimeForJob')->andReturn(15800.4);

        [$figures, $pool] = $load(40); // a few waiting is normal with one worker
        $this->assertSame(['devices' => 1, 'interval_minutes' => 360, 'batch' => 10, 'average_ms' => 15800, 'late' => 0, 'failed_last_hour' => 1], $figures);
        $this->assertSame(['MYMATE_TRACEROUTE_PROCESSES', false], [$pool['env'], $pool['behind']]);
        $this->assertTrue($load(400)[1]['behind']);

        $t->update(['next_run_at' => now()->subMinutes(10)]);
        [$figures, $pool] = $load();
        $this->assertSame([1, true], [$figures['late'], $pool['behind']]);
    }
}
