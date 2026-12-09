<?php

namespace App\Teams;

use App\Domain\Licensing\Feature;
use App\Models\User;
use App\Support\LicenceManager;
use App\Tenancy\Tenancy;
use App\Voice\VoiceServer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Keeps Microsoft Teams and the phone system in step (Pro), a few times a minute:
 *
 *  - someone on a phone call here shows as busy, in a call, in Teams, and goes
 *    back to what Teams had as soon as the call ends;
 *  - if the company asks, someone in a Teams call or meeting, presenting, or on
 *    do not disturb in Teams is passed by when queues and ring groups ring
 *    (calls made straight to them still ring).
 *
 * People are matched by email address. What we set is our own entry in Teams'
 * presence, which expires by itself, so a crash never leaves anyone busy.
 */
class TeamsPresence
{
    /** Teams activities that mean "don't put a queue call through to them". */
    private const IN_MEETING = ['InACall', 'InAConferenceCall', 'Presenting'];

    /** Seconds after which a busy entry is set again, well inside GraphClient::BUSY_FOR. */
    private const RENEW_SECONDS = 300;

    public function __construct(
        private readonly TeamsSettings $settings,
        private readonly LicenceManager $licences,
        private readonly VoiceServer $voice,
        private readonly Tenancy $tenancy,
    ) {
    }

    /** In a Teams call or meeting right now (as of the last sync), where the company wants that respected. */
    public function inMeeting(User $user): bool
    {
        return in_array($user->id, Cache::get($this->key('in-meeting'), []), true);
    }

    /** @return array{set: int, cleared: int, in_meeting: int}|null null when Teams isn't connected */
    public function sync(): ?array
    {
        $options = $this->settings->all();
        $client = $this->licences->allows(Feature::Teams) ? $this->settings->client() : null;
        /** @var array<int, int> $ours user id => when we last set them busy */
        $ours = Cache::get($this->key('busy'), []);

        if ($client === null) {
            Cache::forget($this->key('busy'));
            Cache::forget($this->key('in-meeting'));

            return null;
        }

        try {
            $busy = $options['show_busy'] ? $this->usersOnACall() : [];
            $people = $this->people($client);
            $now = now()->getTimestamp();
            $set = $cleared = 0;
            $justCleared = [];

            foreach ($busy as $userId) {
                if (isset($people[$userId]) && ($ours[$userId] ?? 0) < $now - self::RENEW_SECONDS) {
                    $client->setBusy($people[$userId]);
                    $ours[$userId] = $now;
                    $set++;
                }
            }
            foreach (array_diff(array_keys($ours), $busy) as $userId) {
                if (isset($people[$userId])) {
                    $client->clear($people[$userId]);
                }
                unset($ours[$userId]);
                $justCleared[] = $userId;
                $cleared++;
            }
            Cache::put($this->key('busy'), $ours, now()->addHour());

            $inMeeting = [];
            if ($options['skip_in_meeting'] && $people !== []) {
                $byTeamsId = array_flip($people);
                foreach ($client->presences(array_values($people)) as $teamsId => $p) {
                    $userId = $byTeamsId[$teamsId] ?? null;
                    // Our own "in a call" isn't a Teams meeting, and takes a moment to fade after we clear it.
                    if ($userId === null || isset($ours[$userId]) || in_array($userId, $justCleared, true)) {
                        continue;
                    }
                    if (in_array($p['activity'], self::IN_MEETING, true) || $p['availability'] === 'DoNotDisturb') {
                        $inMeeting[] = $userId;
                    }
                }
            }
            Cache::put($this->key('in-meeting'), $inMeeting, now()->addSeconds(90));

            return ['set' => $set, 'cleared' => $cleared, 'in_meeting' => count($inMeeting)];
        } catch (Throwable $e) {
            // Never let Teams get in the way of calls: with no fresh answer, nobody counts as in a meeting.
            Log::warning('Teams presence could not be updated.', ['error' => $e->getMessage()]);
            Cache::forget($this->key('in-meeting'));

            return ['set' => 0, 'cleared' => 0, 'in_meeting' => 0];
        }
    }

    /** @return list<int> ids of this company's people with a phone on a call */
    private function usersOnACall(): array
    {
        $ids = [];
        foreach ($this->voice->busyPhones() as $phone) {
            if (preg_match('/^(?:user-|u)(\d{1,9})(?:-[a-f0-9]{6})?$/', $phone, $m)) {
                $ids[(int) $m[1]] = true;
            }
        }

        return $ids === [] ? [] : User::query()->whereIn('id', array_keys($ids))->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Everyone's Microsoft 365 id, found once from their email address. Someone Microsoft doesn't know is
     * asked about again a day later (they may be added, or their address may change).
     *
     * @return array<int, string> user id => Microsoft 365 id
     */
    private function people(GraphClient $client): array
    {
        $out = [];
        $lookups = 0;
        foreach (User::query()->whereNull('suspended_at')->get(['id', 'email', 'teams_user_id']) as $user) {
            if ($user->teams_user_id === null && $lookups < 20 && filled($user->email) && Cache::add($this->key('lookup:'.$user->id), true, now()->addDay())) {
                $lookups++;
                if (($found = $client->userId($user->email)) !== null) {
                    $user->forceFill(['teams_user_id' => $found])->save();
                }
            }
            if ($user->teams_user_id !== null) {
                $out[(int) $user->id] = $user->teams_user_id;
            }
        }

        return $out;
    }

    private function key(string $what): string
    {
        return 'teams:'.($this->tenancy->id() ?? 0).':'.$what;
    }
}
