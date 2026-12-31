<?php

namespace Tests\Feature;

use App\Enums\AlertCondition;
use App\Enums\DeviceType;
use App\Models\AlertEvent;
use App\Models\AlertPolicy;
use App\Models\AlertSuppression;
use App\Models\AlertTransport;
use App\Models\Device;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\SimulatesOutages;
use Tests\TestCase;

/** Recovery updates beside alert suppression and trial runs: an alert nobody got can't speak for other devices. */
class RecoveryUpdatesSuppressionTest extends TestCase
{
    use RefreshDatabase;
    use SimulatesOutages;

    private Device $router;

    private Device $switch;

    private Device $ap;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        $this->startClock();
        $this->router = $this->device('RTR', null, DeviceType::Router);
        $this->switch = $this->device('SW', $this->router);
        $this->ap = $this->device('AP', $this->switch);
    }

    /** @param  array<string, mixed>  $params */
    private function policy(array $params = []): void
    {
        AlertPolicy::factory()->create([
            'condition' => AlertCondition::DeviceDown, 'params' => $params + ['duration_minutes' => 1, 'recovery_updates' => true],
        ])->transports()->attach(AlertTransport::factory()->create(['type' => 'teams', 'config' => ['webhook_url' => 'https://teams.example.test/t']])->id);
    }

    private function suppress(Device $device): void
    {
        AlertSuppression::factory()->create(['device_id' => $device->id]);
    }

    /** @return list<string> */
    private function messages(): array
    {
        return collect(Http::recorded())->map(fn ($r) => (string) $r[0]['text'])
            ->map(fn (string $t) => preg_match('/^(?:⚠️ )?((?:\S+ )?\[[A-Z ]+\](?: \[\+[\d\/]+\])?) (\S+)/u', $t, $m) === 1 ? "{$m[1]} {$m[2]}" : $t)->values()->all();
    }

    public function test_a_held_router_alert_leaves_the_switch_to_report_itself(): void
    {
        $this->policy();
        $this->down($this->switch, $this->ap);
        $this->runUntil(240);
        $this->suppress($this->router);
        $this->down($this->router);
        $this->runUntil(480);
        $this->up($this->router, $this->switch, $this->ap);
        $this->runUntil(900);

        $this->assertSame(['[DOWN] [+1] SW', '✅ [UP] [+1/1] SW'], $this->messages());
        $this->assertSame(0, AlertEvent::whereNotNull('recovery_waiting')->count());
    }

    public function test_a_device_behind_a_held_alert_isnt_called_still_down(): void
    {
        $this->policy();
        $this->suppress($this->router);
        $this->down($this->router, $this->switch, $this->ap);
        $this->runUntil(300);
        $this->up($this->router);
        $this->runUntil(900);

        $this->assertSame(['[DOWN] [+1] SW'], $this->messages());
    }

    public function test_a_suppressed_switch_is_still_counted_and_waited_for_by_its_router(): void
    {
        $this->policy();
        $this->suppress($this->switch);
        $this->down($this->router, $this->switch, $this->ap);
        $this->runUntil(300);
        $this->up($this->router);
        $this->runUntil(840); // past the switch's own wait: its alert is held, so nothing was said
        $this->up($this->switch, $this->ap);
        $this->runUntil(1200);

        $this->assertSame(['[DOWN] [+2] RTR', '🔄 [UP] [+0/2] RTR', '✅ [UP] [+2/2] RTR'], $this->messages());
    }

    public function test_updates_end_when_the_router_drops_again_and_that_is_held(): void
    {
        $this->policy();
        $this->down($this->router, $this->switch, $this->ap);
        $this->runUntil(300);
        $this->up($this->router);
        $this->runUntil(400);
        $this->suppress($this->router);
        $this->down($this->router);
        $this->runUntil(600);
        $this->up($this->router, $this->switch, $this->ap);
        $this->runUntil(1000);

        $this->assertSame(['[DOWN] [+2] RTR', '🔄 [UP] [+0/2] RTR'], $this->messages());
        $this->assertSame(0, AlertEvent::whereNotNull('recovery_waiting')->count());
    }

    public function test_a_policy_on_trial_sends_nothing_and_leaves_no_updates_running(): void
    {
        $this->policy(['shadow' => true]);
        $this->down($this->router, $this->switch, $this->ap);
        $this->runUntil(300);
        $this->up($this->router);
        $this->runUntil(400);
        $this->up($this->switch, $this->ap);
        $this->runUntil(900);

        $this->assertSame([], $this->messages());
        $this->assertSame(0, AlertEvent::withShadow()->where(fn ($q) => $q->whereNotNull('recovery_waiting')->orWhere('status', '!=', 'resolved'))->count());
    }
}
