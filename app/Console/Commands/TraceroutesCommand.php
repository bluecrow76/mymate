<?php

namespace App\Console\Commands;

use App\Actions\Traceroutes\DispatchTraceroutes;
use App\Actions\Traceroutes\PruneTraceroutes;
use Illuminate\Console\Command;

/** Queue the stored traceroutes that are due (every minute), or drop the ones past their keep time. */
class TraceroutesCommand extends Command
{
    protected $signature = 'mymate:traceroutes {--prune : Drop traces past their keep time instead}';

    protected $description = 'Queue the stored traceroutes that are due';

    public function handle(DispatchTraceroutes $dispatch, PruneTraceroutes $prune): int
    {
        if ($this->option('prune')) {
            $prune();
        } else {
            $this->info('Queued: '.$dispatch());
        }

        return self::SUCCESS;
    }
}
