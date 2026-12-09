<?php

namespace App\Voice;

use App\Domain\Calls\DialTarget;
use App\Models\QueueCaller;
use App\Models\User;
use App\Support\DatabaseRoutingDirectory;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/** Which of a queue's agents can take a call now. */
class QueueAgents
{
    public function __construct(
        private readonly DatabaseRoutingDirectory $directory,
        private readonly VoiceServer $voice,
    ) {
    }

    /**
     * Each free agent's phones. An agent with a phone on a call (or ringing)
     * is busy, and so is one being rung to call someone back or in a Teams
     * meeting (where the company connected Teams); if the voice
     * server can't say, everyone counts as free.
     *
     * @param  Collection<int, User>  $agents
     * @return Collection<int, list<DialTarget>> keyed by user id
     */
    public function free(Collection $agents): Collection
    {
        try {
            $busy = array_flip($this->voice->busyPhones());
        } catch (RuntimeException $e) {
            Log::warning('Could not tell which phones are busy; ringing every agent in the queue.', ['error' => $e->getMessage()]);
            $busy = [];
        }
        $callingBack = array_flip(QueueCaller::query()->callbacks()->whereNotNull('callback_call_id')->pluck('callback_agent_id')->all());

        $teams = app(\App\Teams\TeamsPresence::class);

        return $agents->reject(fn (User $u) => isset($callingBack[$u->id]) || $teams->inMeeting($u))
            ->mapWithKeys(fn (User $u) => [$u->id => $this->directory->targetsFor($u)])
            ->filter(fn (array $targets) => $targets !== [] && ! array_filter($targets, fn (DialTarget $t) => isset($busy[self::phoneOf($t)])));
    }

    /** The SIP username a dial target rings: user-12, or a desk phone's u12-ab12cd. */
    public static function phoneOf(DialTarget $t): string
    {
        return $t->kind === 'sip' && preg_match('/^sips?:([^@]+)@/', $t->value, $m) ? $m[1] : $t->value;
    }
}
