<?php

namespace App\Actions\Traceroutes;

use App\Enums\DeviceType;
use App\Models\Device;
use App\Models\TraceSource;
use App\Models\TraceTarget;
use App\Services\AsLookup\AsLookup;
use Illuminate\Support\Carbon;

/**
 * Keep the list of what the server traces in step with the devices: every router, whatever its
 * address, and every internet / upstream device with a public one. Paused devices and the ones an
 * agent polls are left out (the server may not even reach those). A device that gets another
 * address starts a new target; the old one keeps its history.
 */
class SyncTraceTargets
{
    /** New targets get their first trace within this time, spread out. */
    private const SPREAD_MINUTES = 30;

    public function __invoke(): void
    {
        $source = TraceSource::server();
        $wanted = Device::withoutGlobalScope('visibility')->pollable()->inPollScope(null)
            ->whereIn('device_type', [DeviceType::Router, DeviceType::Internet])
            ->get(['id', 'mgmt_ip', 'device_type'])
            ->filter(static fn (Device $d): bool => self::traced($d))
            ->pluck('mgmt_ip', 'id')->all();

        $targets = TraceTarget::query()->where('source_id', $source->id)->get(['id', 'device_id', 'address', 'active', 'last_run_at', 'next_run_at']);
        foreach ($targets as $t) {
            $active = isset($wanted[$t->device_id]) && self::same($wanted[$t->device_id], $t->address);
            if ($active) {
                unset($wanted[$t->device_id]);
            }
            if ($active !== $t->active) {
                $t->update(['active' => $active, 'next_run_at' => $active ? now() : null]);
            }
        }

        $i = 0;
        $n = count($wanted);
        foreach ($wanted as $deviceId => $address) {
            TraceTarget::query()->createOrFirst(
                ['source_id' => $source->id, 'device_id' => $deviceId, 'address' => $address],
                ['active' => true, 'next_run_at' => Carbon::now()->addSeconds(intdiv(self::SPREAD_MINUTES * 60 * $i++, $n))],
            );
        }
    }

    /** Whether a device is of a kind that's traced automatically. */
    public static function traced(Device $device): bool
    {
        if (filter_var($device->mgmt_ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        return match ($device->device_type) {
            DeviceType::Router => true,
            DeviceType::Internet => AsLookup::isPublic($device->mgmt_ip),
            default => false,
        };
    }

    public static function same(string $a, string $b): bool
    {
        return $a === $b || @inet_pton($a) === @inet_pton($b);
    }
}
