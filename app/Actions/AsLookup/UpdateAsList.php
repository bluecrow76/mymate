<?php

namespace App\Actions\AsLookup;

use App\Services\AsLookup\AsListException;
use App\Support\AsLookupSettings;
use App\Support\EngineLog;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * One update of the local AS list, from the download address or from an uploaded file, with the
 * outcome recorded for the settings card. Whatever goes wrong, the current list stays in use.
 *
 * After a failed download the next try is an hour later, then two, four... up to a day. A list that
 * arrived but wasn't fit to use waits a day: asking again sooner would only fetch the same file.
 */
class UpdateAsList
{
    public const DIR = 'as-list';

    public function __construct(
        private readonly AsLookupSettings $settings,
        private readonly DownloadAsList $download,
        private readonly LoadAsList $load,
    ) {}

    /** @param string|null $upload a file on the local disk; null downloads */
    public function __invoke(?string $upload = null): bool
    {
        $disk = Storage::disk('local');
        $disk->makeDirectory(self::DIR);
        $file = $upload ?? self::DIR.'/download-'.bin2hex(random_bytes(6));
        $path = $disk->path($file);
        $url = $this->settings->all()['source_url'];

        try {
            if ($upload === null) {
                // Only the address the list came from can say that it hasn't changed.
                $since = $this->settings->hasList() && ($this->settings->state()['source'] ?? null) === $url
                    ? $this->settings->date('published_at') : null;
                $published = ($this->download)($url, $path, $since);
                if ($published === false) {
                    $this->done([]);

                    return true;
                }
            } else {
                $published = self::gzipDate($path);
            }

            $s = $this->settings->state();
            $counts = ($this->load)($path, (int) (($s['ranges_v4'] ?? 0) + ($s['ranges_v6'] ?? 0)));
            $this->done($counts + [
                'published_at' => $published->toIso8601String(),
                'loaded_at' => now()->toIso8601String(),
                'source' => $upload === null ? $url : 'upload',
            ]);

            return true;
        } catch (Throwable $e) {
            $known = $e instanceof AsListException;
            $this->failed($known ? $e->getMessage() : 'Something went wrong on the server. The engine log has the details.', $known && $e->rejected, $upload !== null);
            EngineLog::warning('as list: update failed', ['error' => $e->getMessage(), 'upload' => $upload !== null]);

            return false;
        } finally {
            $disk->delete($file);
        }
    }

    /** Record a failure, also from outside (a worker that was killed). */
    public function failed(string $message, bool $rejected = false, bool $upload = false): void
    {
        $fails = (int) ($this->settings->state()['failures'] ?? 0) + 1;
        $this->settings->putState([
            'updating_since' => null,
            'error' => $message,
            'error_rejected' => $rejected,
            'error_at' => now()->toIso8601String(),
        ] + ($upload ? [] : [
            'failures' => $fails,
            'retry_at' => now()->addHours($rejected ? 24 : min(24, 2 ** min($fails - 1, 5)))->toIso8601String(),
        ]));
    }

    public function remove(): void
    {
        DB::statement('TRUNCATE as_ranges, as_names');
        $this->settings->putState(array_fill_keys([
            'published_at', 'loaded_at', 'checked_at', 'source', 'ranges_v4', 'ranges_v6', 'names',
            'error', 'error_rejected', 'error_at', 'retry_at', 'failures',
        ], null));
    }

    /** @param array<string, mixed> $state */
    private function done(array $state): void
    {
        $this->settings->putState($state + [
            'checked_at' => now()->toIso8601String(),
            'updating_since' => null, 'error' => null, 'error_rejected' => null, 'error_at' => null,
            'retry_at' => null, 'failures' => null,
        ]);
    }

    /** When an uploaded file was made, as its gzip header tells; now when it doesn't. */
    private static function gzipDate(string $path): CarbonImmutable
    {
        $head = (string) @file_get_contents($path, false, null, 0, 8);

        return DownloadAsList::date(strlen($head) === 8 && str_starts_with($head, "\x1f\x8b") ? (int) unpack('V', $head, 4)[1] : null);
    }
}
