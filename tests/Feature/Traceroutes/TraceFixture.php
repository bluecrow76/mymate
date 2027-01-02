<?php

namespace Tests\Feature\Traceroutes;

use App\Actions\Traceroutes\RecordTrace;
use App\Enums\AlertCondition;
use App\Enums\DeviceStatus;
use App\Enums\DeviceType;
use App\Enums\TraceReason;
use App\Models\AlertEvent;
use App\Models\AlertPolicy;
use App\Models\Device;
use App\Models\TraceRun;
use App\Models\TraceSource;
use App\Models\TraceTarget;
use App\Services\Trace\TraceHop;

/** Made-up routes: documentation addresses only. */
trait TraceFixture
{
    private const ADDRESS = '203.0.113.40';

    /** @param array<string, mixed> $with */
    private function device(array $with = []): Device
    {
        return Device::factory()->create($with + [
            'name' => 'branch-12', 'mgmt_ip' => self::ADDRESS, 'device_type' => DeviceType::Router, 'status' => DeviceStatus::Up, 'monitored' => true,
        ]);
    }

    private function target(?Device $device = null): TraceTarget
    {
        $device ??= $this->device();

        return TraceTarget::query()->create(['source_id' => TraceSource::server()->id, 'device_id' => $device->id, 'address' => $device->mgmt_ip, 'active' => true]);
    }

    /**
     * Hops from a short form: an address, null for no answer, or a list of addresses that took turns.
     *
     * @param  list<string|null|list<string>>  $hops
     * @param  list<float|null>  $ms
     * @return list<TraceHop>
     */
    private function hops(array $hops, array $ms = []): array
    {
        return array_map(static fn (int $i, string|array|null $h): TraceHop => $h === null ? new TraceHop(null)
            : new TraceHop(((array) $h)[0], (array) $h, null, (float) ($ms[$i] ?? ($i + 1) * 5), 0.0), array_keys($hops), $hops);
    }

    private function record(TraceTarget $target, array $hops, array $ms = [], TraceReason $reason = TraceReason::Scheduled, array $events = []): ?TraceRun
    {
        return app(RecordTrace::class)($target, $this->hops($hops, $ms), $reason, $events);
    }

    /** @param array<string, mixed> $with */
    private function problem(Device $device, array $with = []): AlertEvent
    {
        $policy = AlertPolicy::query()->create(['name' => 'Health', 'condition' => AlertCondition::ConnectionHealth, 'params' => [], 'enabled' => true, 'duration_seconds' => 0]);

        return AlertEvent::query()->create($with + [
            'alert_policy_id' => $policy->id, 'dedupe_key' => "device:{$device->id}:health", 'status' => 'firing', 'message' => 'Slow',
            'breach_started_at' => now(), 'fired_at' => now(),
        ]);
    }
}
