<?php

namespace App\Console\Commands;

use App\Teams\TeamsPresence;
use App\Tenancy\Tenancy;
use Illuminate\Console\Command;

/** Keeps Teams presence and the phone system in step, for companies that connected Teams (see TeamsPresence). */
class TeamsPresenceSync extends Command
{
    protected $signature = 'teams:presence';

    protected $description = 'Show people on a call as busy in Teams, and note who is in a Teams meeting';

    public function handle(Tenancy $tenancy): int
    {
        $tenancy->each(function () {
            $result = app(TeamsPresence::class)->sync();
            if ($result !== null && $this->output->isVerbose()) {
                $this->line(json_encode($result));
            }
        });

        return self::SUCCESS;
    }
}
