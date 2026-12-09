<?php

namespace Tests\Feature;

use App\Domain\Licensing\Plan;
use App\Models\CallQueue;
use App\Models\Mailbox;
use App\Models\PhoneNumber;
use App\Models\RingGroup;
use App\Models\User;
use App\Support\Wallboard;
use App\Voice\FreeSwitch\FreeSwitchServer;
use App\Voice\VoiceServer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Do not disturb for a person (all their phones), and admins setting someone's status for them. */
class UserStatusTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;
    private User $ann;
    private User $ben;

    protected function setUp(): void
    {
        parent::setUp();
        $this->usePlan(Plan::Pro);
        $this->owner = User::factory()->owner()->withTwoFactor()->create(['name' => 'Alex Owner']);
        $this->acknowledgeTerms($this->owner);
        $this->ann = User::factory()->withTwoFactor()->create(['name' => 'Ann Agent']);
        $this->ben = User::factory()->create(['name' => 'Ben Agent']);

        $voice = new class(config('voip.freeswitch')) extends FreeSwitchServer
        {
            public function busyPhones(): array
            {
                return [];
            }
        };
        $this->app->instance(VoiceServer::class, $voice);
    }

    private function inbound(string $destination, int $call = 1): string
    {
        PhoneNumber::query()->delete();
        PhoneNumber::create(['e164' => '+442079460000', 'destination' => $destination]);
        $xml = $this->voicePost('/webhooks/voice/inbound', ['session_id' => self::callId($call), 'Caller-Caller-ID-Number' => '+447700900123',
            'Caller-Destination-Number' => '+442079460000'])->assertOk()->getContent();

        // A queue runs on its own webhook.
        return str_contains($xml, 'webhooks/voice/queue?')
            ? $this->voicePost('/webhooks/voice/queue?queue='.$destination.'&hop=0', ['session_id' => self::callId($call), 'Caller-Caller-ID-Number' => '+447700900123'])->getContent()
            : $xml;
    }

    public function test_on_do_not_disturb_none_of_their_phones_ring_and_callers_go_to_voicemail(): void
    {
        $box = Mailbox::create(['name' => 'Ann', 'greeting' => 'Ann is away. Please leave a message.']);
        $this->ann->forceFill(['mailbox_id' => $box->id])->save();
        $this->assertStringContainsString("user/user-{$this->ann->id}@voice.test", $this->inbound("user:{$this->ann->id}"));

        $this->ann->forceFill(['do_not_disturb' => true])->save();
        $xml = $this->inbound("user:{$this->ann->id}", 2);
        $this->assertStringNotContainsString("user/user-{$this->ann->id}@", $xml);
        $this->assertStringContainsString('Ann is away. Please leave a message.', $xml);

        // A colleague dialling them gets the same, not a ringing phone.
        $xml = $this->voicePost('/webhooks/voice/outgoing', ['session_id' => self::callId(3), 'from' => 'user-'.$this->ben->id, 'Caller-Destination-Number' => 'user-'.$this->ann->id])->getContent();
        $this->assertStringNotContainsString("user/user-{$this->ann->id}@", $xml);
        $this->assertStringContainsString('Ann is away. Please leave a message.', $xml);

        // They can still make calls.
        $xml = $this->voicePost('/webhooks/voice/outgoing', ['session_id' => self::callId(4), 'from' => 'user-'.$this->ann->id, 'Caller-Destination-Number' => 'user-'.$this->ben->id])->getContent();
        $this->assertStringContainsString("user/user-{$this->ben->id}@voice.test", $xml);
    }

    public function test_ring_groups_and_queues_pass_them_by(): void
    {
        $group = RingGroup::create(['name' => 'Sales']);
        $group->members()->attach([$this->ann->id, $this->ben->id]);
        $queue = CallQueue::create(['name' => 'Support', 'ring_seconds' => 15, 'max_wait_seconds' => 300]);
        $queue->members()->attach([$this->ann->id, $this->ben->id]);
        $this->ann->forceFill(['do_not_disturb' => true])->save();

        foreach (["ring_group:{$group->id}", "queue:{$queue->id}"] as $i => $destination) {
            $xml = $this->inbound($destination, 10 + $i);
            $this->assertStringContainsString("user/user-{$this->ben->id}@voice.test", $xml, $destination);
            $this->assertStringNotContainsString("user/user-{$this->ann->id}@", $xml, $destination);
        }
    }

    public function test_people_set_their_own_status_on_home(): void
    {
        $this->actingAs($this->ann)->get('/dashboard')->assertOk()->assertSee('Your status')->assertSee('Available');
        $this->actingAs($this->ann)->patch(route('my-status.update'), ['dnd' => 1])->assertSessionHas('status');
        $this->assertTrue($this->ann->refresh()->isDnd());
        $this->actingAs($this->ann)->get('/dashboard')->assertSee('Make me available');
        $this->actingAs($this->ann)->patch(route('my-status.update'), ['dnd' => 0]);
        $this->assertFalse($this->ann->refresh()->isDnd());
    }

    public function test_an_admin_sets_someones_status_and_logs_them_in_or_out_of_their_queues(): void
    {
        $queue = CallQueue::create(['name' => 'Support', 'ring_seconds' => 15, 'max_wait_seconds' => 300]);
        $other = CallQueue::create(['name' => 'Sales', 'ring_seconds' => 15, 'max_wait_seconds' => 300]);
        $queue->members()->attach($this->ann->id);
        $other->members()->attach($this->ann->id);

        $this->actingAs($this->owner)->get(route('admin.users'))->assertOk()->assertSee('Do not disturb');
        $this->actingAs($this->owner)->patch(route('admin.users.status', $this->ann), ['dnd' => 1])->assertSessionHas('status');
        $this->assertTrue($this->ann->refresh()->isDnd());

        // From the wallboard: JSON in, a message back.
        $this->actingAs($this->owner)->patchJson(route('admin.users.status', $this->ann), ['dnd' => false, 'queues' => 'out'])->assertOk()
            ->assertJsonPath('message', 'Ann Agent is available again. Ann Agent is logged out of their call queues.');
        $this->assertFalse($this->ann->refresh()->isDnd());
        $this->assertSame([0, 0], $this->ann->queues()->get()->map(fn ($q) => (int) $q->pivot->logged_in)->all());

        $this->actingAs($this->owner)->patchJson(route('admin.users.status', $this->ann), ['queues' => 'in'])->assertOk();
        $this->assertSame([1, 1], $this->ann->queues()->get()->map(fn ($q) => (int) $q->pivot->logged_in)->all());

        $this->actingAs($this->owner)->patchJson(route('admin.users.status', $this->ben), ['queues' => 'in'])
            ->assertJsonPath('message', "Ben Agent isn't an agent in any call queue.");
        $this->actingAs($this->owner)->patchJson(route('admin.users.status', $this->ann), ['queues' => 'sideways'])->assertStatus(422);
    }

    public function test_only_admins_can_set_someone_elses_status(): void
    {
        $this->actingAs($this->ann)->patch(route('admin.users.status', $this->ben), ['dnd' => 1])->assertForbidden();
        $this->assertFalse($this->ben->refresh()->isDnd());
    }

    public function test_the_wallboard_shows_do_not_disturb_and_gives_admins_the_controls(): void
    {
        $queue = CallQueue::create(['name' => 'Support', 'ring_seconds' => 15, 'max_wait_seconds' => 300]);
        $queue->members()->attach($this->ann->id, ['logged_in' => false]);
        $this->ann->forceFill(['do_not_disturb' => true])->save();

        $people = collect(app(Wallboard::class)->snapshot()['people'])->keyBy('name');
        $this->assertSame(['dnd', true, true, []], [$people['Ann Agent']['status'], $people['Ann Agent']['dnd'], $people['Ann Agent']['agent'], $people['Ann Agent']['queues']->all()]);
        $this->assertSame(['free', false, false], [$people['Ben Agent']['status'], $people['Ben Agent']['dnd'], $people['Ben Agent']['agent']]);

        $this->actingAs($this->owner)->get('/wallboard')->assertOk()->assertSee('data-status=', false);
        $this->actingAs($this->ann)->get('/wallboard')->assertOk()->assertDontSee('data-status=', false);
    }
}
