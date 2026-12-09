<?php

namespace Tests\Feature;

use App\Domain\Licensing\Plan;
use App\Models\Call;
use App\Models\CallQueue;
use App\Models\QueueCaller;
use App\Models\SipTrunk;
use App\Models\User;
use App\Support\Reports;
use App\Support\Wallboard;
use App\Voice\FreeSwitch\FreeSwitchServer;
use App\Voice\QueueCallbacks;
use App\Voice\VoiceServer;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Call-back from a queue: the caller hangs up, keeps their place, and an agent rings them when it's their turn. */
class QueueCallbackTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private User $ann;
    private User $ben;
    private CallQueue $queue;
    private object $voice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->usePlan(Plan::Pro);
        $this->owner = User::factory()->owner()->withTwoFactor()->create(['name' => 'Alex Owner']);
        $this->acknowledgeTerms($this->owner);
        $this->ann = User::factory()->create(['name' => 'Ann Agent']);
        $this->ben = User::factory()->create(['name' => 'Ben Agent']);
        config(['voip.caller_id' => '+442079460000']);
        SipTrunk::create(['name' => 'HQ', 'provider' => 'other', 'inbound_ips' => [['ip' => '203.0.113.10', 'prefix' => 32]], 'origination_uris' => ['sip:sbc.example.net'], 'status' => 'active'])
            ->forceFill(['default_outbound' => true])->save();

        $this->voice = new class(config('voip.freeswitch')) extends FreeSwitchServer
        {
            public array $busy = [];

            public array $rung = [];

            public bool $fail = false;

            public function busyPhones(): array
            {
                return $this->busy;
            }

            public function callUser(array $sipUsernames, string $callId, string $label, string $url): void
            {
                if ($this->fail) {
                    throw new \RuntimeException('down');
                }
                $this->rung[] = compact('sipUsernames', 'callId', 'label', 'url');
            }
        };
        $this->app->instance(VoiceServer::class, $this->voice);

        $this->queue = CallQueue::create(['name' => 'Support', 'ring_seconds' => 15, 'max_wait_seconds' => 600, 'callback_enabled' => true, 'callback_after_seconds' => 60]);
        $this->queue->members()->attach([$this->ann->id, $this->ben->id]);
        $this->everyoneBusy();
    }

    private function everyoneBusy(): void
    {
        $this->voice->busy = ["user-{$this->ann->id}", "user-{$this->ben->id}"];
    }

    private function round(int $call, string $from = '+447700900123', array $extra = []): string
    {
        return $this->voicePost("/webhooks/voice/queue?queue=queue:{$this->queue->id}&hop=0", ['session_id' => self::callId($call), 'Caller-Caller-ID-Number' => $from] + $extra)
            ->assertOk()->getContent();
    }

    private function press(int $call, ?string $digit, string $from = '+447700900123'): string
    {
        return $this->voicePost("/webhooks/voice/queue-callback-choice?queue=queue:{$this->queue->id}:1&hop=0",
            ['session_id' => self::callId($call), 'Caller-Caller-ID-Number' => $from] + ($digit === null ? [] : ['digits' => $digit]))->assertOk()->getContent();
    }

    /** A caller who has waited, heard the offer and pressed 1. */
    private function waitingForCallback(int $call = 1, string $from = '+447700900123'): QueueCaller
    {
        $this->round($call, $from);
        QueueCaller::query()->where('carrier_sid', self::callId($call))->update(['joined_at' => now()->subMinutes(2)]);
        $this->assertStringContainsString('press 1', $this->round($call, $from));
        $this->press($call, '1', $from);
        $this->voicePost('/webhooks/voice/queue', ['session_id' => self::callId($call), 'exiting' => 'true'])->assertNoContent();

        return QueueCaller::query()->where('carrier_sid', self::callId($call))->sole();
    }

    private function agentAnswers(QueueCaller $caller, array $extra = []): string
    {
        $ring = end($this->voice->rung);

        return $this->voicePost('/webhooks/voice/queue-callback?caller='.$caller->id, ['session_id' => $ring['callId']] + $extra)->assertOk()->getContent();
    }

    public function test_the_offer_comes_after_the_wait_and_only_now_and_then(): void
    {
        $xml = $this->round(1);
        $this->assertStringNotContainsString('press 1', $xml); // not yet: they have only just joined

        QueueCaller::query()->update(['joined_at' => now()->subSeconds(61)]);
        $xml = $this->round(1);
        $this->assertStringContainsString('To keep your place and have us call you back when someone is free, press 1.', $xml);
        $this->assertStringContainsString('queue-callback-choice?queue=queue%3A'.$this->queue->id.'%3A1', $xml);

        // Having just heard it, they hold again; it comes round again later.
        $this->assertStringNotContainsString('press 1', $this->round(1));
        QueueCaller::query()->update(['callback_offered_at' => now()->subSeconds(QueueCallbacks::OFFER_EVERY_SECONDS + 1)]);
        $this->assertStringContainsString('press 1', $this->round(1));
    }

    public function test_pressing_1_keeps_their_place_and_hanging_up_does_not_abandon(): void
    {
        $this->round(1);
        QueueCaller::query()->update(['joined_at' => now()->subMinutes(2)]);
        $this->round(1);

        $xml = $this->press(1, '1');
        $this->assertStringContainsString('We will call you back on 0 7 7 0 0 9 0 0 1 2 3. Goodbye.', $xml);
        $this->assertStringContainsString('<hangup/>', $xml);

        $this->voicePost('/webhooks/voice/queue', ['session_id' => self::callId(1), 'exiting' => 'true'])->assertNoContent();
        $caller = QueueCaller::query()->sole();
        $this->assertNull($caller->ended_at);
        $this->assertSame('+447700900123', $caller->callback_number);

        // They still count ahead of someone who joins after them.
        $this->assertStringContainsString('You are number 2 in the queue.', $this->round(2, '+447700900456'));
        $this->assertSame([], $this->voice->rung); // nobody is free, so nothing is rung yet
    }

    public function test_any_other_key_or_none_carries_on_holding(): void
    {
        $this->round(1);
        QueueCaller::query()->update(['joined_at' => now()->subMinutes(2)]);
        $this->round(1);

        foreach (['2', null] as $digit) {
            $xml = $this->press(1, $digit);
            $this->assertStringContainsString('application="sleep"', $xml);
            $this->assertStringNotContainsString('call you back', $xml);
        }
        $this->assertNull(QueueCaller::query()->value('callback_requested_at'));
    }

    public function test_only_ordinary_uk_numbers_are_offered_it(): void
    {
        foreach (['+447700900123' => true, '02079460000' => true, '+443301234567' => true, '+447624123456' => true,
            'anonymous' => false, '+33123456789' => false, '+449098790000' => false, '+447012345678' => false, '+447600123456' => false,
            '+448451234567' => false, "user-{$this->ann->id}" => false] as $from => $offered) {
            $this->assertSame($offered, QueueCallbacks::numberFor($from) !== null, $from);
        }

        $this->round(1, 'anonymous');
        QueueCaller::query()->update(['joined_at' => now()->subMinutes(2)]);
        $this->assertStringNotContainsString('press 1', $this->round(1, 'anonymous'));
        // Pressing 1 anyway (nothing offered) does nothing.
        $this->press(1, '1', 'anonymous');
        $this->assertNull(QueueCaller::query()->value('callback_requested_at'));
    }

    public function test_it_is_a_pro_feature_and_off_unless_the_queue_offers_it(): void
    {
        $this->queue->update(['callback_enabled' => false]);
        $this->round(1);
        QueueCaller::query()->update(['joined_at' => now()->subMinutes(2)]);
        $this->assertStringNotContainsString('press 1', $this->round(1));

        $this->queue->update(['callback_enabled' => true]);
        $this->usePlan(Plan::Plus);
        $this->assertStringNotContainsString('press 1', $this->round(1));
        $this->press(1, '1');
        $this->assertNull(QueueCaller::query()->value('callback_requested_at'));
    }

    public function test_when_an_agent_is_free_one_agent_is_rung_and_their_answer_dials_the_caller(): void
    {
        $caller = $this->waitingForCallback();
        $this->assertSame([], $this->voice->rung);

        $this->voice->busy = ["user-{$this->ben->id}"]; // Ann is free
        $this->artisan('queues:callbacks')->assertSuccessful();

        $this->assertCount(1, $this->voice->rung);
        $ring = $this->voice->rung[0];
        $this->assertSame(["user-{$this->ann->id}"], $ring['sipUsernames']);
        $this->assertSame('Call back Support', $ring['label']);
        $this->assertStringContainsString('/webhooks/voice/queue-callback?caller='.$caller->id, $ring['url']);
        $this->assertDatabaseHas('calls', ['carrier_sid' => $ring['callId'], 'user_id' => $this->ann->id, 'direction' => 'outbound', 'to' => '+447700900123', 'decision' => 'callback']);

        // While it is being made it isn't rung again, and that agent isn't given anyone else.
        $this->voice->busy = [];
        $this->artisan('queues:callbacks');
        $this->assertCount(1, $this->voice->rung);
        $xml = $this->round(2, '+447700900456');
        $this->assertStringContainsString("user/user-{$this->ben->id}@voice.test", $xml);
        $this->assertStringNotContainsString("user/user-{$this->ann->id}@voice.test", $xml);

        // Nothing is dialled outbound until the agent answers.
        $xml = $this->agentAnswers($caller);
        $this->assertStringContainsString('Call back for Support. Calling 0 7 7 0 0 9 0 0 1 2 3.', $xml);
        $this->assertStringContainsString('+447700900123', $xml);
        $this->assertStringContainsString('application="bridge"', $xml);
        $this->assertDatabaseHas('calls', ['carrier_sid' => $ring['callId'], 'decision' => 'number']);

        // The caller answered and the call finished.
        $this->voicePost('/webhooks/voice/after-dial?next=hangup', ['session_id' => $ring['callId'], 'originate_disposition' => 'SUCCESS'])->assertOk();
        $this->assertSame(QueueCaller::ANSWERED, $caller->refresh()->outcome);
    }

    public function test_a_round_of_the_queue_makes_the_call_back_first_and_a_call_ending_frees_an_agent_for_it(): void
    {
        $caller = $this->waitingForCallback();
        $this->round(2, '+447700900456'); // someone behind them, on the line

        // One agent free: it goes to the call back, and the caller on the line keeps holding.
        $this->voice->busy = ["user-{$this->ben->id}"];
        $xml = $this->round(2, '+447700900456');
        $this->assertCount(1, $this->voice->rung);
        $this->assertStringNotContainsString('bridge', $xml);
        $this->assertSame($this->ann->id, (int) $caller->refresh()->callback_agent_id);

        // Another call back is made the moment some other call ends.
        $second = $this->waitingForCallback(3, '+447700900789');
        $this->voice->busy = ["user-{$this->ann->id}"];
        QueueCaller::query()->where('carrier_sid', self::callId(2))->delete();
        $this->voicePost('/webhooks/voice/route', ['session_id' => self::callId(9), 'exiting' => 'true'])->assertNoContent();
        $this->assertSame($this->ben->id, (int) $second->refresh()->callback_agent_id);
    }

    public function test_an_agent_who_does_not_pick_up_means_another_is_tried(): void
    {
        $caller = $this->waitingForCallback();
        $this->voice->busy = [];
        $this->artisan('queues:callbacks');
        $first = (int) $caller->refresh()->callback_agent_id;

        $this->travel(QueueCallbacks::AGENT_RING_SECONDS + 1)->seconds();
        $this->artisan('queues:callbacks');

        $caller->refresh();
        $this->assertCount(2, $this->voice->rung);
        $this->assertNotSame($first, (int) $caller->callback_agent_id);
        $this->assertNull($caller->ended_at);
        $this->assertDatabaseHas('calls', ['carrier_sid' => $this->voice->rung[0]['callId'], 'status' => 'no-answer', 'duration_seconds' => 0]);

        // After enough agents haven't picked up, it has failed.
        for ($i = 0; $i < QueueCallbacks::MAX_RINGS; $i++) {
            $this->travel(QueueCallbacks::AGENT_RING_SECONDS + 1)->seconds();
            $this->artisan('queues:callbacks');
        }
        $this->assertSame(QueueCaller::CALLBACK_FAILED, $caller->refresh()->outcome);
        $this->assertCount(QueueCallbacks::MAX_RINGS, $this->voice->rung);
    }

    public function test_a_caller_who_does_not_answer_is_tried_once_more_later_then_it_has_failed(): void
    {
        $caller = $this->waitingForCallback();
        $this->voice->busy = [];
        $this->artisan('queues:callbacks');
        $this->agentAnswers($caller);
        $this->voicePost('/webhooks/voice/after-dial?next=hangup', ['session_id' => $this->voice->rung[0]['callId'], 'originate_disposition' => 'NO_ANSWER'])->assertOk();

        $caller->refresh();
        $this->assertNull($caller->ended_at);
        $this->assertNull($caller->callback_call_id);

        // Not straight away, and meanwhile they don't hold up the callers behind them.
        $this->artisan('queues:callbacks');
        $this->assertCount(1, $this->voice->rung);
        $this->assertStringContainsString('You are first in the queue.', $this->round(2, '+447700900456'));

        $this->travel(QueueCallbacks::RETRY_MINUTES)->minutes();
        $this->travel(1)->seconds();
        QueueCaller::query()->where('carrier_sid', self::callId(2))->delete();
        $this->artisan('queues:callbacks');
        $this->assertCount(2, $this->voice->rung);

        // The agent hangs up while it rings out: not reached again, so that is that.
        $this->agentAnswers($caller);
        $this->voicePost('/webhooks/voice/queue-callback?caller='.$caller->id, ['session_id' => $this->voice->rung[1]['callId'], 'exiting' => 'true'])->assertNoContent();
        $this->assertSame(QueueCaller::CALLBACK_FAILED, $caller->refresh()->outcome);
    }

    public function test_an_agent_who_hangs_up_after_talking_has_made_the_call_back(): void
    {
        $caller = $this->waitingForCallback();
        $this->voice->busy = [];
        $this->artisan('queues:callbacks');
        $this->agentAnswers($caller);

        $this->travel(QueueCallbacks::TALKED_SECONDS + 5)->seconds();
        $this->voicePost('/webhooks/voice/queue-callback?caller='.$caller->id, ['session_id' => $this->voice->rung[0]['callId'], 'exiting' => 'true'])->assertNoContent();
        $this->assertSame(QueueCaller::ANSWERED, $caller->refresh()->outcome);
    }

    public function test_the_agents_calling_rules_apply_and_colleagues_only_agents_are_never_asked(): void
    {
        $this->ann->forceFill(['internal_only' => true])->save();
        $caller = $this->waitingForCallback();
        $this->voice->busy = [];
        $this->artisan('queues:callbacks');
        $this->assertSame(["user-{$this->ben->id}"], $this->voice->rung[0]['sipUsernames']);

        // The rules are checked again when the agent answers.
        $this->ben->forceFill(['internal_only' => true])->save();
        $xml = $this->agentAnswers($caller);
        $this->assertStringNotContainsString('application="bridge"', $xml);
        $this->assertStringContainsString('This phone can only call colleagues.', $xml);
        $this->assertNull($caller->refresh()->callback_call_id);

        // Nobody free can make it: it steps aside for the callers behind rather than holding them up.
        $this->artisan('queues:callbacks');
        $this->assertCount(1, $this->voice->rung);
        $this->assertTrue($caller->refresh()->callback_next_at->isFuture());
        $this->assertStringContainsString('bridge', $this->round(2, '+447700900456'));
    }

    public function test_a_webhook_for_the_wrong_call_does_nothing(): void
    {
        $caller = $this->waitingForCallback();
        $this->voice->busy = [];
        $this->artisan('queues:callbacks');

        $xml = $this->voicePost('/webhooks/voice/queue-callback?caller='.$caller->id, ['session_id' => self::callId(77)])->assertOk()->getContent();
        $this->assertStringNotContainsString('bridge', $xml);
        $xml = $this->voicePost('/webhooks/voice/queue-callback?caller='.($caller->id + 5), ['session_id' => $this->voice->rung[0]['callId']])->assertOk()->getContent();
        $this->assertStringNotContainsString('bridge', $xml);
        $this->assertSame(0, (int) $caller->refresh()->callback_tries);
    }

    public function test_one_call_back_per_number_ringing_in_again_settles_it_and_old_ones_expire(): void
    {
        $caller = $this->waitingForCallback();

        // The same number, back on the line: not offered a second one.
        $this->round(2);
        QueueCaller::query()->where('carrier_sid', self::callId(2))->update(['joined_at' => now()->subMinutes(2)]);
        $this->assertStringNotContainsString('press 1', $this->round(2));

        // An agent takes that call: there is nothing left to call back about.
        $this->voicePost("/webhooks/voice/queue?queue=queue:{$this->queue->id}:1&hop=0&rang=1", ['session_id' => self::callId(2), 'Caller-Caller-ID-Number' => '+447700900123', 'originate_disposition' => 'SUCCESS'])->assertOk();
        $this->assertSame(QueueCaller::ANSWERED, $caller->refresh()->outcome);

        $old = $this->waitingForCallback(3, '+447700900789');
        $this->travel(QueueCallbacks::EXPIRE_HOURS)->hours();
        $this->travel(1)->minutes();
        $this->artisan('queues:callbacks');
        $this->assertSame(QueueCaller::CALLBACK_FAILED, $old->refresh()->outcome);
        $this->assertSame([], $this->voice->rung);
    }

    public function test_a_voice_server_failure_leaves_it_waiting(): void
    {
        $caller = $this->waitingForCallback();
        $this->voice->busy = [];
        $this->voice->fail = true;
        $this->artisan('queues:callbacks');

        $caller->refresh();
        $this->assertNull($caller->ended_at);
        $this->assertNull($caller->callback_call_id);
        $this->assertSame('failed', Call::query()->where('decision', 'callback')->value('status'));
    }

    public function test_the_wallboard_and_reports_count_call_backs(): void
    {
        $this->waitingForCallback();
        $this->round(2, '+447700900456');

        $q = app(Wallboard::class)->snapshot()['queues'][0];
        $this->assertSame([1, 1], [$q['waiting'], $q['callbacks']]);

        QueueCaller::query()->whereNotNull('callback_requested_at')->first()->close(QueueCaller::CALLBACK_FAILED);
        $row = (new Reports(CarbonImmutable::now('Europe/London')->startOfDay(), CarbonImmutable::now('Europe/London')->endOfDay()))->queues()[0];
        $this->assertSame([1, 1], [$row['callbacks'], $row['callbacks_failed']]);
    }

    public function test_an_admin_switches_it_on_for_a_queue(): void
    {
        $this->queue->update(['callback_enabled' => false]);
        $form = ['name' => 'Support', 'ring_seconds' => 15, 'max_wait_minutes' => 10, 'members' => [$this->ann->id]];

        $this->actingAs($this->owner)->get(route('admin.queues.edit', $this->queue))->assertOk()->assertSee('Offer callers a call back');
        $this->actingAs($this->owner)->put(route('admin.queues.update', $this->queue), $form + ['callback_enabled' => 1, 'callback_after_seconds' => 90])->assertSessionHasNoErrors();
        $this->assertSame([true, 90], [$this->queue->refresh()->callback_enabled, (int) $this->queue->callback_after_seconds]);

        $this->actingAs($this->owner)->put(route('admin.queues.update', $this->queue), $form + ['callback_enabled' => 1, 'callback_after_seconds' => 5])->assertSessionHasErrors('callback_after_seconds');

        // On Plus the setting is shown locked and saving leaves it as it was.
        $this->usePlan(Plan::Plus);
        $this->actingAs($this->owner)->get(route('admin.queues.edit', $this->queue))->assertOk()->assertDontSee('Offer callers a call back');
        $this->actingAs($this->owner)->put(route('admin.queues.update', $this->queue), $form)->assertSessionHasNoErrors();
        $this->assertTrue($this->queue->refresh()->callback_enabled);
    }
}
