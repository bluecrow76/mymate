<?php

namespace Tests\Feature\Traceroutes;

use App\Enums\DeviceStatus;
use App\Enums\TraceReason;
use App\Models\TraceRoute;
use App\Models\TraceRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RecordTraceTest extends TestCase
{
    use RefreshDatabase;
    use TraceFixture;

    private const A = ['10.0.0.1', '198.51.100.1', '198.51.100.9', self::ADDRESS];

    private const B = ['10.0.0.1', '198.51.100.1', '192.0.2.9', self::ADDRESS];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-01-10 06:00:00');
    }

    public function test_a_stable_route_is_stored_once_with_running_figures(): void
    {
        $t = $this->target();

        $this->assertSame(TraceReason::First, $this->record($t, self::A, [1, 2, 3, 20])->reason);
        $this->travel(6)->hours();
        $this->assertNull($this->record($t, self::A, [1, 2, 3, 26]));
        $this->travel(6)->hours(); // 18:00
        $this->assertNull($this->record($t, self::A, [1, 2, 9, 23]));
        $this->travel(7)->hours(); // the next day
        $this->assertNull($this->record($t, self::A));

        $this->assertSame(1, TraceRoute::query()->count());
        $this->assertSame(1, TraceRun::query()->count());
        $rows = DB::table('trace_route_stats')->orderBy('day')->get();
        $this->assertSame([3, 1], $rows->pluck('traces')->all());
        $this->assertEqualsWithDelta([20, 23, 26], [$rows[0]->min_ms, $rows[0]->avg_ms, $rows[0]->max_ms], 0.01);
        $this->assertEquals(['n' => 3, 'min' => 3, 'avg' => 5, 'max' => 9, 'loss' => 0], json_decode($rows[0]->hops, true)[2]);
    }

    public function test_silent_hops_and_shared_load_dont_make_a_new_route(): void
    {
        $t = $this->target();
        $this->record($t, ['10.0.0.1', null, '198.51.100.9', self::ADDRESS]);

        $this->record($t, self::A); // hop 2 answers: filled in
        $this->record($t, ['10.0.0.1', '198.51.100.1', null, self::ADDRESS]);
        $this->record($t, ['10.0.0.1', '198.51.100.1', ['198.51.100.8', '198.51.100.9'], self::ADDRESS]);

        $this->assertSame(1, TraceRoute::query()->count());
        $this->assertSame(self::A, DB::table('trace_route_hops')->orderBy('position')->pluck('address')->all());

        // Once filled in, another address there is another route.
        $this->assertSame(TraceReason::NewRoute, $this->record($t, ['10.0.0.1', '198.51.100.2', '198.51.100.9', self::ADDRESS])->reason);
    }

    public function test_a_change_is_noted_and_going_back_clears_it(): void
    {
        $t = $this->target();
        $this->record($t, self::A, [1, 2, 3, 20]);
        $this->travel(6)->hours();

        $run = $this->record($t, self::B);

        $t->refresh();
        $this->assertSame('2027-01-10 12:00', $t->changed_at->format('Y-m-d H:i'));
        $this->assertSame('2027-01-10 06:00', $t->changed_from_at->format('Y-m-d H:i'));
        $this->assertEquals(20, $t->changed_from_hops[3]['avg']);
        $this->assertSame($t->changed_from_route_id, $run->baseline_route_id);

        $this->travel(6)->hours();
        $this->record($t, self::A);
        $this->assertNull($t->refresh()->changed_at);
    }

    public function test_taking_turns_is_no_change_but_a_route_from_long_ago_is(): void
    {
        $t = $this->target();
        foreach ([self::A, self::B, self::A, self::B] as $route) {
            $this->record($t, $route);
            $this->travel(6)->hours();
        }
        $this->assertNull($t->refresh()->changed_at);

        $this->travel(8)->days();
        $this->record($t, self::B); // B alone for long enough
        $this->travel(6)->hours();
        $this->record($t, self::A);
        $this->assertNotNull($t->refresh()->changed_at);
    }

    public function test_traces_during_a_problem_stay_out_of_the_healthy_figures(): void
    {
        $device = $this->device();
        $t = $this->target($device);
        $this->record($t, self::A, [1, 2, 3, 20]);
        $event = $this->problem($device, ['status' => 'pending', 'fired_at' => null, 'shadow' => true]);

        $run = $this->record($t, self::A, [1, 2, 18, 40], TraceReason::AlertStart, [$event->id]);

        $this->assertFalse($run->healthy);
        $this->assertEquals(20, $run->baseline_hops[3]['avg']);
        $this->assertSame([$event->id], DB::table('trace_run_alerts')->pluck('alert_event_id')->all());
        $this->assertSame([40.0, 20.0], DB::table('trace_route_stats')->orderBy('healthy')->pluck('avg_ms')->map(floatval(...))->all());
        $this->assertEquals(20, $t->refresh()->last_healthy_hops[3]['avg']);
    }

    public function test_a_trace_that_doesnt_arrive_is_kept_once_and_changes_nothing(): void
    {
        $device = $this->device(['status' => DeviceStatus::Down]);
        $t = $this->target($device);
        $this->record($t, self::A);
        $route = $t->refresh()->last_route_id;

        $this->record($t, ['10.0.0.1', '198.51.100.1', null, null]);
        $this->travel(6)->hours();
        $run = $this->record($t, ['10.0.0.1', '198.51.100.1', null, null, null]);

        $this->assertFalse($run->reached);
        $this->assertCount(2, $run->hops);
        $this->assertSame(1, TraceRun::query()->where('reached', false)->count());
        $this->assertSame($route, $t->refresh()->last_route_id);
        $this->assertNull($this->record($t, [null, null]));
    }

    public function test_two_devices_keep_their_own_figures(): void
    {
        $a = $this->target();
        $b = $this->target($this->device(['name' => 'branch-13', 'mgmt_ip' => '203.0.113.41']));
        $this->record($a, self::A);
        $this->record($b, [...array_slice(self::A, 0, 3), '203.0.113.41']);

        $this->assertSame(2, TraceRoute::query()->count());
        $this->assertSame([1, 1], DB::table('trace_route_stats')->pluck('traces')->all());
    }
}
