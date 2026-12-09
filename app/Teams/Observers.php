<?php

namespace App\Teams;

use App\Domain\Licensing\Feature;
use App\Jobs\PostToTeams;
use App\Models\Call;
use App\Models\Recording;
use App\Support\LicenceManager;
use App\Tenancy\Tenancy;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/** Posts missed calls and new voicemails to the company's Teams channel, when they have asked for it. */
final class Observers
{
    private const MISSED = ['no-answer', 'busy', 'failed', 'canceled'];

    public static function register(): void
    {
        Call::updated(function (Call $call) {
            $ended = $call->wasChanged('duration_seconds') && $call->getOriginal('duration_seconds') === null;
            if ($ended && $call->leg === null && $call->direction === 'inbound' && in_array($call->status, self::MISSED, true)) {
                self::post($call, 'notify_missed', fn () => new PostToTeams('Missed call', array_filter([
                    'From' => self::who($call->from, $call->caller_name),
                    'To' => (string) $call->to,
                    'When' => self::when($call->created_at),
                ]), self::callBack($call->from)));
            }
        });

        $voicemail = fn (Recording $r) => self::post($r, 'notify_voicemail', fn () => new PostToTeams('New voicemail', array_filter([
            'From' => self::who($r->from, null),
            'For' => (string) ($r->mailbox?->name ?? $r->to),
            'Length' => $r->duration_seconds ? gmdate('i:s', (int) $r->duration_seconds) : null,
            'When' => self::when($r->created_at),
        ]), ['Listen' => route('recordings.show', $r)] + self::callBack($r->from)));

        Recording::created(function (Recording $r) use ($voicemail) {
            if ($r->status === Recording::MESSAGE) {
                $voicemail($r);
            }
        });
        Recording::updated(function (Recording $r) use ($voicemail) {
            if ($r->wasChanged('status') && $r->status === 'stored' && $r->kind === Recording::VOICEMAIL) {
                $voicemail($r);
            }
        });
    }

    private static function post(Model $source, string $option, callable $job): void
    {
        try {
            $tenancy = app(Tenancy::class);
            $send = function () use ($option, $job) {
                $options = app(TeamsSettings::class)->all();
                if ($options['webhook'] !== null && $options[$option] && app(LicenceManager::class)->allows(Feature::Teams)) {
                    dispatch($job());
                }
            };
            // The voice server logs calls with every company in reach: act as the call's own company.
            if ($tenancy->enabled() && ($tenancy->isEverywhere() || $tenancy->id() !== (int) $source->tenant_id)) {
                $tenancy->run($source->tenant, $send);
            } else {
                $send();
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    private static function who(?string $number, ?string $name): string
    {
        $number = filled($number) ? (string) $number : 'Number withheld';

        return filled($name) ? "{$name} ({$number})" : $number;
    }

    private static function when(mixed $at): string
    {
        return $at ? $at->copy()->timezone('Europe/London')->format('j M, H:i') : '';
    }

    /** @return array<string, string> a button that opens the phone ready to dial, for a number that can be rung */
    private static function callBack(?string $number): array
    {
        return preg_match('/^\+?\d{7,15}$/', (string) $number) ? ['Call back' => url('/phone').'?dial='.rawurlencode((string) $number)] : [];
    }
}
