<?php

namespace App\Actions\AsLookup;

use App\Services\AsLookup\AsListException;
use App\Support\OutboundHostGuard;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Fetch the AS list to a file. Sends nothing but the request itself. Returns when the list was
 * published (the server's Last-Modified), or false when the server says it hasn't changed since
 * `$since`.
 */
class DownloadAsList
{
    public function __invoke(string $url, string $path, ?CarbonImmutable $since = null): CarbonImmutable|false
    {
        $target = OutboundHostGuard::inspectUrl($url);
        if ($target->isUnresolved()) {
            throw new AsListException('The download address\'s host name couldn\'t be looked up.');
        }
        if (! $target->isSafe()) {
            throw new AsListException('The download address isn\'t allowed.');
        }

        $max = (int) config('mymate.as_lookup.max_download_mb', 200) * 1024 * 1024;
        try {
            $res = Http::timeout((int) config('mymate.as_lookup.download_timeout', 300))->connectTimeout(15)
                ->withHeaders(['User-Agent' => 'my-mate'] + ($since !== null ? ['If-Modified-Since' => $since->utc()->format('D, d M Y H:i:s').' GMT'] : []))
                ->withoutRedirecting()
                ->withOptions($target->pinned() + [
                    'sink' => $path,
                    'progress' => static function (int|float $total, int|float $got) use ($max): void {
                        if ($total > $max || $got > $max) {
                            throw new AsListException('The file is far larger than an AS list should be.', rejected: true);
                        }
                    },
                ])
                ->get($url);
        } catch (Throwable $e) {
            for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
                if ($cause instanceof AsListException) {
                    throw $cause;
                }
            }
            throw new AsListException('The download address didn\'t answer.');
        }

        if ($res->status() === 304 && $since !== null) {
            return false;
        }
        if ($res->redirect()) {
            throw new AsListException('The download address sends the request somewhere else. Enter the final address.');
        }
        if ($res->status() !== 200) {
            throw new AsListException("The download address answered with an error ({$res->status()}).");
        }

        return self::date($res->header('Last-Modified'));
    }

    /** A date from outside: one that's missing, nonsense or in the future becomes now. */
    public static function date(string|int|null $value): CarbonImmutable
    {
        $now = CarbonImmutable::now();
        $at = match (true) {
            is_int($value) => $value > 0 ? $value : false,
            default => $value ? strtotime($value) : false,
        };

        return $at === false || $at > $now->getTimestamp() ? $now : CarbonImmutable::createFromTimestamp($at);
    }
}
