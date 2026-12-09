<?php

namespace App\Teams;

use App\Models\Setting;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/**
 * The company's Microsoft Teams connection: an app registration in their own
 * Microsoft 365 (for presence) and a Teams workflow address (for posting
 * missed calls and voicemails). The client secret and the workflow address
 * are stored encrypted and never shown again.
 */
class TeamsSettings
{
    public const DEFAULTS = ['tenant_id' => null, 'client_id' => null, 'show_busy' => true, 'skip_in_meeting' => false,
        'notify_missed' => true, 'notify_voicemail' => true];

    /** Where a Teams workflow address may be: Microsoft's own hosts only, so it can never point inside our network. */
    private const WEBHOOK_HOSTS = ['.logic.azure.com', '.powerplatform.com', '.webhook.office.com'];

    /** @return array{tenant_id: ?string, client_id: ?string, secret: ?string, webhook: ?string, show_busy: bool, skip_in_meeting: bool, notify_missed: bool, notify_voicemail: bool} */
    public function all(): array
    {
        $out = array_replace(self::DEFAULTS, ['secret' => null, 'webhook' => null], Setting::get('teams', []) ?: []);
        foreach (['secret', 'webhook'] as $key) {
            try {
                $out[$key] = $out[$key] ? Crypt::decryptString($out[$key]) : null;
            } catch (DecryptException) {
                $out[$key] = null;
            }
        }

        return $out;
    }

    /** Presence can be used: the app registration is filled in. */
    public function connected(): bool
    {
        $a = $this->all();

        return $a['tenant_id'] && $a['client_id'] && $a['secret'];
    }

    public function client(): ?GraphClient
    {
        $a = $this->all();

        return $this->connected() ? new GraphClient($a['tenant_id'], $a['client_id'], $a['secret']) : null;
    }

    /** Blank secret or workflow address keeps the stored one. */
    public function save(array $options, ?string $secret, ?string $webhook): void
    {
        $current = Setting::get('teams', []) ?: [];
        $options['secret'] = $secret ? Crypt::encryptString($secret) : ($current['secret'] ?? null);
        $options['webhook'] = $webhook ? Crypt::encryptString($webhook) : ($current['webhook'] ?? null);
        Setting::put('teams', array_replace(self::DEFAULTS, $options));
    }

    public function forget(string $what): void
    {
        $current = Setting::get('teams', []) ?: [];
        unset($current[$what]);
        Setting::put('teams', $current);
    }

    public static function webhookAllowed(string $url): bool
    {
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));

        return $parts !== false && strtolower($parts['scheme'] ?? '') === 'https' && ! isset($parts['user']) && ! isset($parts['pass'])
            && (! isset($parts['port']) || (int) $parts['port'] === 443)
            && collect(self::WEBHOOK_HOSTS)->contains(fn (string $suffix) => str_ends_with($host, $suffix));
    }
}
