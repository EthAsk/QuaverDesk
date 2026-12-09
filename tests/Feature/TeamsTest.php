<?php

namespace Tests\Feature;

use App\Domain\Licensing\Plan;
use App\Jobs\PostToTeams;
use App\Models\Call;
use App\Models\CallQueue;
use App\Models\PhoneNumber;
use App\Models\Setting;
use App\Models\User;
use App\Teams\TeamsPresence;
use App\Teams\TeamsSettings;
use App\Voice\FreeSwitch\FreeSwitchServer;
use App\Voice\VoiceServer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Microsoft Teams: presence both ways, and missed calls and voicemails posted to a channel (Pro). */
class TeamsTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT = '11111111-1111-4111-8111-111111111111';
    private const CLIENT = '22222222-2222-4222-8222-222222222222';
    private const HOOK = 'https://prod-12.westeurope.logic.azure.com:443/workflows/abc/triggers/manual/paths/invoke?sig=s3cret';

    private User $owner;
    private User $ann;
    private User $ben;
    private object $voice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->usePlan(Plan::Pro);
        $this->owner = User::factory()->owner()->withTwoFactor()->create(['name' => 'Alex Owner', 'email' => 'alex@example.test']);
        $this->acknowledgeTerms($this->owner);
        $this->ann = User::factory()->create(['name' => 'Ann Agent', 'email' => 'ann@example.test']);
        $this->ben = User::factory()->create(['name' => 'Ben Agent', 'email' => 'ben@example.test']);

        $this->voice = new class(config('voip.freeswitch')) extends FreeSwitchServer
        {
            public array $busy = [];

            public function busyPhones(): array
            {
                return $this->busy;
            }
        };
        $this->app->instance(VoiceServer::class, $this->voice);
    }

    private function connect(array $options = [], ?string $webhook = null): void
    {
        app(TeamsSettings::class)->save($options + ['tenant_id' => self::TENANT, 'client_id' => self::CLIENT], 'graph-secret', $webhook);
    }

    /** Microsoft knows Ann and Ben; $presence is what Teams says about each of them. */
    private function fakeGraph(array $presence = []): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => Http::response(['access_token' => 'tok', 'expires_in' => 3600]),
            'graph.microsoft.com/v1.0/users?*' => function (Request $r) {
                $id = match (true) {
                    str_contains(urldecode($r->url()), 'ann@example.test') => 'aaaaaaaa-0000-4000-8000-000000000001',
                    str_contains(urldecode($r->url()), 'ben@example.test') => 'bbbbbbbb-0000-4000-8000-000000000002',
                    str_contains($r->url(), 'top=1') && ! str_contains($r->url(), 'filter') => 'aaaaaaaa-0000-4000-8000-000000000001',
                    default => null,
                };

                return Http::response(['value' => $id ? [['id' => $id]] : []]);
            },
            'graph.microsoft.com/v1.0/communications/getPresencesByUserId' => fn (Request $r) => Http::response(['value' => collect($r['ids'])
                ->map(fn ($id) => ['id' => $id] + ($presence[$id] ?? ['availability' => 'Available', 'activity' => 'Available']))->all()]),
            'graph.microsoft.com/v1.0/users/*/presence/*' => Http::response([], 200),
            'prod-12.westeurope.logic.azure.com/*' => Http::response('', 202),
        ]);
    }

    private function sent(string $needle): int
    {
        return collect(Http::recorded())->filter(fn ($pair) => str_contains($pair[0]->url(), $needle))->count();
    }

    public function test_only_pro_has_it_and_secrets_are_stored_encrypted_and_never_shown(): void
    {
        $this->actingAs($this->owner)->put(route('admin.teams.update'), ['tenant_id' => self::TENANT, 'client_id' => self::CLIENT, 'secret' => 'graph-secret',
            'webhook' => self::HOOK, 'show_busy' => 1])->assertSessionHasNoErrors();

        $raw = json_encode(Setting::get('teams'));
        $this->assertStringNotContainsString('graph-secret', $raw);
        $this->assertStringNotContainsString('s3cret', $raw);
        $this->assertSame('graph-secret', app(TeamsSettings::class)->all()['secret']);
        $this->actingAs($this->owner)->get(route('admin.teams'))->assertOk()->assertDontSee('graph-secret')->assertDontSee('s3cret')->assertSee('Saved');

        // A blank secret keeps the saved one.
        $this->actingAs($this->owner)->put(route('admin.teams.update'), ['tenant_id' => self::TENANT, 'client_id' => self::CLIENT]);
        $this->assertSame([self::HOOK, 'graph-secret'], [app(TeamsSettings::class)->all()['webhook'], app(TeamsSettings::class)->all()['secret']]);

        $this->usePlan(Plan::Plus);
        $this->actingAs($this->owner)->get(route('admin.teams'))->assertRedirect();
    }

    public function test_the_workflow_address_must_be_a_microsoft_one(): void
    {
        foreach (['http://prod-12.westeurope.logic.azure.com/x', 'https://example.test/hook', 'https://logic.azure.com.evil.test/x', 'https://10.0.0.5/x',
            'https://user:pw@prod-12.westeurope.logic.azure.com/x', 'https://prod-12.westeurope.logic.azure.com:8443/x'] as $bad) {
            $this->actingAs($this->owner)->put(route('admin.teams.update'), ['webhook' => $bad])->assertSessionHasErrors('webhook');
        }
        $this->assertTrue(TeamsSettings::webhookAllowed('https://abc.environment.api.powerplatform.com:443/powerautomate/automations/direct/workflows/x'));
    }

    public function test_someone_on_a_call_shows_busy_in_teams_and_is_cleared_when_it_ends(): void
    {
        $this->connect();
        $this->fakeGraph();

        $this->voice->busy = ["user-{$this->ann->id}"];
        $this->assertSame(['set' => 1, 'cleared' => 0, 'in_meeting' => 0], app(TeamsPresence::class)->sync());
        $this->assertSame('aaaaaaaa-0000-4000-8000-000000000001', $this->ann->refresh()->teams_user_id);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/users/aaaaaaaa-0000-4000-8000-000000000001/presence/setPresence')
            && $r['availability'] === 'Busy' && $r['activity'] === 'InACall' && $r['sessionId'] === self::CLIENT && $r['expirationDuration'] === 'PT10M');

        // Still on the call: nothing more is sent until it needs renewing.
        app(TeamsPresence::class)->sync();
        $this->assertSame(1, $this->sent('setPresence'));
        $this->travel(6)->minutes();
        app(TeamsPresence::class)->sync();
        $this->assertSame(2, $this->sent('setPresence'));

        $this->voice->busy = [];
        $this->assertSame(1, app(TeamsPresence::class)->sync()['cleared']);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/users/aaaaaaaa-0000-4000-8000-000000000001/presence/clearPresence'));
        $this->assertSame(0, app(TeamsPresence::class)->sync()['cleared']);
    }

    public function test_people_are_looked_up_by_email_once_and_someone_microsoft_does_not_know_is_left_alone(): void
    {
        $this->connect();
        $this->fakeGraph();
        $this->voice->busy = ["user-{$this->owner->id}"]; // alex@ isn't in Microsoft 365

        app(TeamsPresence::class)->sync();
        app(TeamsPresence::class)->sync();
        $this->assertNull($this->owner->refresh()->teams_user_id);
        $this->assertSame(0, $this->sent('setPresence'));
        $this->assertSame(3, $this->sent('/users?')); // one look-up each, not one every sync
    }

    public function test_queues_and_ring_groups_pass_by_someone_in_a_teams_meeting_when_asked(): void
    {
        $queue = CallQueue::create(['name' => 'Support', 'ring_seconds' => 15, 'max_wait_seconds' => 300]);
        $queue->members()->attach([$this->ann->id, $this->ben->id]);
        $round = fn (int $n) => $this->voicePost("/webhooks/voice/queue?queue=queue:{$queue->id}&hop=0", ['session_id' => self::callId($n), 'Caller-Caller-ID-Number' => '+447700900123'])->getContent();
        $this->fakeGraph(['aaaaaaaa-0000-4000-8000-000000000001' => ['availability' => 'Busy', 'activity' => 'InAConferenceCall']]);

        // Connected, but not asked to: everyone rings.
        $this->connect(['skip_in_meeting' => false]);
        app(TeamsPresence::class)->sync();
        $this->assertStringContainsString("user/user-{$this->ann->id}@voice.test", $round(1));

        $this->connect(['skip_in_meeting' => true]);
        $this->assertSame(1, app(TeamsPresence::class)->sync()['in_meeting']);
        \App\Models\QueueCaller::query()->delete();
        $xml = $round(2);
        $this->assertStringNotContainsString("user/user-{$this->ann->id}@", $xml);
        $this->assertStringContainsString("user/user-{$this->ben->id}@voice.test", $xml);

        // A call straight to them still rings.
        PhoneNumber::create(['e164' => '+442079460000', 'destination' => "user:{$this->ann->id}"]);
        $xml = $this->voicePost('/webhooks/voice/inbound', ['session_id' => self::callId(3), 'Caller-Caller-ID-Number' => '+447700900123', 'Caller-Destination-Number' => '+442079460000'])->getContent();
        $this->assertStringContainsString("user/user-{$this->ann->id}@voice.test", $xml);
    }

    public function test_our_own_busy_is_not_mistaken_for_a_teams_meeting_and_a_failure_never_blocks_calls(): void
    {
        $this->connect(['skip_in_meeting' => true]);
        $this->fakeGraph(['aaaaaaaa-0000-4000-8000-000000000001' => ['availability' => 'Busy', 'activity' => 'InACall']]);

        // Ann is on a phone call here, which is why Teams says she is in a call.
        $this->voice->busy = ["user-{$this->ann->id}"];
        $this->assertSame(0, app(TeamsPresence::class)->sync()['in_meeting']);
        // The moment it ends, Teams may still say so.
        $this->voice->busy = [];
        $this->assertSame(0, app(TeamsPresence::class)->sync()['in_meeting']);
        // After that it is a real Teams call.
        $this->assertSame(1, app(TeamsPresence::class)->sync()['in_meeting']);
        $this->assertTrue(app(TeamsPresence::class)->inMeeting($this->ann));

        // Microsoft is down: nobody counts as in a meeting.
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['*' => Http::response([], 500)]);
        \Illuminate\Support\Facades\Cache::flush();
        $this->connect(['skip_in_meeting' => true]);
        $this->assertSame(['set' => 0, 'cleared' => 0, 'in_meeting' => 0], app(TeamsPresence::class)->sync());
        $this->assertFalse(app(TeamsPresence::class)->inMeeting($this->ann));
    }

    public function test_nothing_is_sent_when_teams_is_not_connected_or_the_plan_lacks_it(): void
    {
        Http::fake();
        $this->voice->busy = ["user-{$this->ann->id}"];
        $this->assertNull(app(TeamsPresence::class)->sync());
        $this->artisan('teams:presence')->assertSuccessful();

        $this->connect();
        $this->usePlan(Plan::Plus);
        $this->assertNull(app(TeamsPresence::class)->sync());
        Http::assertNothingSent();
    }

    public function test_the_connection_test_reports_what_is_wrong(): void
    {
        $this->actingAs($this->owner)->post(route('admin.teams.test'))->assertSessionHasErrors('test');

        $this->connect();
        $this->fakeGraph();
        $this->actingAs($this->owner)->post(route('admin.teams.test'))->assertSessionHas('status');

        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['login.microsoftonline.com/*' => Http::response(['access_token' => 'tok2', 'expires_in' => 3600]), 'graph.microsoft.com/*' => Http::response(['error' => ['message' => 'no']], 403)]);
        \Illuminate\Support\Facades\Cache::flush();
        $this->actingAs($this->owner)->post(route('admin.teams.test'))->assertSessionHasErrors(['test' => "The app registration isn't allowed to read users (User.Read.All). Add the application permission and grant admin consent."]);
    }

    public function test_missed_calls_are_posted_to_the_channel_with_a_call_back_button(): void
    {
        $this->connect([], self::HOOK);
        $this->fakeGraph();

        $call = Call::create(['carrier_sid' => self::callId(1), 'direction' => 'inbound', 'from' => '+447700900123', 'to' => '+442079460000', 'status' => 'ringing', 'caller_name' => 'Sam Taylor']);
        $call->forceFill(['status' => 'no-answer', 'duration_seconds' => 0])->save();

        Http::assertSent(function (Request $r) {
            $card = $r['attachments'][0]['content'] ?? null;

            return str_starts_with($r->url(), 'https://prod-12.westeurope.logic.azure.com') && $card['body'][0]['text'] === 'Missed call'
                && $card['body'][1]['facts'][0] === ['title' => 'From', 'value' => 'Sam Taylor (+447700900123)']
                && $card['actions'][0]['title'] === 'Call back' && str_ends_with($card['actions'][0]['url'], '/phone?dial=%2B447700900123');
        });

        // Answered calls, outgoing calls and transfer legs are not missed calls.
        $before = $this->sent('logic.azure.com');
        Call::create(['carrier_sid' => self::callId(2), 'direction' => 'inbound', 'from' => '+447700900123', 'to' => '+442079460000', 'status' => 'ringing'])->forceFill(['status' => 'completed', 'duration_seconds' => 30])->save();
        Call::create(['carrier_sid' => self::callId(3), 'direction' => 'outbound', 'from' => 'user-1', 'to' => '+447700900123', 'status' => 'initiated'])->forceFill(['status' => 'no-answer', 'duration_seconds' => 0])->save();
        $this->assertSame($before, $this->sent('logic.azure.com'));
    }

    public function test_posting_is_off_without_an_address_or_when_unticked(): void
    {
        Bus::fake([PostToTeams::class]);
        $miss = fn (int $n) => Call::create(['carrier_sid' => self::callId($n), 'direction' => 'inbound', 'from' => '+447700900123', 'to' => '+442079460000', 'status' => 'ringing'])
            ->forceFill(['status' => 'no-answer', 'duration_seconds' => 0])->save();

        $this->connect();
        $miss(1);
        $this->connect(['notify_missed' => false], self::HOOK);
        $miss(2);
        Bus::assertNotDispatched(PostToTeams::class);

        $this->connect(['notify_missed' => true]);
        $miss(3);
        Bus::assertDispatched(PostToTeams::class, 1);
    }

    public function test_an_admin_can_post_a_test_card_and_remove_what_was_saved(): void
    {
        $this->connect([], self::HOOK);
        $this->fakeGraph();

        $this->actingAs($this->owner)->post(route('admin.teams.test-post'))->assertSessionHas('status');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'logic.azure.com') && $r['attachments'][0]['content']['body'][0]['text'] === 'QuaverDesk is connected');

        $this->actingAs($this->owner)->delete(route('admin.teams.forget'), ['what' => 'webhook']);
        $this->actingAs($this->owner)->delete(route('admin.teams.forget'), ['what' => 'secret']);
        $all = app(TeamsSettings::class)->all();
        $this->assertSame([null, null, self::TENANT], [$all['webhook'], $all['secret'], $all['tenant_id']]);
    }
}
