<?php

namespace App\Http\Controllers\Api;

use App\Actions\Traceroutes\DeviceTraceroutes;
use App\Enums\TraceReason;
use App\Http\Controllers\Controller;
use App\Jobs\RunTraceroutesJob;
use App\Models\Device;
use App\Models\TraceRun;
use App\Models\TraceSource;
use App\Models\TraceTarget;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

/**
 * The device page's Traceroutes tab. Route binding already 404s a device a restricted operator
 * can't see. Starting a trace is open to every operator, as the live trace is: it only ever goes to
 * the device's own address.
 */
class DeviceTracerouteController extends Controller
{
    public function index(Device $device, DeviceTraceroutes $traceroutes): JsonResponse
    {
        return response()->json(['data' => $traceroutes($device)]);
    }

    public function show(Device $device, TraceRun $run, DeviceTraceroutes $traceroutes): JsonResponse
    {
        abort_unless($run->target->device_id === $device->id, 404);

        return response()->json(['data' => $traceroutes->run($run)]);
    }

    public function store(Device $device, DeviceTraceroutes $traceroutes): JsonResponse
    {
        abort_if(filter_var($device->mgmt_ip, FILTER_VALIDATE_IP) === false, 422, 'This device has no management IP to trace.');
        abort_if($device->agent_id !== null, 422, 'This device is polled by an agent, and agents can\'t run traceroutes yet.');

        // A device that isn't traced automatically gets a target that stays inactive.
        $target = DeviceTraceroutes::target($device) ?? TraceTarget::query()->createOrFirst(
            ['source_id' => TraceSource::server()->id, 'device_id' => $device->id, 'address' => $device->mgmt_ip],
            ['active' => false],
        );
        if (Cache::add(RunTraceroutesJob::runningKey($target->id), true, now()->addMinutes(5))) {
            Cache::forget(RunTraceroutesJob::failedKey($target->id));
            RunTraceroutesJob::dispatch([['target_id' => $target->id, 'reason' => TraceReason::Manual->value, 'events' => []]]);
        }

        return response()->json(['data' => $traceroutes($device)], 202);
    }
}
