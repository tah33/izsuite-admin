<?php

namespace Tests\Feature;

use App\Models\Admin\Language;
use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
use App\Models\User\Contact;
use App\Models\User\CrmOption;
use App\Models\User\CustomerGroup;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Models\User\WorkspaceMember;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 21 Phase B2b: dynamic audiences (21.8) - the active contacts their
 * rules choose each time they are counted or listed: contact type, role,
 * the billing address's country and city, language, tags any or all,
 * customer group, the lead converted into them by its source, consent
 * status on a channel, birthday month. Their rules saved under Manage
 * Audiences, logged; a static audience has none, a dynamic one no hand-put
 * contacts; their preview counted as a static one's.
 */
class MarketingDynamicAudiencesTest extends TestCase
{
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const AUDIENCES = '/api/v1/marketing/audiences';

    private User $user;

    private Workspace $business;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->offerSalesLite();
        Application::create(['app_key' => 'marketing', 'name' => 'Marketing', 'family_key' => 'marketing', 'edition' => 'full', 'category_id' => Application::sole()->category_id, 'sort_order' => 60, 'is_active' => true, 'status' => 'available'])
            ->packages()->attach(Package::pluck('id'));
        Language::create(['name' => 'English', 'code' => 'en', 'native_name' => 'English', 'is_default' => true, 'is_active' => true]);
        Language::create(['name' => 'Bengali', 'code' => 'bn', 'native_name' => 'Bangla', 'is_default' => false, 'is_active' => true]);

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

    private function contact(string $name, array $details = [], ?Workspace $business = null): int
    {
        return Contact::query()->create(['workspace_id' => ($business ?? $this->business)->id, 'contact_type' => 'individual', 'role' => 'customer', 'name' => $name, 'is_active' => true, ...$details])->id;
    }

    private function dynamic(string $name, array $filters = []): int
    {
        return $this->postJson(self::AUDIENCES, ['name' => $name, 'type' => 'dynamic', 'filters' => $filters])->assertCreated()->json('data.id');
    }

    /** The names of the contacts audience $id chooses, by name. */
    private function chosen(int $id): array
    {
        return array_column($this->getJson(self::AUDIENCES."/{$id}/contacts")->assertOk()->json('data'), 'name');
    }

    /** Audience $id's rules set to $filters: the names it then chooses. */
    private function rules(int $id, array $filters): array
    {
        $this->putJson(self::AUDIENCES."/{$id}/filters", ['filters' => $filters])->assertOk();

        return $this->chosen($id);
    }

    /** Contact $contact's answer for Newsletters on $channel. */
    private function answer(int $contact, string $channel, string $status = 'given'): void
    {
        $purpose = CrmOption::query()->where('workspace_id', $this->business->id)->where('kind', 'consent_purpose')->where('name', 'Newsletters')->value('id');
        $this->postJson("/api/v1/marketing/contacts/{$contact}/consents", ['purpose_id' => $purpose, 'channel' => $channel, 'status' => $status, 'source' => 'web_form'])->assertCreated();
    }

    public function test_a_dynamic_audience_chooses_its_contacts_by_its_rules(): void
    {
        $karim = $this->contact('Karim Rahman', ['email' => 'karim@example.test', 'billing_country' => 'BD', 'billing_city' => 'Dhaka', 'preferred_language' => 'en', 'tags' => ['VIP', 'Wholesale'], 'birthday_day' => 15, 'birthday_month' => 3]);
        $nadia = $this->contact('Nadia Islam', ['role' => 'both', 'billing_country' => 'BD', 'billing_city' => ' dhaka ', 'preferred_language' => 'bn', 'tags' => ['vip'], 'birthday_day' => 2, 'birthday_month' => 4]);
        $rahim = $this->contact('Rahim Traders', ['contact_type' => 'business', 'role' => 'supplier', 'email' => 'orders@rahim.test', 'billing_country' => 'BD', 'billing_city' => 'Chittagong', 'preferred_language' => 'en', 'tags' => ['Wholesale']]);
        $salma = $this->contact('Salma Begum', ['email' => 'salma@example.test', 'billing_country' => 'IN', 'billing_city' => 'Kolkata', 'birthday_day' => 9, 'birthday_month' => 3]);
        $this->contact('Old Customer', ['billing_country' => 'BD', 'billing_city' => 'Dhaka', 'tags' => ['VIP'], 'is_active' => false]);
        $copy = $this->contact('Karim R.', ['billing_country' => 'BD', 'billing_city' => 'Dhaka', 'tags' => ['VIP']]);
        Contact::query()->whereKey($copy)->update(['merged_into_id' => $karim]);
        $this->contact('Elsewhere', ['billing_country' => 'BD', 'billing_city' => 'Dhaka', 'tags' => ['VIP']], $this->businessOf(User::factory()->create()));

        // Added dynamic with its rules, kept tidy: Dhaka - whatever its case - and VIP. The archived, the merged and another business's are never in.
        $id = $this->postJson(self::AUDIENCES, ['name' => 'Dhaka VIPs', 'type' => 'dynamic', 'filters' => ['countries' => ['BD'], 'cities' => [' DHAKA ', 'dhaka', ''], 'tags' => ['vip']]])->assertCreated()
            ->assertJsonPath('data.type', 'dynamic')->assertJsonPath('data.members_count', 2)
            ->assertJsonPath('data.filters', ['countries' => ['BD'], 'cities' => ['DHAKA'], 'tags' => ['vip'], 'tags_match' => 'any'])
            ->json('data.id');
        $this->assertTrue(ActivityLog::query()->where('description', 'Added audience Dhaka VIPs')->where('properties->type', 'dynamic')->exists());
        $this->assertSame(['Karim Rahman', 'Nadia Islam'], $this->chosen($id));
        $this->getJson(self::AUDIENCES."/{$id}/contacts")->assertJsonPath('data.0.added_at', null);
        $this->getJson(self::AUDIENCES)->assertJsonPath('data.0.members_count', 2)->assertJsonMissingPath('data.0.filters');

        // Each rule alone: no rules is every active contact.
        $this->assertSame(['Karim Rahman', 'Nadia Islam', 'Rahim Traders', 'Salma Begum'], $this->rules($id, []));
        $this->assertSame(['Rahim Traders'], $this->rules($id, ['contact_types' => ['business']]));
        $this->assertSame(['Karim Rahman', 'Nadia Islam', 'Salma Begum'], $this->rules($id, ['roles' => ['customer']]));
        $this->assertSame(['Nadia Islam', 'Rahim Traders'], $this->rules($id, ['roles' => ['supplier']]));
        $this->assertSame(['Salma Begum'], $this->rules($id, ['countries' => ['IN']]));
        $this->assertSame(['Nadia Islam'], $this->rules($id, ['languages' => ['bn']]));
        $this->assertSame(['Karim Rahman', 'Nadia Islam', 'Rahim Traders'], $this->rules($id, ['tags' => ['VIP', 'wholesale']]));
        $this->assertSame(['Karim Rahman'], $this->rules($id, ['tags' => ['VIP', 'wholesale'], 'tags_match' => 'all']));
        $this->assertSame(['Karim Rahman', 'Salma Begum'], $this->rules($id, ['birthday_months' => [3]]));

        // A customer group's contacts.
        $club = $this->postJson('/api/v1/marketing/customer-groups', ['name' => 'Birthday Club'])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/marketing/customer-groups/{$club}/contacts", ['contact_id' => $salma])->assertCreated();
        $this->assertSame(['Salma Begum'], $this->rules($id, ['customer_group_ids' => [$club]]));

        // Those converted from a lead with a source - a lead not converted counts for nothing.
        $fair  = $this->business->crmOptions()->create(['kind' => 'lead_source', 'name' => 'Trade Fair', 'position' => 90, 'is_active' => true])->id;
        $lead  = fn (string $status, ?int $contact) => DB::table('crm_leads')->insert(['workspace_id' => $this->business->id, 'name' => 'A lead', 'source_id' => $fair, 'status' => $status, 'contact_id' => $contact, 'created_at' => now(), 'updated_at' => now()]);
        $lead('converted', $rahim);
        $lead('qualified', $nadia);
        $this->assertSame(['Rahim Traders'], $this->rules($id, ['lead_source_ids' => [$fair]]));

        // Consent on a channel, as the Overview counts it: Not Set is everyone else.
        $this->answer($karim, 'email');
        $this->answer($salma, 'email');
        $this->answer($rahim, 'email', 'refused');
        $this->assertSame(['Karim Rahman', 'Salma Begum'], $this->rules($id, ['consent' => ['channel' => 'email', 'statuses' => ['subscribed']]]));
        $this->assertSame(['Nadia Islam'], $this->rules($id, ['consent' => ['channel' => 'email', 'statuses' => ['not_set']]]));
        $this->assertSame(['Nadia Islam', 'Rahim Traders'], $this->rules($id, ['consent' => ['channel' => 'email', 'statuses' => ['not_set', 'unsubscribed']]]));
        $this->assertSame(['Karim Rahman', 'Nadia Islam', 'Rahim Traders', 'Salma Begum'], $this->rules($id, ['consent' => ['channel' => 'sms', 'statuses' => ['not_set']]]));

        // Rules together: every one.
        $this->assertSame(['Karim Rahman'], $this->rules($id, ['roles' => ['customer'], 'countries' => ['BD'], 'consent' => ['channel' => 'email', 'statuses' => ['subscribed']], 'birthday_months' => [3]]));
        $this->assertTrue(ActivityLog::query()->where('description', 'Changed the rules of audience Dhaka VIPs')->exists());

        // A group deleted since chooses no one, rather than everyone.
        $this->rules($id, ['customer_group_ids' => [$club]]);
        $this->deleteJson("/api/v1/marketing/customer-groups/{$club}")->assertOk();
        $this->assertSame([], $this->chosen($id));
        $this->getJson(self::AUDIENCES."/{$id}")->assertJsonPath('data.members_count', 0)->assertJsonPath('data.filters.customer_group_ids', [$club]);
    }

    public function test_rules_are_checked_and_only_a_dynamic_audience_has_them(): void
    {
        $karim  = $this->contact('Karim Rahman');
        $id     = $this->dynamic('Everyone');
        $static = $this->postJson(self::AUDIENCES, ['name' => 'Hand Picked'])->assertCreated()->assertJsonPath('data.type', 'static')->assertJsonPath('data.filters', null)->json('data.id');
        $other  = $this->businessOf(User::factory()->create());
        $theirs = CustomerGroup::query()->create(['workspace_id' => $other->id, 'name' => 'Theirs'])->id;
        $put    = fn (array $filters) => $this->putJson(self::AUDIENCES."/{$id}/filters", ['filters' => $filters]);

        $put(['customer_group_ids' => [$theirs]])->assertUnprocessable()->assertJsonPath('errors', ['filters.customer_group_ids.0' => ['Choose one of your customer groups.']]);
        $put(['countries' => ['XX']])->assertUnprocessable()->assertJsonValidationErrors(['filters.countries.0' => 'Choose a country from the list.']);
        $put(['languages' => ['fr']])->assertUnprocessable()->assertJsonValidationErrors(['filters.languages.0' => 'Choose a language from the list.']);
        $put(['consent' => ['channel' => 'email']])->assertUnprocessable()->assertJsonValidationErrors(['filters.consent.statuses' => 'Choose at least one consent status.']);
        $put(['consent' => ['channel' => 'fax', 'statuses' => ['maybe']]])->assertUnprocessable()
            ->assertJsonValidationErrors(['filters.consent.channel' => 'Choose a channel from the list.', 'filters.consent.statuses.0' => 'Choose a consent status from the list.']);
        $put(['birthday_months' => [13]])->assertUnprocessable()->assertJsonValidationErrors(['filters.birthday_months.0' => 'Choose a month from the list.']);
        $put(['roles' => ['both']])->assertUnprocessable()->assertJsonValidationErrors(['filters.roles.0' => 'Choose customers or suppliers.']);
        $this->putJson(self::AUDIENCES."/{$id}/filters", [])->assertUnprocessable()->assertJsonPath('errors.filters.0', 'Choose the rules, or none.');
        $this->postJson(self::AUDIENCES, ['name' => 'Odd', 'type' => 'smart'])->assertUnprocessable()->assertJsonPath('errors.type.0', 'Choose static or dynamic.');

        // Saved as kept: values once and in order, an empty rule left out, the consent's statuses in the Overview's order.
        $put(['contact_types' => ['individual', 'individual'], 'roles' => [], 'birthday_months' => [12, 3, 3], 'tags' => ['B2B', 'b2b', ' Retail '], 'tags_match' => 'all', 'consent' => ['channel' => 'email', 'statuses' => ['not_set', 'subscribed']]])
            ->assertOk()->assertJsonPath('message', 'Rules saved.')
            ->assertJsonPath('data.filters', ['contact_types' => ['individual'], 'tags' => ['B2B', 'Retail'], 'tags_match' => 'all', 'consent' => ['channel' => 'email', 'statuses' => ['subscribed', 'not_set']], 'birthday_months' => [3, 12]]);
        $this->assertSame(['contact_types' => ['individual'], 'tags' => ['B2B', 'Retail'], 'tags_match' => 'all', 'consent' => ['channel' => 'email', 'statuses' => ['subscribed', 'not_set']], 'birthday_months' => [3, 12]], ActivityLog::query()->where('description', 'Changed the rules of audience Everyone')->sole()->properties['after']);
        $put([])->assertOk()->assertJsonPath('data.filters', []);
        $this->assertStringContainsString('"filters":{}', $this->getJson(self::AUDIENCES."/{$id}")->getContent());

        // Renamed, it stays dynamic, its rules kept; a static audience has no rules; a dynamic one no contacts put in by hand.
        $put(['contact_types' => ['business']])->assertOk();
        $this->putJson(self::AUDIENCES."/{$id}", ['name' => 'Businesses', 'type' => 'static'])->assertOk()
            ->assertJsonPath('data.type', 'dynamic')->assertJsonPath('data.filters', ['contact_types' => ['business']]);
        $this->putJson(self::AUDIENCES."/{$static}/filters", ['filters' => ['contact_types' => ['business']]])->assertUnprocessable()
            ->assertJsonPath('errors.filters.0', 'A static audience has no rules: put its contacts in by hand.');
        $this->postJson(self::AUDIENCES."/{$id}/contacts", ['contact_id' => $karim])->assertUnprocessable()
            ->assertJsonPath('errors.contact_id.0', 'This audience chooses its contacts by its rules: change them instead.');
        $this->deleteJson(self::AUDIENCES."/{$id}/contacts/{$karim}")->assertUnprocessable();
    }

    public function test_the_preview_permissions_and_marketing_off(): void
    {
        $karim = $this->contact('Karim Rahman', ['email' => 'karim@example.test', 'phone' => '+8801711000001']);
        $copy  = $this->contact('Karim R.', ['email' => 'KARIM@example.test']);
        $nadia = $this->contact('Nadia Islam', ['email' => 'nadia@example.test', 'role' => 'supplier']);
        $this->contact('Old Customer', ['email' => 'old@example.test', 'is_active' => false]);
        foreach ([$karim, $copy, $nadia] as $contact) {
            $this->answer($contact, 'email');
        }
        $fair = $this->business->crmOptions()->create(['kind' => 'lead_source', 'name' => 'Trade Fair', 'position' => 90, 'is_active' => false])->id;
        $club = $this->postJson('/api/v1/marketing/customer-groups', ['name' => 'Birthday Club'])->assertCreated()->json('data.id');
        $id   = $this->dynamic('Customers', ['roles' => ['customer']]);

        // Its preview counts the contacts its rules choose, all active - the two copies' one address once.
        $preview = $this->getJson(self::AUDIENCES."/{$id}/preview")->assertOk();
        $this->assertSame(2, $preview->json('data.contacts'));
        $this->assertSame(2, $preview->json('data.active'));
        $this->assertSame(['channel' => 'email', 'eligible' => 1, 'subscribed' => 2, 'pending' => 0, 'unsubscribed' => 0, 'suppressed' => 0, 'invalid' => 0, 'not_set' => 0], $preview->json('data.channels.0'));

        // What the rules pick from: the business's groups and lead sources, one turned off too.
        $options = $this->getJson(self::AUDIENCES.'/filter-options')->assertOk();
        $this->assertSame([['id' => $club, 'name' => 'Birthday Club']], $options->json('data.customer_groups'));
        $this->assertContains(['id' => $fair, 'name' => 'Trade Fair', 'is_active' => false], $options->json('data.lead_sources'));

        // View Marketing sees them; their rules take Manage Audiences.
        Sanctum::actingAs($this->member(['marketing.marketing.view', 'contacts.view']));
        $this->getJson(self::AUDIENCES."/{$id}")->assertOk()->assertJsonPath('data.filters', ['roles' => ['customer']]);
        $this->getJson(self::AUDIENCES."/{$id}/contacts")->assertOk();
        $this->getJson(self::AUDIENCES.'/filter-options')->assertOk();
        $this->putJson(self::AUDIENCES."/{$id}/filters", ['filters' => []])->assertForbidden();
        Sanctum::actingAs($this->member(['contacts.view']));
        $this->getJson(self::AUDIENCES.'/filter-options')->assertForbidden();
        Sanctum::actingAs($this->member(['marketing.marketing.view', 'contacts.view', 'marketing.audiences.manage']));
        $this->putJson(self::AUDIENCES."/{$id}/filters", ['filters' => ['roles' => ['supplier']]])->assertOk()->assertJsonPath('data.members_count', 1);
        Sanctum::actingAs($this->user);

        // Marketing off: still seen and previewed, its rules no longer changed.
        $this->postJson('/api/v1/apps/marketing/deactivate')->assertOk();
        $this->getJson(self::AUDIENCES."/{$id}/preview")->assertOk()->assertJsonPath('data.contacts', 1);
        $this->putJson(self::AUDIENCES."/{$id}/filters", ['filters' => []])->assertForbidden();
    }
}
