<?php

namespace App\Http\Controllers\Api;

use App\Actions\AsLookup\UpdateAsList;
use App\Http\Controllers\Controller;
use App\Http\Requests\AsLookup\UpdateAsLookupSettingsRequest;
use App\Jobs\AsLookup\UpdateAsListJob;
use App\Services\AsLookup\AsLookup;
use App\Support\AsLookupSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** The AS/ASN lookups card on Settings > Engine. Admin-only (route group). */
class AsLookupSettingController extends Controller
{
    public function __construct(private readonly AsLookupSettings $settings) {}

    public function show(): JsonResponse
    {
        return response()->json(['data' => $this->view()]);
    }

    /** Save. Turning local lookups on without a list starts the first download straight away. */
    public function update(UpdateAsLookupSettingsRequest $request): JsonResponse
    {
        $before = $this->settings->all();
        $this->settings->save($request->validated());
        $after = $this->settings->all();

        // A new address deserves a try now, not when the old one's retry was due.
        if ($after['source_url'] !== $before['source_url']) {
            $this->settings->putState(['retry_at' => null, 'failures' => null]);
        }
        if (! $this->settings->hasList() && $after !== $before && $this->settings->updateDue()) {
            UpdateAsListJob::start();
        }

        return $this->show();
    }

    /** Update the list now: from an uploaded file when there is one, else by download. */
    public function updateList(Request $request): JsonResponse
    {
        $request->validate(['file' => ['sometimes', 'file', 'max:'.(20 * 1024)]]);
        if ($this->settings->updating()) {
            return response()->json(['message' => 'An update is already under way.'], 409);
        }

        $upload = $request->file('file')?->store(UpdateAsList::DIR, 'local');
        if (! UpdateAsListJob::start($upload ?: null)) {
            if ($upload) {
                Storage::disk('local')->delete($upload);
            }

            return response()->json(['message' => 'An update is already under way.'], 409);
        }

        return response()->json(['data' => $this->view()], 202);
    }

    public function removeList(UpdateAsList $list): JsonResponse
    {
        if ($this->settings->updating()) {
            return response()->json(['message' => 'The list is being updated. Try again when that\'s done.'], 409);
        }
        // It would only be downloaded again within the hour.
        if ($this->settings->nextUpdate() !== null) {
            return response()->json(['message' => 'Turn off automatic downloads first.'], 422);
        }
        $list->remove();

        return $this->show();
    }

    public function test(AsLookup $lookup): JsonResponse
    {
        abort_unless($this->settings->remoteOn(), 422, 'Remote lookups are off.');

        return response()->json(['ok' => $lookup->checkRemote(), 'data' => $this->view()]);
    }

    /** @return array<string, mixed> */
    private function view(): array
    {
        $s = $this->settings->state();

        return $this->settings->all() + [
            'default_source_url' => (string) config('mymate.as_lookup.source_url'),
            'updating' => $this->settings->updating(),
            'next_update_at' => $this->settings->nextUpdate()?->toIso8601String(),
            'error' => isset($s['error']) ? [
                'message' => $s['error'],
                'rejected' => (bool) ($s['error_rejected'] ?? false),
                'at' => $s['error_at'] ?? null,
            ] : null,
            'list' => $this->settings->hasList() ? [
                'ranges_v4' => (int) $s['ranges_v4'],
                'ranges_v6' => (int) $s['ranges_v6'],
                'names' => (int) $s['names'],
                'published_at' => $s['published_at'],
                'loaded_at' => $s['loaded_at'],
                'checked_at' => $s['checked_at'],
                'source' => $s['source'],
                'old' => $this->settings->isOld(),
                'bytes' => self::bytes('as_ranges') + self::bytes('as_names'),
            ] : null,
            'remote' => [
                'service' => (string) config('mymate.tools.bgp.host', 'bgp.tools'),
                'answers' => DB::table('as_answers')->count(),
                'answer_days' => (int) config('mymate.as_lookup.answer_days', 30),
                'answered_at' => $s['remote_answered_at'] ?? null,
                'failed_at' => $s['remote_failed_at'] ?? null,
                'bytes' => self::bytes('as_answers'),
            ],
        ];
    }

    private static function bytes(string $table): int
    {
        return (int) DB::scalar('SELECT pg_total_relation_size(?::regclass)', [$table]);
    }
}
