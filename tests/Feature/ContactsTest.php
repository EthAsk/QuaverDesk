<?php

namespace Tests\Feature;

use App\Domain\Licensing\Plan;
use App\Models\Call;
use App\Models\Contact;
use App\Models\PhoneNumber;
use App\Models\RingGroup;
use App\Models\User;
use App\Support\LicenceManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/** The address book. */
class ContactsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $person;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->owner()->withTwoFactor()->create();
        $this->acknowledgeTerms($this->admin);
        $this->person = User::factory()->create();
    }

    private function contact(array $attributes, ?User $owner = null): Contact
    {
        $contact = new Contact($attributes + ['name' => 'Acme Plumbing', 'phone' => '+441144960000']);
        $contact->user_id = $owner?->id;
        $contact->save();

        return $contact;
    }

    public function test_numbers_are_tidied_and_bad_ones_refused(): void
    {
        $this->actingAs($this->person)->post('/contacts', ['name' => 'Sam', 'phone' => '0114 496 0000', 'mobile' => '+44 (0)7700 900123'])
            ->assertSessionHasNoErrors();
        $sam = Contact::query()->sole();
        $this->assertSame(['+441144960000', '+447700900123', $this->person->id], [$sam->phone, $sam->mobile, $sam->user_id]);

        $this->post('/contacts', ['name' => 'No number'])->assertSessionHasErrors('phone');
        $this->post('/contacts', ['name' => 'Short', 'mobile' => '12345'])->assertSessionHasErrors('mobile');
        $this->assertSame(1, Contact::query()->count());
    }

    public function test_only_admins_manage_the_company_list(): void
    {
        $company = $this->contact([]);

        $this->actingAs($this->person)->get('/contacts')->assertOk()->assertSee('Acme Plumbing');
        $this->post('/contacts', ['name' => 'Sneaky', 'phone' => '01144960001', 'company_list' => '1'])->assertForbidden();
        $this->put("/contacts/{$company->id}", ['name' => 'Changed', 'phone' => '01144960000'])->assertForbidden();
        $this->delete("/contacts/{$company->id}")->assertForbidden();

        $this->actingAs($this->admin)->put("/contacts/{$company->id}", ['name' => 'Changed', 'phone' => '01144960000'])->assertSessionHasNoErrors();
        $this->assertSame('Changed', $company->refresh()->name);
    }

    public function test_private_contacts_are_private_even_from_admins(): void
    {
        $mine = $this->contact(['name' => 'My Dentist'], $this->person);

        $this->actingAs($this->admin)->get('/contacts')->assertDontSee('My Dentist');
        $this->get("/contacts/{$mine->id}")->assertNotFound();
        $this->delete("/contacts/{$mine->id}")->assertNotFound();
        $this->getJson('/contacts/search?q=dentist')->assertExactJson(['contacts' => []]);
        $this->assertStringNotContainsString('My Dentist', $this->get('/contacts/export.csv')->streamedContent());
        $this->assertNull(Contact::companyNameFor('+441144960000'));

        $this->person->delete();
        $this->assertSame(0, Contact::query()->count());
    }

    public function test_the_add_form_starts_empty_with_contacts_listed(): void
    {
        $this->contact([]);

        $this->actingAs($this->person)->get('/contacts')->assertDontSee('value="Acme Plumbing"', false);
    }

    public function test_no_field_takes_the_docked_phones_id(): void
    {
        $html = $this->actingAs($this->person)->get('/contacts')->getContent();

        $this->assertSame(1, substr_count($html, ' id="phone"'));
    }

    public function test_search_and_caller_lookup(): void
    {
        $this->contact([]);
        $this->contact(['name' => 'Bob (mine)'], $this->person);

        $this->actingAs($this->person)->getJson('/contacts/search?q=0114+496')->assertJsonCount(2, 'contacts');
        $this->getJson('/contacts/search?q=100%25')->assertJsonCount(0, 'contacts');
        $this->getJson('/contacts/search?number=441144960000')->assertExactJson(['name' => 'Bob (mine)']);
        $this->actingAs($this->admin)->getJson('/contacts/search?number=01144960000')->assertExactJson(['name' => 'Acme Plumbing']);
    }

    public function test_free_plan_incoming_calls_show_the_name_however_they_are_routed(): void
    {
        $this->assertSame(Plan::Free, app(LicenceManager::class)->current()->plan);
        $this->contact([]);
        $number = PhoneNumber::create(['e164' => '+442079460000', 'destination' => "user:{$this->person->id}"]);
        $group = RingGroup::create(['name' => 'Sales', 'strategy' => 'simultaneous', 'ring_seconds' => 20]);
        $group->members()->attach($this->person, ['position' => 1]);

        $call = 0;
        foreach (["user:{$this->person->id}", "ring_group:{$group->id}"] as $destination) {
            $number->update(['destination' => $destination]);
            // Trunks send the caller's number in different ways.
            foreach (['+441144960000', '441144960000', '01144960000'] as $from) {
                $xml = $this->voicePost('/webhooks/voice/inbound', [
                    'session_id' => self::callId(++$call), 'Caller-Caller-ID-Number' => $from, 'Caller-Destination-Number' => '+442079460000',
                ])->getContent();

                $this->assertStringContainsString('effective_caller_id_name=Acme Plumbing', $xml, "{$destination} from {$from}");
                $this->assertLessThan(strpos($xml, 'bridge'), strpos($xml, 'effective_caller_id_name'));
            }
        }
    }

    public function test_call_history_names_numbers(): void
    {
        $this->contact([]);
        Call::create(['carrier_sid' => 'a', 'direction' => 'outbound', 'user_id' => $this->person->id, 'from' => 'user-'.$this->person->id, 'to' => '+441144960000', 'status' => 'completed']);

        $this->actingAs($this->person)->get('/calls')->assertSee('Acme Plumbing');
    }

    private function import(string $csv, array $extra = [])
    {
        return $this->post('/contacts/import', $extra + ['file' => UploadedFile::fake()->createWithContent('c.csv', $csv)]);
    }

    public function test_imports_outlook_and_google_files_once(): void
    {
        $outlook = "\xEF\xBB\xBFFirst Name,Last Name,Company,Business Phone,Mobile Phone,E-mail Address\r\nZo\xC3\xAB,Smith,Acme,0114 496 0000,07700 900123,zoe@example.com\r\nNo,Number,,,,\r\n";
        $google = "First Name,Last Name,Organization Name,Phone 1 - Label,Phone 1 - Value\nJo,Bloggs,,Mobile,07700 900456 ::: 0114 496 0002\n";

        $this->actingAs($this->admin);
        $this->import($outlook, ['company_list' => '1'])->assertSessionHasNoErrors();
        $this->import($outlook, ['company_list' => '1']);
        $this->import($google);

        $this->assertSame(2, Contact::query()->count());
        $zoe = Contact::query()->whereNull('user_id')->sole();
        $this->assertSame(['Zoë Smith', 'Acme', '+441144960000', '+447700900123', 'zoe@example.com'], [$zoe->name, $zoe->company, $zoe->phone, $zoe->mobile, $zoe->email]);
        $jo = Contact::query()->where('user_id', $this->admin->id)->sole();
        $this->assertSame(['Jo Bloggs', '+447700900456', '+441144960002'], [$jo->name, $jo->mobile, $jo->phone]);
    }

    public function test_export_is_safe_in_a_spreadsheet_and_imports_back(): void
    {
        $this->contact(['name' => '=cmd()']);
        $csv = $this->actingAs($this->admin)->get('/contacts/export.csv')->streamedContent();
        $this->assertStringContainsString("'=cmd()", $csv);

        $this->import($csv, ['company_list' => '1']);
        $this->assertSame(1, Contact::query()->count());

        $this->import("a,b\n1,2\n")->assertSessionHasErrors('file');
    }
}
