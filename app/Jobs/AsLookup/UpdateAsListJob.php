<?php

namespace App\Jobs\AsLookup;

use App\Actions\AsLookup\UpdateAsList;
use App\Support\AsLookupSettings;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Update the local AS list in the background. On the import queue: one job at a time, with a worker
 * timeout long enough for a slow download.
 */
class UpdateAsListJob implements ShouldQueue
{
    use Queueable;

    public int $timeout;

    public int $tries = 1;

    /** @param string|null $upload an uploaded file on the local disk; null downloads */
    public function __construct(public ?string $upload = null)
    {
        $this->timeout = (int) config('mymate.as_lookup.job_timeout', 900);
        $this->onQueue('import');
    }

    /** Queue one, unless one is already on its way. */
    public static function start(?string $upload = null): bool
    {
        $settings = app(AsLookupSettings::class);
        if ($settings->updating()) {
            return false;
        }
        $settings->putState(['updating_since' => now()->toIso8601String()]);
        self::dispatch($upload);

        return true;
    }

    public function handle(UpdateAsList $update): void
    {
        $update($this->upload);
    }

    public function failed(?Throwable $e): void
    {
        app(UpdateAsList::class)->failed('The update was cut off before it finished.', upload: $this->upload !== null);
        if ($this->upload !== null) {
            Storage::disk('local')->delete($this->upload);
        }
    }
}
