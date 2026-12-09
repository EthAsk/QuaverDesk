<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One caller's time in a queue. */
class QueueCaller extends Model
{
    use BelongsToTenant;

    public const ANSWERED = 'answered';
    public const OVERFLOW = 'overflow';
    public const ABANDONED = 'abandoned';
    public const CALLBACK_FAILED = 'callback_failed'; // asked to be called back, and we could not reach them

    /** Seconds after its last round that a caller still counts as waiting (rounds are at most this far apart). */
    public const FRESH_SECONDS = 150;

    protected $fillable = ['call_queue_id', 'carrier_sid', 'from', 'joined_at', 'seen_at', 'ringing_until',
        'announced_position', 'announced_at', 'ended_at', 'outcome', 'rung_agents',
        'callback_offered_at', 'callback_requested_at', 'callback_number', 'callback_tries', 'callback_rings', 'callback_next_at',
        'callback_call_id', 'callback_agent_id'];

    protected function casts(): array
    {
        return ['joined_at' => 'datetime', 'seen_at' => 'datetime', 'ringing_until' => 'datetime',
            'announced_at' => 'datetime', 'ended_at' => 'datetime', 'rung_agents' => 'array',
            'callback_offered_at' => 'datetime', 'callback_requested_at' => 'datetime', 'callback_next_at' => 'datetime'];
    }

    public function queue(): BelongsTo
    {
        return $this->belongsTo(CallQueue::class, 'call_queue_id');
    }

    /**
     * Still in the queue. A caller an agent answered stops coming back for
     * rounds, so after its ring time (plus a margin) it no longer counts,
     * even before the call ends and closes it.
     *
     * Someone waiting to be called back keeps their place without being on
     * the line. They stop counting while their call back is being made, and
     * between tries when they didn't answer.
     */
    public function scopeWaiting(Builder $q): Builder
    {
        return $q->whereNull('ended_at')->where(fn (Builder $q) => $q
            ->where(fn (Builder $q) => $q->whereNotNull('callback_requested_at')->whereNull('callback_call_id')
                ->where(fn (Builder $q) => $q->whereNull('callback_next_at')->orWhere('callback_next_at', '<=', now())))
            ->orWhere(fn (Builder $q) => $q->whereNull('callback_requested_at')
                ->where('seen_at', '>=', now()->subSeconds(self::FRESH_SECONDS))
                ->where(fn (Builder $q) => $q->whereNull('ringing_until')->orWhere('ringing_until', '>=', now()->subSeconds(5)))));
    }

    /** Asked to be called back, and not yet reached or given up on. */
    public function scopeCallbacks(Builder $q): Builder
    {
        return $q->whereNull('ended_at')->whereNotNull('callback_requested_at');
    }

    public function wantsCallback(): bool
    {
        return $this->callback_requested_at !== null;
    }

    /** Callers still waiting ahead of this one, plus one. */
    public function position(): int
    {
        return static::query()->where('call_queue_id', $this->call_queue_id)->whereKeyNot($this->id)->waiting()
            ->where(fn ($q) => $q->where('joined_at', '<', $this->joined_at)
                ->orWhere(fn ($q) => $q->where('joined_at', $this->joined_at)->where('id', '<', $this->id)))
            ->count() + 1;
    }

    public function waitedSeconds(): int
    {
        return max(0, (int) $this->joined_at->diffInSeconds(now(), true));
    }

    public function close(string $outcome): void
    {
        $this->forceFill(['ended_at' => now(), 'outcome' => $outcome])->save();
    }
}
