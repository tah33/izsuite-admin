<?php

namespace Tests\Feature;

use App\Models\Admin\Language;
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
 * Doc 21 Phase A1: Marketing turned on - Settings → Marketing, Loyalty and
 * Engagement (the sender, the reply-to and the default language, each the
 * business's own where left empty, and the consent purposes, one list with
 * CRM's), a contact's consent by purpose and channel - push notifications
 * among them - with the statement agreed to and its region (21.6), and the
 * Overview's marketing contacts, each channel Subscribed, Unsubscribed or
 * Not Set (21.5).
 */
class MarketingConsentTest extends TestCase
{
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const SETTINGS = '/api/v1/business-settings/marketing';

    private User $user;

    private Workspace $business;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        Language::create(['name' => 'English', 'code' => 'en', 'native_name' => 'English', 'is_default' => true, 'is_active' => true]);
        Language::create(['name' => 'Bengali', 'code' => 'bn', 'native_name' => 'বাংলা', 'is_default' => false, 'is_active' => true]);

        $this->offerSalesLite();
        $category = Application::sole()->category_id;

        foreach (['crm' => 'CRM', 'marketing' => 'Marketing'] as $key => $name) {
            Application::create(['app_key' => $key, 'name' => $name, 'family_key' => $key, 'edition' => 'full', 'category_id' => $category, 'sort_order' => 60, 'is_active' => true, 'status' => 'available'])
                ->packages()->attach(Package::pluck('id'));
        }

        $this->travelTo(Carbon::parse('2026-11-20 06:00:00', 'UTC'));
        $this->user     = $this->signIn();
        $this->business = $this->businessOf($this->user);
        $this->business->businessSetting()->create([
            'user_id' => $this->user->id, 'business_name' => 'Main Business', 'language' => 'en', 'country' => 'BD', 'state' => 'Dhaka', 'email' => 'hello@main.test',
            'city'    => 'Dhaka', 'zip_code' => '1207', 'address_line_1' => 'Road 1', 'timezone' => 'Asia/Dhaka', 'stock_accounting_method' => 'fifo',
        ]);
        $this->postJson('/api/v1/apps/marketing/activate')->assertOk();
        // Read once, the consent purposes - CRM's list - start with izSuite's five.
        $this->getJson(self::SETTINGS.'/purposes')->assertOk();
    }

    /** A member whose role holds $permissions. */
    private function member(array $permissions): User
    {
        $user = User::factory()->create();
        $role = $this->business->roles()->create(['name' => 'Role '.$user->id, 'permissions' => $permissions]);
        $this->business->members()->create(['user_id' => $user->id, 'status' => 'active', 'role_id' => $role->id, 'location_access' => WorkspaceMember::ALL_LOCATIONS]);

        return $user;
    }

    private function contact(string $name, bool $active = true): int
    {
        return Contact::query()->create(['workspace_id' => $this->business->id, 'contact_type' => 'individual', 'role' => 'customer', 'name' => $name, 'is_active' => $active])->id;
    }

    private function purpose(string $name): int
    {
        return CrmOption::query()->where('workspace_id', $this->business->id)->where('kind', 'consent_purpose')->where('name', $name)->value('id');
    }

    /** An answer for contact $id, through Marketing: given by e-mail on the web form unless $data says otherwise. */
    private function answer(int $id, string $purpose, array $data = []): TestResponse
    {
        return $this->postJson("/api/v1/marketing/contacts/{$id}/consents", ['purpose_id' => $this->purpose($purpose), 'channel' => 'email', 'status' => 'given', 'source' => 'web_form', ...$data]);
    }

    /** The Overview's channels: [channel => [subscribed, unsubscribed, not set]]. */
    private function channels(): array
    {
        $overview = $this->getJson('/api/v1/marketing/overview')->assertOk();

        return collect($overview->json('data.channels'))->mapWithKeys(fn (array $row) => [$row['channel'] => [$row['subscribed'], $row['unsubscribed'], $row['not_set']]])->all();
    }

    public function test_marketing_comes_on_with_its_settings_and_the_consent_purposes_crm_shares(): void
    {
        // Nothing saved: the business's own name, e-mail and language stand.
        $this->getJson(self::SETTINGS)->assertOk()->assertExactJson(['data' => [
            'sender_name' => null, 'reply_to' => null, 'default_language' => null, 'confirm_opt_in' => false, 'campaign_approval' => false,
            // Phase D1: opens and clicks tracked, and a 7-day attribution period, until changed.
            'track_opens' => true, 'track_clicks' => true, 'attribution_days' => 7,
            'defaults'    => ['sender_name' => 'Main Business', 'reply_to' => 'hello@main.test', 'default_language' => 'en'],
        ]]);

        $this->putJson(self::SETTINGS, ['sender_name' => 'Not an e-mail', 'reply_to' => 'offers', 'default_language' => 'xx', 'confirm_opt_in' => 'maybe'])->assertUnprocessable()->assertJsonValidationErrors([
            'reply_to'         => 'Enter the e-mail address replies go to, or leave it empty for the business\'s own.',
            'default_language' => 'Choose one of the languages izSuite offers.',
            'confirm_opt_in'   => 'Choose whether consent given online waits for the customer to confirm it.',
        ]);

        $this->putJson(self::SETTINGS, ['sender_name' => ' Main Deals ', 'reply_to' => 'offers@main.test', 'default_language' => 'bn'])->assertOk()
            ->assertJsonPath('message', 'Marketing settings saved.')
            ->assertJsonPath('data.sender_name', 'Main Deals')->assertJsonPath('data.reply_to', 'offers@main.test')->assertJsonPath('data.default_language', 'bn');
        $log = ActivityLog::query()->where('description', 'Updated the Marketing, Loyalty and Engagement settings')->sole();
        $this->assertSame(['sender_name', 'reply_to', 'default_language'], array_column($log->properties['changes'], 'setting'));

        // Emptied, the business's own again.
        $this->putJson(self::SETTINGS, ['sender_name' => '', 'reply_to' => null, 'default_language' => null])->assertOk()->assertJsonPath('data.sender_name', null);

        // The consent purposes: CRM's list, started here - izSuite's five first.
        $purposes = $this->getJson(self::SETTINGS.'/purposes')->assertOk();
        $this->assertSame(['Promotions and Offers', 'Newsletters', 'Product Updates', 'Events and Invitations', 'Feedback and Surveys'], array_column($purposes->json('data'), 'name'));

        // Added as a consent purpose whatever kind is sent; a name the list has is refused.
        $added = $this->postJson(self::SETTINGS.'/purposes', ['name' => 'Loyalty News', 'kind' => 'lead_source'])->assertCreated()->json('data.id');
        $this->assertSame('consent_purpose', CrmOption::query()->findOrFail($added)->kind);
        $this->postJson(self::SETTINGS.'/purposes', ['name' => 'Newsletters'])->assertUnprocessable()->assertJsonValidationErrors(['name']);
        $this->putJson(self::SETTINGS."/purposes/{$added}", ['name' => 'Loyalty Club News', 'is_active' => false])->assertOk()->assertJsonPath('data.name', 'Loyalty Club News')->assertJsonPath('data.is_active', false);

        // Another of CRM's lists is not reached from here; izSuite's own purposes are switched off, not deleted.
        $source = CrmOption::query()->where('workspace_id', $this->business->id)->where('kind', 'lead_source')->value('id');
        $this->putJson(self::SETTINGS."/purposes/{$source}", ['name' => 'Renamed'])->assertNotFound();
        $this->deleteJson(self::SETTINGS."/purposes/{$source}")->assertNotFound();
        $this->deleteJson(self::SETTINGS.'/purposes/'.$this->purpose('Newsletters'))->assertStatus(409);
        $this->deleteJson(self::SETTINGS."/purposes/{$added}")->assertOk()->assertJsonPath('message', 'Consent purpose deleted.');

        // CRM, turned on, reads the same list.
        $this->postJson('/api/v1/apps/crm/activate')->assertOk();
        $this->assertSame($purposes->json('data.*.id'), collect($this->getJson('/api/v1/business-settings/crm')->assertOk()->json('data.lists.consent_purpose'))->pluck('id')->all());
    }

    public function test_a_contacts_consent_is_kept_by_purpose_and_channel_and_the_overview_says_how_each_channel_stands(): void
    {
        $karim = $this->contact('Karim Rahman');
        $nadia = $this->contact('Nadia Islam');
        $rafiq = $this->contact('Rafiq Ahmed');
        $this->contact('Old Customer', active: false);

        // Nothing answered: every channel Not Set for the three active contacts.
        $this->getJson('/api/v1/marketing/overview')->assertOk()->assertJsonPath('data.contacts', 3)->assertJsonPath('data.marketing_contacts', 0);
        $this->assertSame(['email' => [0, 0, 3], 'sms' => [0, 0, 3], 'messaging' => [0, 0, 3], 'push' => [0, 0, 3], 'phone' => [0, 0, 3]], $this->channels());

        // Karim: newsletters by e-mail, with the statement and region (21.6), and promotions by push; Nadia refuses newsletters by e-mail;
        // Rafiq: promotions by SMS, to 1 Dec.
        $this->answer($karim, 'Newsletters', ['statement' => 'Newsletter sign-up form, version 2', 'region' => 'Bangladesh'])
            ->assertCreated()->assertJsonPath('data.consents.0.statement', 'Newsletter sign-up form, version 2')->assertJsonPath('data.consents.0.region', 'Bangladesh');
        $this->answer($karim, 'Promotions and Offers', ['channel' => 'push', 'source' => 'in_person'])->assertCreated();
        $this->answer($nadia, 'Newsletters', ['status' => 'refused'])->assertCreated();
        $this->answer($rafiq, 'Promotions and Offers', ['channel' => 'sms', 'expires_on' => '2026-12-01'])->assertCreated();
        $this->answer($rafiq, 'Promotions and Offers', ['channel' => 'fax'])->assertUnprocessable()->assertJsonValidationErrors(['channel']);
        $this->answer($rafiq, 'Promotions and Offers', ['statement' => str_repeat('x', 501)])->assertUnprocessable()->assertJsonValidationErrors(['statement']);
        $this->assertTrue(ActivityLog::query()->where('description', 'Recorded marketing consent given for "Promotions and Offers" by push notifications')->exists());

        $this->getJson('/api/v1/marketing/overview')->assertOk()->assertJsonPath('data.marketing_contacts', 2);
        $this->assertSame(['email' => [1, 1, 1], 'sms' => [1, 0, 2], 'messaging' => [0, 0, 3], 'push' => [1, 0, 2], 'phone' => [0, 0, 3]], $this->channels());

        // 5 Dec: Rafiq's consent expired after 1 Dec - Not Set, not Unsubscribed.
        $this->travelTo(Carbon::parse('2026-12-05 06:00:00', 'UTC'));
        $this->getJson('/api/v1/marketing/overview')->assertOk()->assertJsonPath('data.marketing_contacts', 1);
        $this->assertSame([0, 0, 3], $this->channels()['sms']);

        // Karim withdraws newsletters by e-mail: Unsubscribed there, still reached by push.
        $consent = collect($this->getJson("/api/v1/marketing/contacts/{$karim}/consents")->assertOk()->json('data.consents'))->firstWhere('channel', 'email')['id'];
        $this->postJson("/api/v1/marketing/contacts/{$karim}/consents/{$consent}/withdraw", ['note' => 'Asked by phone'])->assertOk();
        $this->getJson('/api/v1/marketing/overview')->assertOk()->assertJsonPath('data.marketing_contacts', 1);
        $this->assertSame([0, 2, 1], $this->channels()['email']);
    }

    public function test_marketing_follows_its_permissions_and_is_read_only_while_off(): void
    {
        $karim = $this->contact('Karim Rahman');

        // Seeing Marketing and the contact shows the consent; changing it needs Manage Consent.
        Sanctum::actingAs($this->member(['marketing.marketing.view', 'contacts.view']));
        $this->getJson('/api/v1/marketing/overview')->assertOk();
        $this->getJson("/api/v1/marketing/contacts/{$karim}/consents")->assertOk();
        $this->answer($karim, 'Newsletters')->assertForbidden();
        $this->getJson(self::SETTINGS)->assertForbidden();

        Sanctum::actingAs($this->member(['marketing.marketing.view', 'contacts.view', 'marketing.consent.manage']));
        $this->answer($karim, 'Newsletters')->assertCreated();

        // CRM's own consent routes wait for CRM.
        Sanctum::actingAs($this->user);
        $this->getJson("/api/v1/crm/contacts/{$karim}/consents")->assertForbidden();

        // Off: what it holds is still read, and nothing changes.
        $this->postJson('/api/v1/apps/marketing/deactivate')->assertOk();
        $this->getJson('/api/v1/marketing/overview')->assertOk()->assertJsonPath('data.marketing_contacts', 1);
        $this->answer($karim, 'Promotions and Offers')->assertForbidden();
        $this->putJson(self::SETTINGS, ['sender_name' => 'Main Deals', 'reply_to' => null, 'default_language' => null])->assertForbidden();
    }
}
