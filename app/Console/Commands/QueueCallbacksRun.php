<?php

namespace App\Console\Commands;

use App\Tenancy\Tenancy;
use App\Voice\QueueCallbacks;
use Illuminate\Console\Command;

/**
 * Makes the queue call backs whose turn has come (see QueueCallbacks). Calls
 * ending and queues' own rounds do this too; this catches the quiet moments
 * in between, tries again after a caller didn't answer, and gives up on call
 * backs that have waited too long.
 */
class QueueCallbacksRun extends Command
{
    protected $signature = 'queues:callbacks';

    protected $description = 'Call back the queue callers whose turn it is';

    public function handle(Tenancy $tenancy): int
    {
        $started = 0;
        $tenancy->each(function () use (&$started) {
            $started += app(QueueCallbacks::class)->run();
        });

        $this->info("Started {$started} call back(s).");

        return self::SUCCESS;
    }
}
