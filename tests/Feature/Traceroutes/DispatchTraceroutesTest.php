<?php

namespace Tests\Feature\Traceroutes;

use App\Actions\Traceroutes\PruneTraceroutes;
use App\Enums\DeviceType;
use App\Enums\TraceReason;
use App\Jobs\RunTraceroutesJob;
use App\Models\Agent;
use App\Models\TraceRoute;
use App\Models\TraceRun;
use App\Models\TraceTarget;
use App\Services\Trace\Tracer;
use App\Support\PollStats;
use App\Support\TracerouteSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class DispatchTraceroutesTest extends TestCase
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

    private function on(array $with = []): void
    {
        app(TracerouteSettings::class)->save(['enabled' => true] + $with);
    }

    /** @return list<array{target_id: int, reason: string, events: list<int>}> what was queued by this pass */
    private function pass(): array
    {
        $before = Queue::pushed(RunTraceroutesJob::class)->count();
        $this->artisan('mymate:traceroutes')->assertSuccessful()->run();

        return Queue::pushed(RunTraceroutesJob::class)->slice($before)->flatMap(static fn (RunTraceroutesJob $j): array => $j->batch)->values()->all();
    }

    public function test_off_does_nothing(): void
    {
        $this->device();

        $this->assertSame([], $this->pass());
        $this->assertSame(0, TraceTarget::query()->count());
    }

    public function test_it_picks_routers_and_anything_with_a_public_address(): void
    {
        $this->on();
        $yes = [
            $this->device(['name' => 'vpn-router', 'mgmt_ip' => '10.1.0.1']),
            $this->device(['name' => 'net', 'mgmt_ip' => '8.8.8.8', 'device_type' => DeviceType::Internet]),
            $this->device(['name' => 'site-wan', 'mgmt_ip' => '1.1.1.1', 'device_type' => DeviceType::Unknown]),
            $this->device(['name' => 'server', 'mgmt_ip' => '9.9.9.9', 'device_type' => DeviceType::Server]),
            $this->device(['name' => 'v6', 'mgmt_ip' => '2606:4700:4700::1111', 'device_type' => DeviceType::Server]),
        ];
        $this->device(['name' => 'net-private', 'mgmt_ip' => '10.1.0.2', 'device_type' => DeviceType::Internet]);
        $this->device(['name' => 'switch', 'mgmt_ip' => '10.1.0.3', 'device_type' => DeviceType::Switch]);
        $this->device(['name' => 'paused', 'mgmt_ip' => '10.1.0.4', 'monitored' => false]);
        $this->device(['name' => 'static', 'mgmt_ip' => null]);
        $this->device(['name' => 'paused-public', 'mgmt_ip' => '8.8.4.4', 'device_type' => DeviceType::Server, 'monitored' => false]);
        $this->device(['name' => 'remote', 'mgmt_ip' => '10.1.0.5', 'agent_id' => Agent::factory()->create()->id]);

        $this->pass();

        $this->assertEqualsCanonicalizing(array_column($yes, 'id'), TraceTarget::query()->pluck('device_id')->all());
    }

    public function test_first_traces_are_spread_then_each_keeps_its_own_clock(): void
    {
        $this->on();
        $this->device(['name' => 'a', 'mgmt_ip' => '10.1.0.1']);
        $this->device(['name' => 'b', 'mgmt_ip' => '10.1.0.2']);

        $this->assertCount(1, $this->pass());
        $this->travel(15)->minutes();
        $this->assertCount(1, $this->pass());
        $this->assertSame([], $this->pass());
        $this->travelTo('2027-01-10 12:00:00');
        $this->assertCount(1, $this->pass());
        $this->travelTo('2027-01-10 12:15:00');
        $this->assertCount(1, $this->pass());
    }

    public function test_only_around_alerts_still_takes_a_first_trace(): void
    {
        $this->on(['interval_minutes' => 0]);
        $this->device();

        $this->assertCount(1, $this->pass());
        $this->travel(30)->days();
        $this->assertSame([], $this->pass());
    }

    public function test_pausing_stops_a_target_and_a_new_address_starts_another(): void
    {
        $this->on();
        $device = $this->device(['mgmt_ip' => '10.1.0.1']);
        $this->pass();

        $device->update(['mgmt_ip' => '10.1.0.9']);
        $this->pass();
        $this->assertSame(['10.1.0.1' => false, '10.1.0.9' => true], TraceTarget::query()->orderBy('id')->pluck('active', 'address')->all());

        $device->update(['monitored' => false]);
        $this->travel(1)->day();
        $this->assertSame([], $this->pass());
    }

    public function test_an_alert_is_traced_at_its_start_while_open_and_after_recovery(): void
    {
        $this->on(['interval_minutes' => 0]);
        $device = $this->device();
        $this->pass();
        $t = TraceTarget::query()->sole();
        $event = $this->problem($device, ['status' => 'pending', 'fired_at' => null, 'shadow' => true]);

        $this->assertSame([['target_id' => $t->id, 'reason' => 'alert_start', 'events' => [$event->id]]], $this->pass());
        $this->assertSame([], $this->pass()); // on its way
        $this->record($t, [self::ADDRESS], [], TraceReason::AlertStart, [$event->id]);

        $this->travel(20)->minutes();
        $this->assertSame([], $this->pass()); // not fired yet
        $event->update(['status' => 'firing', 'fired_at' => now()]);
        $this->assertSame(['alert_open'], array_column($this->pass(), 'reason'));
        $this->record($t, [self::ADDRESS], [], TraceReason::AlertOpen, [$event->id]);
        $this->travel(2)->hours();
        $this->assertSame([], $this->pass());

        $event->update(['status' => 'resolved', 'resolved_at' => now()]);
        $this->assertSame(['recovered'], array_column($this->pass(), 'reason'));
        $this->record($t, [self::ADDRESS], [], TraceReason::Recovered, [$event->id]);
        $this->travel(20)->minutes();
        $this->assertSame([], $this->pass());
    }

    public function test_two_policies_on_one_problem_share_a_trace(): void
    {
        $this->on(['interval_minutes' => 0]);
        $device = $this->device();
        $this->pass();
        $ids = [$this->problem($device)->id, $this->problem($device)->id];

        $jobs = $this->pass();

        $this->assertCount(1, $jobs);
        $this->assertEqualsCanonicalizing($ids, $jobs[0]['events']);
    }

    public function test_the_job_stores_what_came_back_and_marks_what_didnt(): void
    {
        $a = $this->target();
        $b = $this->target($this->device(['name' => 'b', 'mgmt_ip' => '203.0.113.41', 'ping_source' => '10.0.0.5']));
        Cache::put(RunTraceroutesJob::runningKey($a->id), true);
        $tracer = new class([$a->id => $this->hops(['10.0.0.1', self::ADDRESS]), $b->id => null]) implements Tracer
        {
            public array $seen = [];

            public function __construct(private array $results) {}

            public function trace(array $targets): array
            {
                $this->seen = $targets;

                return $this->results;
            }
        };
        $this->app->instance(Tracer::class, $tracer);

        $job = new RunTraceroutesJob(array_map(static fn (int $id): array => ['target_id' => $id, 'reason' => 'scheduled', 'events' => []], [$a->id, $b->id, 999999]));
        $this->app->call([$job, 'handle']);

        $this->assertSame('10.0.0.5', $tracer->seen[$b->id]['source']);
        $this->assertNotNull($a->refresh()->last_run_at);
        $this->assertNull($b->refresh()->last_run_at);
        $this->assertFalse(Cache::has(RunTraceroutesJob::runningKey($a->id)));
        $this->assertTrue(Cache::has(RunTraceroutesJob::failedKey($b->id)));
        $this->assertSame(1, PollStats::failuresLastHour('traceroute'));
    }

    public function test_pruning_follows_the_keep_times_and_spares_open_alerts(): void
    {
        $device = $this->device();
        $t = $this->target($device);
        $closed = $this->problem($device, ['status' => 'resolved', 'resolved_at' => now()]);
        $open = $this->problem($device);
        $this->record($t, ['10.0.0.1', self::ADDRESS]);
        $old = $this->record($t, ['10.0.0.2', self::ADDRESS], [], TraceReason::AlertStart, [$closed->id]);
        $kept = $this->record($t, ['10.0.0.3', self::ADDRESS], [], TraceReason::AlertStart, [$open->id]);

        $this->travel(91)->days();
        $this->record($t, ['10.0.0.4', self::ADDRESS]);
        app(PruneTraceroutes::class)();
        $this->assertSame(3, TraceRun::query()->count()); // the first trace went
        $this->assertSame(1, DB::table('trace_route_stats')->count());

        $this->travel(320)->days();
        app(PruneTraceroutes::class)();
        $this->assertNull($old->fresh());
        $this->assertNotNull($kept->fresh());
        $this->assertSame(0, TraceRoute::query()->whereKey($old->route_id)->count());
    }
}
