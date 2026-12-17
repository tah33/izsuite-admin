<?php

namespace Tests\Feature;

use App\Models\Admin\Language;
use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
use App\Models\User\Contact;
use App\Models\User\CrmOption;
use App\Models\User\Import;
use App\Models\User\MarketingConsent;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Models\User\WorkspaceMember;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 21 Phase B4a: the marketing contact import (21.9) - contacts and
 * their answer on each channel, for one consent purpose, with the day and
 * where each was given; where the list came from kept with every answer;
 * a contact already gaining only its answers; and an opt-out or the
 * suppression list never overwritten (21.6). With it, the contacts CSV's
 * birthday.
 */
class MarketingContactImportTest extends TestCase
{
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const HEADER = 'Name,Email,Phone,Type,Birthday,E-mail Consent,SMS Consent,Consent Date,Consent Source';

    private User $user;

    private Workspace $business;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->offerSalesLite();
        Application::create(['app_key' => 'marketing', 'name' => 'Marketing', 'family_key' => 'marketing', 'edition' => 'full', 'category_id' => Application::sole()->category_id, 'sort_order' => 60, 'is_active' => true, 'status' => 'available'])
            ->packages()->attach(Package::pluck('id'));

        Storage::fake('local');
        Language::create(['name' => 'English', 'code' => 'en', 'is_active' => true]);

        $this->travelTo(Carbon::parse('2026-11-20 06:00:00', 'UTC'));
        $this->user     = $this->signIn();
        $this->business = $this->businessOf($this->user);
        $this->business->businessSetting()->create([
            'user_id' => $this->user->id, 'business_name' => 'Main Business', 'language' => 'en', 'country' => 'BD', 'state' => 'Dhaka',
            'city'    => 'Dhaka', 'zip_code' => '1207', 'address_line_1' => 'Road 1', 'timezone' => 'Asia/Dhaka', 'stock_accounting_method' => 'fifo',
        ]);
        $this->postJson('/api/v1/apps/marketing/activate')->assertOk();
        $this->getJson('/api/v1/business-settings/marketing/purposes')->assertOk();
    }

    private function member(array $permissions): User
    {
        $user = User::factory()->create();
        $role = $this->business->roles()->create(['name' => 'Role '.$user->id, 'permissions' => $permissions]);
        $this->business->members()->create(['user_id' => $user->id, 'status' => 'active', 'role_id' => $role->id, 'location_access' => WorkspaceMember::ALL_LOCATIONS]);

        return $user;
    }

    private function upload(string $content, string $name = 'list.csv'): TestResponse
    {
        return $this->post('/api/v1/imports', ['kind' => 'marketing', 'file' => UploadedFile::fake()->createWithContent($name, $content)], ['Accept' => 'application/json']);
    }

    private function purpose(string $name): int
    {
        return CrmOption::query()->where('workspace_id', $this->business->id)->where('kind', 'consent_purpose')->where('name', $name)->value('id');
    }

    private function contact(string $name, array $details = []): int
    {
        return Contact::query()->create(['workspace_id' => $this->business->id, 'contact_type' => 'individual', 'role' => 'customer', 'name' => $name, 'is_active' => true, ...$details])->id;
    }

    private function answer(int $contact, string $channel, string $status): void
    {
        $this->postJson("/api/v1/marketing/contacts/{$contact}/consents", ['purpose_id' => $this->purpose('Newsletters'), 'channel' => $channel, 'status' => $status, 'source' => 'web_form'])->assertCreated();
    }

    /** The file's rows checked, for Newsletters, from the spring fair. */
    private function checked(array $lines): array
    {
        $import = $this->upload(implode("\n", [self::HEADER, ...$lines]))->assertCreated()->json('data');

        $this->putJson("/api/v1/imports/{$import['id']}/mapping", ['mapping' => $import['mapping'], 'options' => ['purpose_id' => $this->purpose('Newsletters'), 'list_source' => ' Spring fair sign-up sheets ', 'consent_confirmed' => true]])
            ->assertOk()
            ->assertJsonPath('data.status', 'ready');

        return $import;
    }

    /** $contact's answers, the oldest first: channel, status, source, when (UTC) and evidence. */
    private function answers(int $contact): array
    {
        return MarketingConsent::query()->where('contact_id', $contact)->orderBy('recorded_at')->orderBy('id')->get()
            ->map(fn (MarketingConsent $consent) => [$consent->channel, $consent->status, $consent->source, $consent->recorded_at->format('Y-m-d H:i'), $consent->evidence])->all();
    }

    public function test_a_list_adds_contacts_and_answers_without_overwriting_an_opt_out_or_the_suppression_list(): void
    {
        $karim = $this->contact('Karim Hasan', ['email' => 'karim@club.test', 'phone' => '+880 1711-000001']);
        $nadia = $this->contact('Nadia Islam', ['email' => 'nadia@club.test']);
        $rahim = $this->contact('Rahim Uddin', ['phone' => '01711-000003']);
        $this->contact('Twin One', ['email' => 'twin@club.test']);
        $this->contact('Twin Two', ['email' => 'Twin@Club.test ']);
        $this->answer($karim, 'email', 'given');
        $this->answer($nadia, 'email', 'refused');
        $this->postJson('/api/v1/business-settings/marketing/suppressions', ['channel' => 'email', 'address' => 'salma@club.test', 'reason' => 'unsubscribed'])->assertCreated();

        $import = $this->upload(implode("\n", [
            self::HEADER,
            'Karim Hasan,KARIM@club.test,01711000001,,,Yes,Yes,,',
            'Nadia Islam,nadia@club.test,01711-000009,,,yes,y,,',
            'Rahim U.,,+880 1711-000003,,,,Subscribed,,',
            'Salma Akter,salma@club.test,,,,Yes,,,',
            'Tania Rahman,tania@club.test,+880 1711-000004,,14 March 1990,Yes,No,2026-03-14,Event',
            'Tania R.,Tania@Club.test,,,,Yes,,,',
            'Twin,twin@club.test,,,,Yes,,,',
            'No Phone,nophone@club.test,,,,,Yes,,',
            'Maybe,maybe@club.test,,,,maybe,,,',
            'Later,later@club.test,,,,Yes,,2026-12-01,',
            'Feb,feb@club.test,,,31 February,,,,',
            'Acme Ltd,acme@club.test,,Business,14 March,,,,',
            'Pigeon,pigeon@club.test,,,,Yes,,,Carrier pigeon',
        ]))
            ->assertCreated()
            ->assertJsonPath('data.kind', 'marketing')
            ->assertJsonPath('data.options', null)
            ->assertJsonPath('data.choices.purposes.1.name', 'Newsletters')
            ->json('data');

        // Every column matched by its label or a word for it.
        $this->assertSame(
            ['contact_type' => 3, 'name' => 0, 'email' => 1, 'phone' => 2, 'birthday' => 4, 'consent_email' => 5, 'consent_sms' => 6, 'consent_date' => 7, 'consent_source' => 8],
            array_filter($import['mapping'], fn ($column) => $column !== null),
        );

        // The purpose and where the list came from are asked for with the columns.
        $this->putJson("/api/v1/imports/{$import['id']}/mapping", ['mapping' => $import['mapping']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['options.purpose_id' => 'Choose one of the consent purposes switched on in Settings.', 'options.list_source' => 'Say where the list came from: it is kept with every answer recorded.', 'options.consent_confirmed' => 'Confirm the people on it agreed to hear from you: a bought, rented or borrowed list is not consent.']);

        // Phase C4a (21.18): a bought list is not consent - the importer says the people on it agreed.
        $this->putJson("/api/v1/imports/{$import['id']}/mapping", ['mapping' => $import['mapping'], 'options' => ['purpose_id' => $this->purpose('Newsletters'), 'list_source' => 'Fair', 'consent_confirmed' => false]])
            ->assertUnprocessable()
            ->assertJsonMissingValidationErrors(['options.purpose_id', 'options.list_source'])
            ->assertJsonValidationErrors(['options.consent_confirmed' => 'Confirm the people on it agreed to hear from you: a bought, rented or borrowed list is not consent.']);

        CrmOption::query()->whereKey($this->purpose('Events and Invitations'))->update(['is_active' => false]);
        $this->putJson("/api/v1/imports/{$import['id']}/mapping", ['mapping' => $import['mapping'], 'options' => ['purpose_id' => $this->purpose('Events and Invitations'), 'list_source' => 'Fair', 'consent_confirmed' => true]])
            ->assertUnprocessable()
            ->assertJsonMissingValidationErrors(['options.list_source'])
            ->assertJsonValidationErrors(['options.purpose_id' => 'Choose one of the consent purposes switched on in Settings.']);

        $this->putJson("/api/v1/imports/{$import['id']}/mapping", ['mapping' => $import['mapping'], 'options' => ['purpose_id' => $this->purpose('Newsletters'), 'list_source' => ' Spring fair sign-up sheets ', 'consent_confirmed' => true]])
            ->assertOk()
            ->assertJsonPath('data.status', 'ready')
            ->assertJsonPath('data.options', ['purpose_id' => $this->purpose('Newsletters'), 'list_source' => 'Spring fair sign-up sheets', 'consent_confirmed' => true])
            ->assertJsonPath('data.summary', ['rows' => 13, 'ready' => 5, 'duplicates' => 1, 'errors' => 7]);

        $errors = collect($this->getJson("/api/v1/imports/{$import['id']}/rows?show=errors&per_page=50")->assertOk()->json('data'))->mapWithKeys(fn (array $row) => [$row['line'] => $row['errors']])->all();
        $this->assertSame([
            8  => ['email' => 'More than one contact has this e-mail: merge them, or record the consent on the one you mean from its page.'],
            9  => ['consent_sms' => 'Give the phone number this answer is for.'],
            10 => ['consent_email' => 'Write Yes or No.'],
            11 => ['consent_date' => 'An answer cannot be given after today.'],
            12 => ['birthday' => 'There is no such day in that month.'],
            13 => ['birthday' => 'Only an individual has a birthday.'],
            14 => ['consent_source' => 'Write Web Form, In Person, Phone, E-mail, Paper, Event, Import or Other.'],
        ], $errors);

        // The review shows where each row goes, and each answer that would not be recorded, with why.
        $ready = collect($this->getJson("/api/v1/imports/{$import['id']}/rows?show=ready")->json('data'))->keyBy('line');
        $this->assertSame(['id' => $karim, 'number' => 'C-00001', 'name' => 'Karim Hasan'], $ready[2]['preview']['contact']);
        $this->assertSame([['channel' => 'email', 'status' => 'given', 'note' => 'Given already.'], ['channel' => 'sms', 'status' => 'given', 'note' => null]], $ready[2]['preview']['consents']);
        $this->assertSame([
            ['channel' => 'email', 'status' => 'given', 'note' => 'Not recorded - they said no on 20 Nov 2026, and that stands.'],
            ['channel' => 'sms', 'status' => 'given', 'note' => 'Not recorded - Nadia Islam has no phone on file.'],
        ], $ready[3]['preview']['consents']);
        $this->assertSame([$rahim, [['channel' => 'sms', 'status' => 'given', 'note' => null]]], [$ready[4]['preview']['contact']['id'], $ready[4]['preview']['consents']]);
        $this->assertSame(['contact' => null, 'consents' => [['channel' => 'email', 'status' => 'given', 'note' => 'Not recorded - on the suppression list as Unsubscribed.']]], $ready[5]['preview']);
        $this->assertSame(['contact' => null, 'consents' => [['channel' => 'email', 'status' => 'given', 'note' => null], ['channel' => 'sms', 'status' => 'refused', 'note' => null]]], $ready[6]['preview']);

        // A second row with an e-mail of the file's is a possible duplicate, as Contacts' import has it.
        $this->assertSame([['row' => 6, 'matched_on' => ['email']]], $this->getJson("/api/v1/imports/{$import['id']}/rows?show=duplicates")->json('data.0.duplicates'));

        // Nothing is added before the run.
        $this->assertSame([5, 2], [Contact::count(), MarketingConsent::count()]);

        $this->postJson("/api/v1/imports/{$import['id']}/run", ['include' => [7]])
            ->assertOk()
            ->assertJsonPath('data.status', 'done')
            ->assertJsonPath('data.result', ['created' => 2, 'updated' => 2, 'unchanged' => 2, 'skipped' => 7, 'failed' => 0]);

        $evidence = 'Import of "list.csv": Spring fair sign-up sheets';
        $salma    = Contact::query()->where('name', 'Salma Akter')->sole();
        $tania    = Contact::query()->where('name', 'Tania Rahman')->sole();

        // A contact already keeps its details and gains the answers not kept; an opt-out and the suppression list stand.
        $this->assertSame(['karim@club.test', '+880 1711-000001'], [Contact::find($karim)->email, Contact::find($karim)->phone]);
        $this->assertSame([['email', 'given', 'web_form', '2026-11-20 06:00', null], ['sms', 'given', 'import', '2026-11-20 06:00', $evidence]], $this->answers($karim));
        $this->assertSame([['email', 'refused', 'web_form', '2026-11-20 06:00', null]], $this->answers($nadia));
        $this->assertSame([['sms', 'given', 'import', '2026-11-20 06:00', $evidence]], $this->answers($rahim));
        $this->assertSame([[], 'salma@club.test'], [$this->answers($salma->id), $salma->email]);

        // A new contact is an individual, with its birthday; its answers on the day and from where the row says - the start of that day in Dhaka.
        $this->assertSame(['individual', 'customer', '+880 1711-000004', 14, 3, 1990], [$tania->contact_type, $tania->role, $tania->phone, $tania->birthday_day, $tania->birthday_month, $tania->birth_year]);
        $this->assertSame([['email', 'given', 'event', '2026-03-13 18:00', $evidence], ['sms', 'refused', 'event', '2026-03-13 18:00', $evidence]], $this->answers($tania->id));
        $this->assertSame([$this->user->id], MarketingConsent::query()->whereNotNull('evidence')->distinct()->pluck('recorded_by')->all());
        $this->assertSame(7, Contact::count());

        // Each row says what became of it.
        $rows = collect($this->getJson("/api/v1/imports/{$import['id']}/rows?per_page=50")->json('data'))->keyBy('line');
        $this->assertSame(['updated', $karim, 'E-mail: Given already.'], [$rows[2]['outcome'], $rows[2]['record_id'], $rows[2]['message']]);
        $this->assertSame(['unchanged', $nadia, 'E-mail: Not recorded - they said no on 20 Nov 2026, and that stands. SMS: Not recorded - Nadia Islam has no phone on file.'], [$rows[3]['outcome'], $rows[3]['record_id'], $rows[3]['message']]);
        $this->assertSame(['created', $salma->id, 'E-mail: Not recorded - on the suppression list as Unsubscribed.'], [$rows[5]['outcome'], $rows[5]['record_id'], $rows[5]['message']]);
        // The duplicate went to the contact the row before it made.
        $this->assertSame(['unchanged', $tania->id, 'E-mail: Given already.'], [$rows[7]['outcome'], $rows[7]['record_id'], $rows[7]['message']]);
        $this->assertSame([2, 4], array_column($this->getJson("/api/v1/imports/{$import['id']}/rows?show=updated")->json('data'), 'line'));
        $this->assertSame([3, 7], array_column($this->getJson("/api/v1/imports/{$import['id']}/rows?show=unchanged")->json('data'), 'line'));

        $log = ActivityLog::query()->where('description', 'like', 'Imported%')->sole();
        $this->assertSame('Imported 4 marketing contacts from "list.csv"', $log->description);
        $this->assertSame([2, 2, 2, 7, 0, 'Spring fair sign-up sheets'], [$log->properties['created'], $log->properties['updated'], $log->properties['unchanged'], $log->properties['skipped'], $log->properties['failed'], $log->properties['list_source']]);
        Storage::disk('local')->assertMissing(Import::find($import['id'])->file_path);
    }

    public function test_birthdays_are_read_as_people_write_them(): void
    {
        $import = $this->checked([
            'A,,,,14 March,,,,',
            'B,,,,March 14,,,,',
            'C,,,,"14th Mar, 1990",,,,',
            'D,,,,"March 14, 1990",,,,',
            'E,,,,1990-03-14,,,,',
            'F,,,,--03-14,,,,',
            'G,,,,14/03,,,,',
            'H,,,,5 Sept,,,,',
            'I,,,,29 February,,,,',
            'J,,,,29 February 2023,,,,',
            'K,,,,13/14,,,,',
            'L,,,,1 January 1850,,,,',
            'M,,,,1 January 2027,,,,',
            'N,,,,someday,,,,',
        ]);

        $errors = collect($this->getJson("/api/v1/imports/{$import['id']}/rows?show=errors")->json('data'))->mapWithKeys(fn (array $row) => [$row['line'] => $row['errors']['birthday']])->all();
        $this->assertSame([
            11 => 'There is no such day in that month.',
            12 => 'Write a day and month, such as "14 March" - with the year, if known.',
            13 => 'Write a year from 1900.',
            14 => 'A birthday cannot be in the future.',
            15 => 'Write a day and month, such as "14 March" - with the year, if known.',
        ], $errors);

        $this->postJson("/api/v1/imports/{$import['id']}/run", ['include' => []])->assertJsonPath('data.result.created', 9);

        $this->assertSame([
            'A' => [14, 3, null], 'B' => [14, 3, null], 'C' => [14, 3, 1990], 'D' => [14, 3, 1990], 'E' => [14, 3, 1990],
            'F' => [14, 3, null], 'G' => [14, 3, null], 'H' => [5, 9, null], 'I' => [29, 2, null],
        ], Contact::query()->orderBy('name')->get()->mapWithKeys(fn (Contact $contact) => [$contact->name => [$contact->birthday_day, $contact->birthday_month, $contact->birth_year]])->all());

        // A business writing its days month first reads figures so.
        $this->business->forceFill(['date_format' => 'm/d/Y'])->save();
        $import = $this->checked(['O,,,,03/14,,,,', 'P,,,,14/03,,,,']);
        $this->assertSame([3 => 'Write a day and month, such as "14 March" - with the year, if known.'], collect($this->getJson("/api/v1/imports/{$import['id']}/rows?show=errors")->json('data'))->mapWithKeys(fn (array $row) => [$row['line'] => $row['errors']['birthday']])->all());
    }

    public function test_the_import_is_marketings_and_under_its_own_permission(): void
    {
        $csv = $this->get('/api/v1/imports/marketing/template', ['Accept' => 'application/json'])->assertOk()->assertDownload('marketing-import-template.csv')->streamedContent();
        [$header, $example] = array_map(fn (string $line) => str_getcsv($line, ',', '"', ''), preg_split('/\r?\n/', trim(substr($csv, 3))));
        $this->assertSame(['Contact Type', 'Name', 'Email', 'Phone', 'Preferred Language', 'Birthday', 'Country', 'Tags', 'E-mail Consent', 'SMS Consent', 'Messaging Apps Consent', 'Phone Calls Consent', 'Consent Date', 'Consent Source'], $header);
        $this->assertSame(['Individual', 'Nadia Rahman', 'nadia@example.com', "'+880 1711-000001", '', '14 March', 'Bangladesh', 'Spring Fair', 'Yes', 'No', '', '', '2026-11-20', 'Event'], $example);

        // Contacts' Import is not Marketing's.
        Sanctum::actingAs($this->member(['contacts.view', 'contacts.import', 'taxes.view']));
        $this->get('/api/v1/imports/marketing/template', ['Accept' => 'application/json'])->assertForbidden();
        $this->upload(self::HEADER."\nA,a@club.test,,,,Yes,,,")->assertForbidden();

        Sanctum::actingAs($this->member(['marketing.consent.import', 'marketing.consent.manage', 'marketing.marketing.view', 'contacts.view', 'contacts.import', 'taxes.view']));
        $import = $this->upload(self::HEADER."\nA,a@club.test,,,,Yes,,,")->assertCreated()->json('data');
        $this->assertSame(['Promotions and Offers', 'Newsletters', 'Product Updates', 'Events and Invitations', 'Feedback and Surveys'], array_column($import['choices']['purposes'], 'name'));

        // Contacts' imports say nothing of options.
        Sanctum::actingAs($this->user);
        $contacts = $this->post('/api/v1/imports', ['kind' => 'contacts', 'file' => UploadedFile::fake()->createWithContent('c.csv', "Name\nA")], ['Accept' => 'application/json'])->assertCreated();
        $this->assertArrayNotHasKey('choices', $contacts->json('data'));

        // Only while Marketing is on.
        $this->postJson('/api/v1/apps/marketing/deactivate')->assertOk();
        $this->getJson("/api/v1/imports/{$import['id']}")->assertForbidden();
        $this->upload(self::HEADER."\nA,a@club.test,,,,Yes,,,")->assertForbidden();
    }
}
