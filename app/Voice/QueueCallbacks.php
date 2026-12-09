<?php

namespace App\Voice;

use App\Domain\Calls\DialTarget;
use App\Domain\Licensing\Feature;
use App\Domain\Telephony\Dialplan;
use App\Models\Call;
use App\Models\CallQueue;
use App\Models\QueueCaller;
use App\Models\User;
use App\Support\CallLimits;
use App\Support\DatabaseRoutingDirectory;
use App\Support\LicenceManager;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Call-back from a queue (Pro). A caller who has waited a while is offered a
 * call back: they press 1, hang up and keep their place. When it would have
 * been their turn, one free agent's phones ring; when the agent picks up, the
 * caller's number is dialled for them under the agent's normal calling rules
 * (the same way a call placed over the API works), so nothing is dialled
 * until a person is there to talk.
 *
 * Only the number the caller rang from is called back, and only if it is an
 * ordinary UK landline or mobile number: caller ID can be forged, so a call
 * back must never be a way to make the system dial an expensive number.
 *
 * If the caller doesn't answer they are tried once more a few minutes later;
 * after that, or after EXPIRE_HOURS, the call back is recorded as failed.
 */
class QueueCallbacks
{
    public const MSG_OFFER = 'To keep your place and have us call you back when someone is free, press 1. Otherwise, please stay on the line.';
    public const MSG_CONFIRMED = 'Thank you. We will call you back on %s. Goodbye.';
    public const MSG_AGENT = 'Call back for %s. Calling %s.';

    /** Times the caller's number is dialled before giving up. */
    public const MAX_TRIES = 2;

    /** Times an agent is rung for one call back before giving up (agents who don't pick up). */
    public const MAX_RINGS = 6;

    public const RETRY_MINUTES = 5;
    public const EXPIRE_HOURS = 12;

    /** How long an agent's phones ring (the voice server's limit) plus a margin. */
    public const AGENT_RING_SECONDS = 40;

    public const OFFER_EVERY_SECONDS = 120;

    /** Call backs one queue will hold at once. */
    public const MAX_WAITING = 30;

    /** With no word on how the call went, an agent who stayed on this long is taken to have spoken to the caller. */
    public const TALKED_SECONDS = 45;

    public function __construct(
        private readonly LicenceManager $licences,
        private readonly QueueAgents $agents,
        private readonly QueueStrategy $strategy,
        private readonly VoiceServer $voice,
        private readonly DatabaseRoutingDirectory $directory,
    ) {
    }

    public function enabled(CallQueue $queue): bool
    {
        return (bool) $queue->callback_enabled && $this->licences->allows(Feature::QueueCallback);
    }

    /** The number a caller can be called back on: theirs, if it is an ordinary UK landline or mobile. */
    public static function numberFor(?string $from): ?string
    {
        $number = Dialplan::numberFromCarrierAddress((string) $from);

        // 01, 02, 03 and mobiles. Never 070 personal numbers, 076 pagers (07624 is the Isle of Man), 08 or 09.
        return $number !== null && preg_match('/^\+44(?:[123]\d{8,9}|7(?:[1-57-9]\d{8}|624\d{6}))$/', $number) ? $number : null;
    }

    /** A number read out a digit at a time: 0 7 7 0 0 9 0 0 1 2 3. */
    public static function spoken(string $e164): string
    {
        return implode(' ', str_split('0'.substr($e164, 3)));
    }

    /** Offer this waiting caller a call back now? */
    public function shouldOffer(CallQueue $queue, QueueCaller $caller): bool
    {
        if (! $this->enabled($queue) || $caller->wantsCallback() || $caller->waitedSeconds() < (int) $queue->callback_after_seconds) {
            return false;
        }
        if ($caller->callback_offered_at !== null && $caller->callback_offered_at->gt(now()->subSeconds(self::OFFER_EVERY_SECONDS))) {
            return false;
        }

        return $this->canRequest($queue, $caller);
    }

    /** The caller pressed 1. Their number if they are now waiting for a call back, or null if they can't be. */
    public function request(CallQueue $queue, QueueCaller $caller): ?string
    {
        if (! $this->enabled($queue) || $caller->ended_at !== null || ! $this->canRequest($queue, $caller)) {
            return null;
        }

        $number = self::numberFor($caller->from);
        $caller->forceFill(['callback_requested_at' => now(), 'callback_number' => $number, 'ringing_until' => null, 'rung_agents' => null,
            'callback_next_at' => null, 'callback_call_id' => null, 'callback_agent_id' => null])->save();

        return $number;
    }

    private function canRequest(CallQueue $queue, QueueCaller $caller): bool
    {
        $number = self::numberFor($caller->from);
        if ($number === null) {
            return false;
        }
        $waiting = QueueCaller::query()->where('call_queue_id', $queue->id)->callbacks()->pluck('callback_number');

        return $waiting->count() < self::MAX_WAITING && ! $waiting->contains($number);
    }

    /** Someone who was waiting for a call back rang in again and was answered: there is nothing left to call back about. */
    public static function reached(int $queueId, ?string $from): void
    {
        if (($number = self::numberFor($from)) === null) {
            return;
        }
        foreach (QueueCaller::query()->where('call_queue_id', $queueId)->callbacks()->whereNull('callback_call_id')->where('callback_number', $number)->get() as $caller) {
            $caller->close(QueueCaller::ANSWERED);
        }
    }

    /**
     * Makes the call backs whose turn it is. Runs every half minute, when a
     * call ends, and before each round of a queue's waiting callers, so a
     * call back is made as promptly as a waiting caller would be rung.
     *
     * @return int how many were started
     */
    public function run(?CallQueue $only = null): int
    {
        $pending = QueueCaller::query()->callbacks()->when($only, fn ($q) => $q->where('call_queue_id', $only->id))
            ->orderBy('joined_at')->orderBy('id')->get();
        $started = 0;

        foreach ($pending->groupBy('call_queue_id') as $queueId => $callers) {
            $queue = $only ?? CallQueue::query()->find($queueId);
            if ($queue === null) {
                continue;
            }
            $agents = null;
            $free = null;

            foreach ($callers as $caller) {
                if (! $this->tidy($caller)) {
                    continue;
                }

                $agents ??= $queue->agents()->with('deskPhones')->get();
                $free ??= $this->agents->free($agents);
                if ($caller->position() > $free->count()) {
                    break; // not their turn yet, so nor is it for anyone behind them
                }

                // Agents who may only call colleagues can't make a call back.
                $able = $free->only($agents->reject(fn (User $u) => $u->isInternalOnly() || $u->isSuspended())->modelKeys());
                $agent = $agents->find($this->strategy->pickOne($queue, $caller, $able, $agents));
                if ($agent === null) {
                    // Nobody free can make it: step aside for a minute so the callers behind aren't held up.
                    $caller->forceFill(['callback_next_at' => now()->addMinute()])->save();

                    continue;
                }

                if ($this->start($queue, $caller, $agent)) {
                    $started++;
                }
                $free->forget($agent->id);
            }
        }

        return $started;
    }

    /** Settles a call back's state before its turn is considered. False if it isn't waiting to be made. */
    private function tidy(QueueCaller $caller): bool
    {
        if ($caller->callback_call_id !== null) {
            if ($caller->ringing_until !== null && $caller->ringing_until->lt(now())) {
                $this->agentMissed($caller); // the agent never picked up
            } elseif ($caller->ringing_until === null && $caller->seen_at->lt(now()->subMinutes(CallLimits::maxCallMinutes() + 5))) {
                $this->notReached($caller); // the call's end never arrived
            }
        }
        if ($caller->ended_at === null && $caller->callback_requested_at->lt(now()->subHours(self::EXPIRE_HOURS)) && $caller->callback_call_id === null) {
            $caller->close(QueueCaller::CALLBACK_FAILED);
        }

        return $caller->ended_at === null && $caller->callback_call_id === null
            && ($caller->callback_next_at === null || $caller->callback_next_at->lte(now()));
    }

    /** Rings one agent's phones; their answering is what dials the caller (see VoiceController::queueCallback). */
    private function start(CallQueue $queue, QueueCaller $caller, User $agent): bool
    {
        $phones = collect($this->directory->targetsFor($agent))
            ->map(fn (DialTarget $t) => $t->kind === 'client' ? $t->value : QueueAgents::phoneOf($t))->filter()->values()->all();
        $callId = (string) Str::uuid();

        // Logged first, so the voice server's webhooks can find which company the call belongs to.
        Call::query()->create(['carrier_sid' => $callId, 'user_id' => $agent->id, 'direction' => 'outbound', 'from' => $agent->carrierIdentity(),
            'to' => $caller->callback_number, 'decision' => 'callback', 'status' => 'initiated']);
        $caller->forceFill(['callback_call_id' => $callId, 'callback_agent_id' => $agent->id, 'callback_next_at' => null,
            'ringing_until' => now()->addSeconds(self::AGENT_RING_SECONDS), 'seen_at' => now(), 'callback_rings' => $caller->callback_rings + 1])->save();

        try {
            $this->voice->callUser($phones, $callId, 'Call back '.$queue->name, VoiceUrl::to('webhooks.voice.queue-callback', ['caller' => $caller->id]));
        } catch (RuntimeException) {
            Call::query()->where('carrier_sid', $callId)->update(['status' => 'failed', 'duration_seconds' => 0, 'reason' => 'Call back: the phone system could not ring the agent.']);
            $this->release($caller, now()->addMinute());

            return false;
        }

        return true;
    }

    /** The call back an agent has just answered, if this call is one. */
    public function forCall(?string $callId, int $id): ?QueueCaller
    {
        return $callId === null ? null : QueueCaller::query()->callbacks()->whereKey($id)->where('callback_call_id', $callId)->first();
    }

    /** The agent picked up and the caller's number is about to be dialled. */
    public function dialling(QueueCaller $caller): void
    {
        $caller->forceFill(['ringing_until' => null, 'seen_at' => now(), 'callback_tries' => $caller->callback_tries + 1])->save();
    }

    /** The agent who picked up isn't allowed to make the call (a calling limit, say): someone else is tried. */
    public function agentCouldNot(QueueCaller $caller): void
    {
        $caller->callback_rings >= self::MAX_RINGS ? $caller->close(QueueCaller::CALLBACK_FAILED) : $this->release($caller);
    }

    /** The dial to the caller's number finished, and the voice server said how. */
    public function dialled(string $callId, string $status): void
    {
        $caller = QueueCaller::query()->callbacks()->where('callback_call_id', $callId)->first();
        if ($caller !== null) {
            in_array($status, ['completed', 'answered'], true) ? $caller->close(QueueCaller::ANSWERED) : $this->notReached($caller);
        }
    }

    /**
     * The call ended with no word on how the dial went: the agent hung up
     * first. If they were on it a while they spoke to the caller; otherwise
     * the caller wasn't reached.
     */
    public function callEnded(string $callId, string $dialStatus): void
    {
        $caller = QueueCaller::query()->callbacks()->where('callback_call_id', $callId)->first();
        if ($caller === null) {
            return;
        }
        if ($caller->ringing_until !== null) {
            $this->agentMissed($caller);

            return;
        }

        $talked = $dialStatus === 'completed' || $caller->seen_at->lte(now()->subSeconds(self::TALKED_SECONDS));
        $talked ? $caller->close(QueueCaller::ANSWERED) : $this->notReached($caller);
    }

    private function agentMissed(QueueCaller $caller): void
    {
        Call::query()->where('carrier_sid', $caller->callback_call_id)->whereNull('duration_seconds')
            ->update(['status' => 'no-answer', 'duration_seconds' => 0, 'reason' => 'Call back: the agent did not pick up.']);

        $this->agentCouldNot($caller);
    }

    /** The caller didn't answer: one more try later, then it has failed. */
    private function notReached(QueueCaller $caller): void
    {
        if ($caller->callback_tries >= self::MAX_TRIES) {
            $caller->close(QueueCaller::CALLBACK_FAILED);

            return;
        }

        $caller->rung_agents = null; // any agent may make the next try
        $this->release($caller, now()->addMinutes(self::RETRY_MINUTES));
    }

    /** Back to waiting for a call back, in the same place. */
    private function release(QueueCaller $caller, ?\DateTimeInterface $notBefore = null): void
    {
        $caller->forceFill(['callback_call_id' => null, 'callback_agent_id' => null, 'ringing_until' => null, 'callback_next_at' => $notBefore])->save();
    }
}
