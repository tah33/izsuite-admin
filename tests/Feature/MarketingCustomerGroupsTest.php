<?php

namespace Tests\Feature;

use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
use App\Models\User\Audience;
use App\Models\User\CatalogCollection;
use App\Models\User\CatalogProduct;
use App\Models\User\Contact;
use App\Models\User\LoyaltyCoupon;
use App\Models\User\LoyaltyProgramme;
use App\Models\User\MarketingJourney;
use App\Models\User\PriceList;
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
 * Doc 21 Phase B1: customer groups - named groups of the business's
 * contacts, a contact in any number of them, which audiences filter by
 * (21.8) - made, filled and deleted under Manage Audiences, seen with View
 * Marketing, moved by a merge, in the business data export, and kept read
 * only while Marketing is off; and an individual's birthday, the year
 * optional.
 */
class MarketingCustomerGroupsTest extends TestCase
{
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const GROUPS = '/api/v1/marketing/customer-groups';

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

    private function group(string $name, ?string $description = null): int
    {
        return $this->postJson(self::GROUPS, ['name' => $name, 'description' => $description])->assertCreated()->json('data.id');
    }

    private function logged(string $description): bool
    {
        return ActivityLog::query()->where('description', $description)->exists();
    }

    /** The names of the groups contact $id is in, as their page shows them. */
    private function groupsOf(int $id): array
    {
        return array_column($this->getJson("/api/v1/marketing/contacts/{$id}/customer-groups")->assertOk()->json('data'), 'name');
    }

    public function test_groups_are_made_filled_renamed_and_deleted(): void
    {
        $karim = $this->contact('Karim Rahman', ['email' => 'karim@example.test']);
        $nadia = $this->contact('Nadia Islam', ['phone' => '+8801711000002']);

        // Made, with a description; a name is unique whatever its case.
        $this->postJson(self::GROUPS, ['name' => ' VIP ', 'description' => 'Our best customers'])->assertCreated()
            ->assertExactJson(['message' => 'Customer group added.', 'data' => ['id' => 1, 'name' => 'VIP', 'description' => 'Our best customers', 'members_count' => 0]]);
        $this->assertTrue($this->logged('Added customer group VIP'));
        $this->postJson(self::GROUPS, ['name' => 'vip'])->assertUnprocessable()->assertJsonPath('errors.name.0', 'A customer group named vip exists already.');
        $this->postJson(self::GROUPS, ['name' => ''])->assertUnprocessable()->assertJsonPath('errors.name.0', 'Give the group a name.');
        $this->postJson(self::GROUPS, ['name' => str_repeat('a', 101)])->assertUnprocessable()->assertJsonPath('errors.name.0', 'A group\'s name can be at most 100 characters.');
        $wholesale = $this->group('Wholesale');

        // Contacts put in from the group's page: each once, the business's own, not one merged into another.
        $this->postJson(self::GROUPS.'/1/contacts', ['contact_id' => $karim])->assertCreated()
            ->assertJsonPath('message', 'Added to the group.')->assertJsonPath('data.members_count', 1);
        $this->assertTrue($this->logged('Added Karim Rahman to customer group VIP'));
        $this->assertEquals($karim, ActivityLog::query()->where('description', 'Added Karim Rahman to customer group VIP')->value('model_id'));
        $this->postJson(self::GROUPS.'/1/contacts', ['contact_id' => $karim])->assertUnprocessable()->assertJsonPath('errors.contact_id.0', 'Karim Rahman is in this group already.');
        $other = $this->contact('Someone Else', [], $this->businessOf(User::factory()->create()));
        $this->postJson(self::GROUPS.'/1/contacts', ['contact_id' => $other])->assertUnprocessable()->assertJsonPath('errors.contact_id.0', 'Choose one of your contacts.');
        $merged = $this->contact('Karim R.', ['merged_into_id' => $karim, 'is_active' => false]);
        Contact::query()->whereKey($merged)->update(['merged_into_id' => $karim]);
        $this->postJson(self::GROUPS.'/1/contacts', ['contact_id' => $merged])->assertUnprocessable()->assertJsonPath('errors.contact_id.0', 'Karim R. was merged into another contact: add that one.');
        $this->postJson(self::GROUPS.'/1/contacts', ['contact_id' => $nadia])->assertCreated()->assertJsonPath('data.members_count', 2);
        $this->postJson(self::GROUPS.'/99/contacts', ['contact_id' => $nadia])->assertNotFound();

        // Listed by name with their counts, and searched.
        $this->getJson(self::GROUPS)->assertOk()->assertExactJson(['data' => [
            ['id' => 1, 'name' => 'VIP', 'description' => 'Our best customers', 'members_count' => 2],
            ['id' => $wholesale, 'name' => 'Wholesale', 'description' => null, 'members_count' => 0],
        ]]);
        $this->assertSame(['Wholesale'], array_column($this->getJson(self::GROUPS.'?search=whole')->json('data'), 'name'));
        $this->getJson(self::GROUPS.'/1')->assertOk()->assertJsonPath('data.members_count', 2);

        // A group's contacts, by name, with when each was added - and searched.
        $members = $this->getJson(self::GROUPS.'/1/contacts')->assertOk();
        $this->assertSame(['Karim Rahman', 'Nadia Islam'], array_column($members->json('data'), 'name'));
        $this->assertSame(['id' => $karim, 'name' => 'Karim Rahman', 'email' => 'karim@example.test', 'phone' => null, 'contact_type' => 'individual', 'is_active' => true, 'added_at' => '2026-11-20T06:00:00+00:00'], $members->json('data.0'));
        $this->assertSame(2, $members->json('pagination.total'));
        $this->assertSame(['Nadia Islam'], array_column($this->getJson(self::GROUPS.'/1/contacts?search=0171100')->json('data'), 'name'));

        // Renamed: logged as such; saved unchanged, logged with no fields - as a contact is.
        $this->putJson(self::GROUPS.'/1', ['name' => 'VIP Customers', 'description' => 'Our best customers'])->assertOk()
            ->assertJsonPath('message', 'Customer group saved.')->assertJsonPath('data.name', 'VIP Customers');
        $this->assertTrue($this->logged('Renamed customer group VIP to VIP Customers'));
        $this->putJson(self::GROUPS.'/1', ['name' => 'Wholesale'])->assertUnprocessable()->assertJsonPath('errors.name.0', 'A customer group named Wholesale exists already.');
        $this->putJson(self::GROUPS.'/1', ['name' => 'VIP Customers', 'description' => 'Our best customers'])->assertOk();
        $this->assertSame([], ActivityLog::query()->where('description', 'Updated customer group VIP Customers')->sole()->properties['fields']);

        // A contact's own groups, from their page: put in those ticked, taken out of the rest.
        $this->assertSame(['VIP Customers'], $this->groupsOf($karim));
        $this->putJson("/api/v1/marketing/contacts/{$karim}/customer-groups", ['group_ids' => [$wholesale]])->assertOk()
            ->assertExactJson(['message' => 'Customer groups saved.', 'data' => [['id' => $wholesale, 'name' => 'Wholesale']]]);
        $this->assertTrue($this->logged('Removed Karim Rahman from customer group VIP Customers'));
        $this->assertTrue($this->logged('Added Karim Rahman to customer group Wholesale'));
        $foreign = DB::table('customer_groups')->insertGetId(['workspace_id' => $this->businessOf(User::factory()->create())->id, 'name' => 'Theirs', 'created_at' => now(), 'updated_at' => now()]);
        $this->putJson("/api/v1/marketing/contacts/{$karim}/customer-groups", ['group_ids' => [$foreign]])->assertUnprocessable()->assertJsonPath('errors', ['group_ids.0' => ['Choose one of your customer groups.']]);
        $this->putJson("/api/v1/marketing/contacts/{$karim}/customer-groups", [])->assertUnprocessable()->assertJsonPath('errors.group_ids.0', 'Choose the groups, or none.');
        $this->putJson("/api/v1/marketing/contacts/{$merged}/customer-groups", ['group_ids' => []])->assertStatus(409);
        $this->getJson("/api/v1/marketing/contacts/{$other}/customer-groups")->assertNotFound();

        // Taken out from the group's page - once.
        $this->deleteJson(self::GROUPS."/1/contacts/{$nadia}")->assertOk()->assertJsonPath('message', 'Taken out of the group.')->assertJsonPath('data.members_count', 0);
        $this->assertTrue($this->logged('Removed Nadia Islam from customer group VIP Customers'));
        $this->deleteJson(self::GROUPS."/1/contacts/{$nadia}")->assertNotFound();

        // Deleted: its contacts stay, out of it.
        $this->deleteJson(self::GROUPS."/{$wholesale}")->assertOk()->assertExactJson(['message' => 'Customer group deleted. Its contacts stay as they were.']);
        $this->assertTrue($this->logged('Deleted customer group Wholesale (1 contact was in it)'));
        $this->assertSame([], $this->groupsOf($karim));
        $this->assertDatabaseHas('contacts', ['id' => $karim]);
        $this->getJson(self::GROUPS."/{$wholesale}")->assertNotFound();
    }

    /** Doc 21 Phase K1: what a group's Delete dialog says uses it - those done with left out. */
    public function test_what_uses_a_group_is_counted_for_its_delete_dialog(): void
    {
        $trade = $this->group('Trade');
        $other = $this->group('Other');
        $none  = ['price_lists' => 0, 'products' => 0, 'collections' => 0, 'programmes' => 0, 'coupons' => 0, 'audiences' => 0, 'journeys' => 0];
        $this->getJson(self::GROUPS."/{$trade}/uses")->assertOk()->assertExactJson(['data' => $none]);

        $made = fn (string $model, array $fields) => $model::query()->forceCreate(['workspace_id' => $this->business->id, 'name' => 'For Trade', ...$fields]);
        $made(PriceList::class, ['currency' => 'USD', 'all_customers' => false])->groups()->attach([$trade, $other]);
        $made(PriceList::class, ['name' => 'Off', 'currency' => 'USD', 'is_active' => false, 'all_customers' => false])->groups()->attach($trade);
        $made(PriceList::class, ['name' => 'Not theirs', 'currency' => 'USD', 'all_customers' => false])->groups()->attach($other);
        foreach (['published', 'archived'] as $status) {
            $item = $this->business->items()->create(['type' => 'physical', 'unit' => 'Piece', 'usage' => 'sales', 'name' => "Mug {$status}"]);
            CatalogProduct::query()->forceCreate(['workspace_id' => $this->business->id, 'item_id' => $item->id, 'title' => $item->name, 'slug' => "mug-{$status}", 'status' => $status, 'visibility' => 'groups'])->groups()->attach($trade);
        }
        $made(CatalogCollection::class, ['slug' => 'for-trade', 'kind' => 'customer_group'])->groups()->attach([$trade, $other]);
        $made(LoyaltyProgramme::class, ['points_name' => 'Points', 'status' => 'active', 'all_customers' => false, 'channels' => ['sales']])->groups()->attach($trade);
        $made(LoyaltyProgramme::class, ['points_name' => 'Points', 'status' => 'ended', 'all_customers' => false, 'channels' => ['sales']])->groups()->attach($trade);
        $made(LoyaltyCoupon::class, ['code' => 'TRADE-10', 'discount_type' => 'percentage', 'discount_value' => 10, 'all_customers' => false, 'channels' => ['sales']])->groups()->attach($trade);
        $made(Audience::class, ['type' => 'dynamic', 'filters' => ['customer_group_ids' => [$other, $trade]]]);
        $made(Audience::class, ['name' => 'Others', 'type' => 'dynamic', 'filters' => ['customer_group_ids' => [$other]]]);
        $made(MarketingJourney::class, ['trigger' => 'new_contact', 'status' => 'active'])->steps()->create(['position' => 1, 'kind' => 'condition', 'condition' => 'in_group', 'customer_group_id' => $trade]);
        $made(MarketingJourney::class, ['trigger' => 'new_contact', 'status' => 'archived'])->steps()->create(['position' => 1, 'kind' => 'condition', 'condition' => 'in_group', 'customer_group_id' => $trade]);

        $this->getJson(self::GROUPS."/{$trade}/uses")->assertOk()->assertExactJson(['data' => ['price_lists' => 2, 'products' => 1, 'collections' => 1, 'programmes' => 1, 'coupons' => 1, 'audiences' => 1, 'journeys' => 1]]);

        // For those who may delete it, of their own business.
        Sanctum::actingAs($this->member(['marketing.marketing.view', 'contacts.view']));
        $this->getJson(self::GROUPS."/{$trade}")->assertOk();
        $this->getJson(self::GROUPS."/{$trade}/uses")->assertForbidden();
        Sanctum::actingAs($this->user);
        $this->getJson(self::GROUPS.'/999999/uses')->assertNotFound();
    }

    public function test_permissions_merges_and_marketing_off(): void
    {
        $karim  = $this->contact('Karim Rahman', ['email' => 'karim@example.test']);
        $copy   = $this->contact('Karim Rahman', ['phone' => '+8801711000001']);
        $vip    = $this->group('VIP');
        $retail = $this->group('Retail');
        $this->putJson("/api/v1/marketing/contacts/{$copy}/customer-groups", ['group_ids' => [$vip, $retail]])->assertOk();
        $this->putJson("/api/v1/marketing/contacts/{$karim}/customer-groups", ['group_ids' => [$vip]])->assertOk();

        // View Marketing sees them; changing them takes Manage Audiences.
        Sanctum::actingAs($this->member(['marketing.marketing.view', 'contacts.view']));
        $this->getJson(self::GROUPS)->assertOk();
        $this->getJson(self::GROUPS."/{$vip}/contacts")->assertOk();
        $this->assertSame(['VIP'], $this->groupsOf($karim));
        $this->postJson(self::GROUPS, ['name' => 'Staff'])->assertForbidden();
        $this->putJson(self::GROUPS."/{$vip}", ['name' => 'VIPs'])->assertForbidden();
        $this->deleteJson(self::GROUPS."/{$vip}")->assertForbidden();
        $this->postJson(self::GROUPS."/{$vip}/contacts", ['contact_id' => $copy])->assertForbidden();
        $this->putJson("/api/v1/marketing/contacts/{$karim}/customer-groups", ['group_ids' => []])->assertForbidden();
        Sanctum::actingAs($this->member(['contacts.view']));
        $this->getJson(self::GROUPS)->assertForbidden();
        Sanctum::actingAs($this->member(['marketing.marketing.view', 'contacts.view', 'marketing.audiences.manage']));
        $this->postJson(self::GROUPS, ['name' => 'Staff'])->assertCreated();
        Sanctum::actingAs($this->user);

        // Merged: the copy's places go to the one kept - VIP, which it is in, once.
        $preview = $this->getJson("/api/v1/contacts/{$karim}/merge?merged_id={$copy}")->assertOk();
        $this->assertSame(1, $preview->json('data.moving.customer_groups'));
        $this->postJson("/api/v1/contacts/{$karim}/merge", ['merged_id' => $copy])->assertOk();
        $this->assertSame(['Retail', 'VIP'], $this->groupsOf($karim));
        $this->assertSame([], $this->groupsOf($copy));
        $this->getJson(self::GROUPS."/{$vip}")->assertJsonPath('data.members_count', 1);

        // Marketing off: still seen, no longer changed.
        $this->postJson('/api/v1/apps/marketing/deactivate')->assertOk();
        $this->getJson(self::GROUPS)->assertOk()->assertJsonCount(3, 'data');
        $this->assertSame(['Retail', 'VIP'], $this->groupsOf($karim));
        $this->postJson(self::GROUPS, ['name' => 'Later'])->assertForbidden();
        $this->deleteJson(self::GROUPS."/{$vip}/contacts/{$karim}")->assertForbidden();
    }

    public function test_an_individual_has_a_birthday(): void
    {
        $contact = fn (array $fields) => $this->postJson('/api/v1/contacts', ['contact_type' => 'individual', 'role' => 'customer', 'name' => 'Karim Rahman', 'allow_duplicates' => true, ...$fields]);

        // The day and month, the year if known.
        $id = $contact(['birthday_day' => 15, 'birthday_month' => 3, 'birth_year' => 1990])->assertCreated()
            ->assertJsonPath('data.birthday_day', 15)->assertJsonPath('data.birthday_month', 3)->assertJsonPath('data.birth_year', 1990)->json('data.id');
        $contact(['birthday_day' => 29, 'birthday_month' => 2])->assertCreated()->assertJsonPath('data.birth_year', null);
        $this->getJson("/api/v1/contacts/{$id}")->assertJsonPath('data.birthday_day', 15);

        // A day the month has, not one to come; the day and month together.
        $contact(['birthday_day' => 29, 'birthday_month' => 2, 'birth_year' => 2023])->assertUnprocessable()->assertJsonPath('errors.birthday_day.0', 'There is no such day in that month.');
        $contact(['birthday_day' => 31, 'birthday_month' => 4])->assertUnprocessable()->assertJsonPath('errors.birthday_day.0', 'There is no such day in that month.');
        $contact(['birthday_day' => 25, 'birthday_month' => 12, 'birth_year' => 2026])->assertUnprocessable()->assertJsonPath('errors.birth_year.0', 'A birthday cannot be in the future.');
        $contact(['birthday_day' => 1, 'birthday_month' => 1, 'birth_year' => 2027])->assertUnprocessable()->assertJsonPath('errors.birth_year.0', 'A birthday cannot be in the future.');
        $contact(['birthday_day' => 15])->assertUnprocessable()->assertJsonPath('errors.birthday_month.0', 'Choose the month of the birthday.');
        $contact(['birthday_day' => 1, 'birthday_month' => 1, 'birth_year' => '19a0'])->assertUnprocessable()->assertJsonPath('errors.birth_year.0', 'Enter the year as four digits.');
        $contact(['birth_year' => 1990])->assertUnprocessable()->assertJsonPath('errors.birthday_day.0', 'Choose the day of the birthday.');
        $contact(['birthday_day' => 32, 'birthday_month' => 13])->assertUnprocessable()
            ->assertJsonPath('errors.birthday_day.0', 'Choose a day from 1 to 31.')->assertJsonPath('errors.birthday_month.0', 'Choose a month from the list.');

        // A business has none: refused, and cleared when one becomes a business.
        $contact(['contact_type' => 'business', 'birthday_day' => 15, 'birthday_month' => 3])->assertUnprocessable()->assertJsonPath('errors.birthday_day.0', 'Only an individual has a birthday.');
        $this->putJson("/api/v1/contacts/{$id}", ['contact_type' => 'business', 'role' => 'customer', 'name' => 'Rahman Traders', 'allow_duplicates' => true])->assertOk()
            ->assertJsonPath('data.birthday_day', null)->assertJsonPath('data.birth_year', null);

        // Changed and logged with the contact's other fields.
        $this->putJson("/api/v1/contacts/{$id}", ['contact_type' => 'individual', 'role' => 'customer', 'name' => 'Karim Rahman', 'birthday_day' => 2, 'birthday_month' => 7, 'allow_duplicates' => true])->assertOk()
            ->assertJsonPath('data.birthday_month', 7);
        $this->assertContains('birthday_day', ActivityLog::query()->where('description', 'Updated contact "Karim Rahman"')->latest('id')->first()->properties['fields'] ?? []);

        // A merge gives the one kept the other's birthday when it has none - day, month and year together.
        $kept   = $this->contact('Nadia Islam');
        $merged = $this->contact('Nadia Islam', ['birthday_day' => 9, 'birthday_month' => 11, 'birth_year' => 1985]);
        $preview = $this->getJson("/api/v1/contacts/{$kept}/merge?merged_id={$merged}")->assertOk();
        $this->assertEqualsCanonicalizing(['birthday_day', 'birthday_month', 'birth_year'], array_values(array_intersect(array_column($preview->json('data.changes'), 'field'), ['birthday_day', 'birthday_month', 'birth_year'])));
        $this->postJson("/api/v1/contacts/{$kept}/merge", ['merged_id' => $merged])->assertOk();
        $this->assertDatabaseHas('contacts', ['id' => $kept, 'birthday_day' => 9, 'birthday_month' => 11, 'birth_year' => 1985]);
    }
}
