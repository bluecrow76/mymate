<?php

namespace App\Console\Commands;

use App\Actions\AsLookup\UpdateAsList;
use App\Jobs\AsLookup\UpdateAsListJob;
use App\Support\AsLookupSettings;
use Illuminate\Console\Command;

/**
 * Update the local AS list. By hand it downloads now, whatever the settings say. The scheduler runs
 * it hourly with --scheduled, which only queues a download when one is due.
 */
class UpdateAsListCommand extends Command
{
    protected $signature = 'mymate:as-list:update {--scheduled : Only when an automatic update is due}';

    protected $description = 'Download the AS list used for local AS lookups';

    public function handle(AsLookupSettings $settings, UpdateAsList $update): int
    {
        if ($this->option('scheduled')) {
            if ($settings->updateDue()) {
                UpdateAsListJob::start();
            }

            return self::SUCCESS;
        }

        if ($update()) {
            $s = $settings->state();
            $this->info('AS list ready: '.number_format($s['ranges_v4'] + $s['ranges_v6']).' ranges, published '.substr($s['published_at'], 0, 10).'.');

            return self::SUCCESS;
        }
        $this->error($settings->state()['error']);

        return self::FAILURE;
    }
}
