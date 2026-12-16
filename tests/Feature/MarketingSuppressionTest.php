<?php

namespace Tests\Feature;

use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
use App\Models\User\Contact;
use App\Models\User\CrmOption;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Models\User\WorkspaceMember;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 21 Phase A2a: the suppression list (section 21.7) - an address, a
 * number or a contact no marketing reaches on a channel, and why; added in
 * Settings → Marketing, Loyalty and Engagement or from a contact's page,
 * taken off only with Remove Suppression and a reason, and kept - and each
 * contact's status on each channel (21.5), the list's entries first:
 * Invalid, Suppressed, Unsubscribed, then their consent.
 */
class MarketingSuppressionTest extends TestCase
{
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const LIST = '/api/v1/business-settings/marketing/suppressions';

    private User $user;

    private Workspace $business;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->offerSalesLite();
        Application::create(['app_key' => 'marketing', 'name' => 'Marketing', 'family_key' => 'marketing', 'edition' => 'full', 'category_id' => Application::sole()->category_id, 'sort_order' => 60, 'is_active' => true, 'status' => 'available'])
            ->packages()->attach(Package::pluck('id'));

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

    private function contact(string $name, array $details = []): int
    {
        return Contact::query()->create(['workspace_id' => $this->business->id, 'contact_type' => 'individual', 'role' => 'customer', 'name' => $name, 'is_active' => true, ...$details])->id;
    }

    private function given(int $contact, string $channel): void
    {
        $purpose = CrmOption::query()->where('workspace_id', $this->business->id)->where('kind', 'consent_purpose')->where('name', 'Newsletters')->value('id');
        $this->postJson("/api/v1/marketing/contacts/{$contact}/consents", ['purpose_id' => $purpose, 'channel' => $channel, 'status' => 'given', 'source' => 'web_form'])->assertCreated();
    }

    /** Contact $id's status on each channel, as their card shows it: [channel => status]. */
    private function statuses(int $id): array
    {
        return collect($this->getJson("/api/v1/marketing/contacts/{$id}/consents")->assertOk()->json('data.statuses'))->pluck('status', 'channel')->all();
    }

    /** The Overview's channels: [channel => [subscribed, unsubscribed, suppressed, invalid, not set]]. */
    private function channels(): array
    {
        return collect($this->getJson('/api/v1/marketing/overview')->assertOk()->json('data.channels'))
            ->mapWithKeys(fn (array $row) => [$row['channel'] => [$row['subscribed'], $row['unsubscribed'], $row['suppressed'], $row['invalid'], $row['not_set']]])->all();
    }

    private function add(array $data): TestResponse
    {
        return $this->postJson(self::LIST, ['reason' => 'blocked', ...$data]);
    }

    public function test_addresses_go_on_the_list_with_a_reason_and_come_off_only_with_one(): void
    {
        $karim = $this->contact('Karim Rahman', ['email' => 'karim@example.test']);

        $this->add(['channel' => 'email', 'address' => ' Karim@Example.TEST ', 'reason' => 'complaint', 'note' => 'Reported our newsletter as spam'])->assertCreated()
            ->assertJsonPath('message', 'Added to the suppression list.')
            ->assertJsonPath('data.address', 'karim@example.test')->assertJsonPath('data.reason', 'complaint')->assertJsonPath('data.contact', null);
        $this->add(['channel' => 'sms', 'address' => '+880 (1711) 000-111'])->assertCreated()->assertJsonPath('data.address', '+8801711000111');
        $this->assertTrue(ActivityLog::query()->where('description', 'Added karim@example.test to the suppression list for E-mail: Abuse Complaint')->exists());

        // One entry an address and channel; an e-mail must be one; push notifications are a contact's, from their page.
        $this->add(['channel' => 'email', 'address' => 'KARIM@example.test'])->assertUnprocessable()->assertJsonPath('errors.address.0', 'karim@example.test is on the suppression list for E-mail already.');
        $this->add(['channel' => 'email', 'address' => 'not-an-email'])->assertUnprocessable()->assertJsonPath('errors.address.0', 'Enter an e-mail address.');
        $this->add(['channel' => 'phone', 'address' => 'call me'])->assertUnprocessable()->assertJsonValidationErrors(['address']);
        $this->add(['channel' => 'push', 'address' => 'device'])->assertUnprocessable()->assertJsonValidationErrors(['channel']);
        $this->add(['channel' => 'email', 'address' => 'nadia@example.test', 'reason' => 'forgotten'])->assertUnprocessable()->assertJsonPath('errors.reason.0', 'Choose why it goes on the list.');

        // Listed the latest first; by channel and by search.
        $this->getJson(self::LIST)->assertOk()->assertJsonPath('pagination.total', 2)->assertJsonPath('data.0.channel', 'sms');
        $this->getJson(self::LIST.'?channel=email')->assertOk()->assertJsonPath('pagination.total', 1);
        $this->getJson(self::LIST.'?search=KARIM')->assertOk()->assertJsonPath('data.0.address', 'karim@example.test');

        // Taken off only with Remove Suppression, and a reason - kept, with it.
        $entry = $this->getJson(self::LIST.'?channel=email')->json('data.0.id');
        Sanctum::actingAs($this->member(['settings.view', 'marketing.marketing.view', 'marketing.settings.manage']));
        $this->getJson(self::LIST)->assertOk();
        $this->postJson(self::LIST."/{$entry}/remove", ['reason' => 'Asked us to write again'])->assertForbidden();
        Sanctum::actingAs($this->user);
        $this->postJson(self::LIST."/{$entry}/remove", ['reason' => ' '])->assertUnprocessable()->assertJsonPath('errors.reason.0', 'Say why it comes off the list: the reason is kept with it.');
        $this->postJson(self::LIST."/{$entry}/remove", ['reason' => 'Asked us to write again'])->assertOk()
            ->assertJsonPath('message', 'Taken off the suppression list.')->assertJsonPath('data.removal_reason', 'Asked us to write again');
        $this->postJson(self::LIST."/{$entry}/remove", ['reason' => 'Again'])->assertStatus(409);
        $this->assertTrue(ActivityLog::query()->where('description', 'Removed karim@example.test from the suppression list for E-mail: Asked us to write again')->exists());
        $this->getJson(self::LIST)->assertJsonPath('pagination.total', 1);
        $this->getJson(self::LIST.'?state=removed')->assertJsonPath('pagination.total', 1)->assertJsonPath('data.0.removed_by', $this->user->name);

        // Off it, it can go on again; while Marketing is off the list is read, and nothing changes.
        $this->add(['channel' => 'email', 'address' => 'karim@example.test'])->assertCreated();
        $this->postJson('/api/v1/apps/marketing/deactivate')->assertOk();
        $this->getJson(self::LIST)->assertOk()->assertJsonPath('pagination.total', 2);
        $this->add(['channel' => 'email', 'address' => 'nadia@example.test'])->assertForbidden();
        $this->assertSame('suppressed', $this->statuses($karim)['email']);
    }

    public function test_each_channel_stands_by_the_list_first_then_by_consent(): void
    {
        $karim = $this->contact('Karim Rahman', ['email' => 'karim@example.test', 'phone' => '+880 1711-000111']);
        $nadia = $this->contact('Nadia Islam', ['email' => 'nadia@example.test', 'alt_phone' => '01811 222333']);
        $rafiq = $this->contact('Rafiq Ahmed', ['email' => 'rafiq@example.test']);
        foreach ([$karim, $nadia] as $contact) {
            $this->given($contact, 'email');
            $this->given($contact, 'sms');
        }
        $this->assertSame(['email' => 'subscribed', 'sms' => 'subscribed', 'messaging' => 'not_set', 'push' => 'not_set', 'phone' => 'not_set'], $this->statuses($karim));

        // Karim's e-mail reported a complaint: Suppressed, though he agreed - one entry an address and channel; his number invalid for SMS.
        $this->add(['channel' => 'email', 'address' => 'karim@example.test', 'reason' => 'complaint'])->assertCreated();
        $this->add(['channel' => 'email', 'address' => 'KARIM@example.test ', 'reason' => 'bounced'])->assertUnprocessable();
        $this->add(['channel' => 'sms', 'address' => '+8801711000111', 'reason' => 'invalid'])->assertCreated();
        $this->assertSame(['email' => 'suppressed', 'sms' => 'invalid'], array_intersect_key($this->statuses($karim), ['email' => 1, 'sms' => 1]));

        // Nadia's alternative phone unsubscribed from SMS by hand: Unsubscribed, though she agreed.
        $this->add(['channel' => 'sms', 'address' => '01811-222-333', 'reason' => 'unsubscribed'])->assertCreated();
        $this->assertSame('unsubscribed', $this->statuses($nadia)['sms']);

        // From Rafiq's page: push notifications - for him, no address - and his e-mail, unsubscribed by phone, as his card shows.
        $card = $this->postJson("/api/v1/marketing/contacts/{$rafiq}/suppressions", ['channel' => 'push', 'reason' => 'legal'])->assertCreated()
            ->assertJsonPath('message', 'Added to the suppression list.');
        $this->assertSame('suppressed', collect($card->json('data.statuses'))->firstWhere('channel', 'push')['status']);
        $this->postJson("/api/v1/marketing/contacts/{$rafiq}/suppressions", ['channel' => 'email', 'reason' => 'unsubscribed', 'note' => 'Asked by phone'])->assertCreated();
        $this->postJson("/api/v1/marketing/contacts/{$rafiq}/suppressions", ['channel' => 'push', 'reason' => 'blocked'])->assertUnprocessable()
            ->assertJsonPath('errors.channel.0', 'Rafiq Ahmed is on the suppression list for Push Notifications already.');
        $this->getJson(self::LIST.'?search=Rafiq')->assertJsonPath('pagination.total', 2)->assertJsonPath('data.0.address', 'rafiq@example.test')
            ->assertJsonPath('data.1.address', null)->assertJsonPath('data.1.contact.name', 'Rafiq Ahmed');
        $this->assertSame('unsubscribed', $this->statuses($rafiq)['email']);

        // His new e-mail bounces: the entry for him still reaches him, and Invalid is the stronger.
        Contact::query()->whereKey($rafiq)->update(['email' => 'rafiq.ahmed@example.test']);
        $this->add(['channel' => 'email', 'address' => 'rafiq.ahmed@example.test', 'reason' => 'bounced'])->assertCreated();
        $this->assertSame('invalid', $this->statuses($rafiq)['email']);

        // The Overview: by e-mail only Nadia is reached; by SMS, no one.
        $this->getJson('/api/v1/marketing/overview')->assertOk()->assertJsonPath('data.contacts', 3)->assertJsonPath('data.marketing_contacts', 1);
        $this->assertSame([
            'email'     => [1, 0, 1, 1, 0],
            'sms'       => [0, 1, 0, 1, 1],
            'messaging' => [0, 0, 0, 0, 3],
            'push'      => [0, 0, 1, 0, 2],
            'phone'     => [0, 0, 0, 0, 3],
        ], $this->channels());

        // Taken off from Rafiq's page - with Remove Suppression - his push notifications are Not Set again.
        $push = collect($card->json('data.statuses'))->firstWhere('channel', 'push')['suppression']['id'];
        Sanctum::actingAs($this->member(['marketing.marketing.view', 'contacts.view', 'marketing.consent.manage']));
        $this->postJson("/api/v1/marketing/contacts/{$rafiq}/suppressions/{$push}/remove", ['reason' => 'Court order lifted'])->assertForbidden();
        $this->postJson("/api/v1/marketing/contacts/{$rafiq}/suppressions", ['channel' => 'messaging', 'reason' => 'blocked'])->assertCreated();
        Sanctum::actingAs($this->member(['marketing.marketing.view', 'contacts.view', 'marketing.suppression.remove']));
        $this->postJson("/api/v1/marketing/contacts/{$karim}/suppressions/{$push}/remove", ['reason' => 'Court order lifted'])->assertNotFound();
        $this->postJson("/api/v1/marketing/contacts/{$rafiq}/suppressions/{$push}/remove", ['reason' => 'Court order lifted'])->assertOk()
            ->assertJsonPath('message', 'Taken off the suppression list.');
        Sanctum::actingAs($this->user);
        $this->assertSame(['messaging' => 'suppressed', 'push' => 'not_set'], array_intersect_key($this->statuses($rafiq), ['messaging' => 1, 'push' => 1]));
    }

    public function test_a_merged_contacts_entries_go_with_them(): void
    {
        $karim = $this->contact('Karim Rahman', ['email' => 'karim@example.test']);
        $this->postJson("/api/v1/marketing/contacts/{$karim}/suppressions", ['channel' => 'push', 'reason' => 'blocked'])->assertCreated();
        $kept = $this->contact('Karim R.', ['email' => 'karim.r@example.test']);

        $this->postJson("/api/v1/contacts/{$kept}/merge", ['merged_id' => $karim])->assertOk();

        $this->assertSame('suppressed', $this->statuses($kept)['push']);
        $this->postJson("/api/v1/marketing/contacts/{$karim}/suppressions", ['channel' => 'email', 'reason' => 'blocked'])->assertStatus(409);
    }
}
