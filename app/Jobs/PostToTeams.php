<?php

namespace App\Jobs;

use App\Domain\Licensing\Feature;
use App\Support\LicenceManager;
use App\Teams\TeamsSettings;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;

/**
 * Posts a card to the company's Teams channel or chat, through the Teams
 * workflow ("When a Teams webhook request is received") whose address they
 * gave us. Tried three times, then dropped: a missed-call note isn't worth
 * more than that.
 */
class PostToTeams implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 60;

    /**
     * @param  array<string, string>  $facts  label => value
     * @param  array<string, string>  $links  button text => address
     */
    public function __construct(public readonly string $title, public readonly array $facts, public readonly array $links = [])
    {
    }

    public function handle(TeamsSettings $settings, LicenceManager $licences): void
    {
        $url = $settings->all()['webhook'];
        if ($url === null || ! $licences->allows(Feature::Teams) || ! TeamsSettings::webhookAllowed($url)) {
            return;
        }

        Http::timeout(10)->withoutRedirecting()->asJson()->post($url, self::card($this->title, $this->facts, $this->links))->throw();
    }

    /** @return array<string, mixed> an Adaptive Card, wrapped the way Teams workflows expect */
    public static function card(string $title, array $facts, array $links): array
    {
        return ['type' => 'message', 'attachments' => [[
            'contentType' => 'application/vnd.microsoft.card.adaptive',
            'content' => [
                '$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json', 'type' => 'AdaptiveCard', 'version' => '1.4',
                'body' => [
                    ['type' => 'TextBlock', 'text' => $title, 'weight' => 'Bolder', 'size' => 'Medium', 'wrap' => true],
                    ['type' => 'FactSet', 'facts' => collect($facts)->map(fn ($value, $label) => ['title' => (string) $label, 'value' => (string) $value])->values()->all()],
                ],
                'actions' => collect($links)->map(fn ($to, $text) => ['type' => 'Action.OpenUrl', 'title' => (string) $text, 'url' => (string) $to])->values()->all(),
            ],
        ]]];
    }
}
