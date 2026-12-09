<?php

namespace App\Teams;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * The few Microsoft Graph calls Teams presence needs, made as the company's
 * own app registration (application permissions, no person signed in):
 * Presence.ReadWrite.All to show someone as busy, Presence.Read.All to see
 * who is in a Teams call, and User.Read.All to find people by email address.
 */
class GraphClient
{
    private const GRAPH = 'https://graph.microsoft.com/v1.0';

    /** Teams keeps what we set for this long unless we renew it, so a crash never leaves someone busy all day. */
    public const BUSY_FOR = 'PT10M';

    public function __construct(private readonly string $tenantId, private readonly string $clientId, private readonly string $secret)
    {
    }

    /** Proves the app registration works and has the permissions presence needs. */
    public function check(): void
    {
        $id = $this->ok($this->http()->get('/users', ['$top' => 1, '$select' => 'id']), 'read users (User.Read.All)')->json('value.0.id');
        if ($id) {
            $this->presences([(string) $id]);
        }
    }

    /** The Microsoft 365 id of whoever has this email address or sign-in name, or null. */
    public function userId(string $email): ?string
    {
        $quoted = str_replace("'", "''", $email);
        $response = $this->ok($this->http()->get('/users', ['$filter' => "mail eq '{$quoted}' or userPrincipalName eq '{$quoted}'", '$select' => 'id', '$top' => 1]), 'read users (User.Read.All)');

        return ($id = $response->json('value.0.id')) ? (string) $id : null;
    }

    /** Shows them as busy, in a call, in Teams. Our own setting only: it never overrides what Teams itself knows. */
    public function setBusy(string $userId): void
    {
        $this->ok($this->http()->post("/users/{$userId}/presence/setPresence", [
            'sessionId' => $this->clientId, 'availability' => 'Busy', 'activity' => 'InACall', 'expirationDuration' => self::BUSY_FOR,
        ]), 'set presence (Presence.ReadWrite.All)');
    }

    public function clear(string $userId): void
    {
        $this->ok($this->http()->post("/users/{$userId}/presence/clearPresence", ['sessionId' => $this->clientId]), 'set presence (Presence.ReadWrite.All)');
    }

    /**
     * @param  list<string>  $userIds
     * @return array<string, array{availability: string, activity: string}> by user id
     */
    public function presences(array $userIds): array
    {
        $out = [];
        foreach (array_chunk($userIds, 500) as $chunk) {
            $rows = $this->ok($this->http()->post('/communications/getPresencesByUserId', ['ids' => $chunk]), 'read presence (Presence.Read.All)')->json('value', []);
            foreach ($rows as $row) {
                $out[(string) $row['id']] = ['availability' => (string) ($row['availability'] ?? ''), 'activity' => (string) ($row['activity'] ?? '')];
            }
        }

        return $out;
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl(self::GRAPH)->withToken($this->token())->acceptJson()->timeout(8)->connectTimeout(4)->withoutRedirecting();
    }

    private function token(): string
    {
        $key = 'teams-graph-token:'.hash('sha256', $this->tenantId.'|'.$this->clientId.'|'.$this->secret);

        return Cache::get($key) ?? tap($this->newToken($ttl), fn (string $token) => Cache::put($key, $token, max(60, $ttl - 120)));
    }

    private function newToken(?int &$ttl): string
    {
        if (! preg_match('/^[0-9a-f-]{36}$/i', $this->tenantId)) {
            throw new TeamsError('The directory (tenant) ID should look like 00000000-0000-0000-0000-000000000000.');
        }
        $response = Http::asForm()->timeout(8)->post("https://login.microsoftonline.com/{$this->tenantId}/oauth2/v2.0/token", [
            'grant_type' => 'client_credentials', 'client_id' => $this->clientId, 'client_secret' => $this->secret,
            'scope' => 'https://graph.microsoft.com/.default',
        ]);
        if (! $response->successful() || ! $response->json('access_token')) {
            throw new TeamsError('Microsoft refused the app registration. Check the directory ID, the application ID and the client secret (and that the secret has not expired).');
        }
        $ttl = (int) $response->json('expires_in', 3600);

        return (string) $response->json('access_token');
    }

    private function ok(Response $response, string $what): Response
    {
        if ($response->successful()) {
            return $response;
        }

        throw new TeamsError(match ($response->status()) {
            401 => 'Microsoft refused the app registration. Check its client secret has not expired.',
            403 => "The app registration isn't allowed to {$what}. Add the application permission and grant admin consent.",
            429 => 'Microsoft says to slow down.',
            default => 'Microsoft answered '.$response->status().': '.substr((string) $response->json('error.message', ''), 0, 150),
        });
    }
}
