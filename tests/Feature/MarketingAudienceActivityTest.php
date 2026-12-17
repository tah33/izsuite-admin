<?php

namespace Tests\Feature;

use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\User\Contact;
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
 * Doc 21 Phase B3a: a dynamic audience's rules on what its contacts did -
 * their purchases, issued invoices less credit notes whatever app made them,
 * in a period: how many, what they spent, the items, categories and brands
 * bought, and where; when they last bought; their subscriptions' plans and
 * statuses. A merged contact's sales count for the one it went into, through
 * merges one after another.
 */
class MarketingAudienceActivityTest extends TestCase
{
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const AUDIENCES = '/api/v1/marketing/audiences';

    private User $user;

    private Workspace $business;

    /** The apps' ids by family. */
    private array $apps = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->offerSalesLite();
        $category = Application::sole()->category_id;
        Application::create(['app_key' => 'marketing', 'name' => 'Marketing', 'family_key' => 'marketing', 'edition' => 'full', 'category_id' => $category, 'sort_order' => 60, 'is_active' => true, 'status' => 'available'])
            ->packages()->attach(Package::pluck('id'));
        $this->apps['sales'] = Application::query()->where('family_key', 'sales')->value('id');
        foreach (['pos' => 'Point of Sale', 'ecommerce' => 'eCommerce', 'subscriptions' => 'Customer Subscriptions'] as $family => $name) {
            $this->apps[$family] = Application::create(['app_key' => "{$family}_lite", 'name' => $name, 'family_key' => $family, 'edition' => 'lite', 'category_id' => $category, 'sort_order' => 70, 'is_active' => true, 'status' => 'available'])->id;
        }

        $this->travelTo(Carbon::parse('2026-11-20 06:00:00', 'UTC'));
        $this->user     = $this->signIn();
        $this->business = $this->businessOf($this->user);
        $this->business->businessSetting()->create([
            'user_id' => $this->user->id, 'business_name' => 'Main Business', 'language' => 'en', 'country' => 'BD', 'state' => 'Dhaka',
            'city'    => 'Dhaka', 'zip_code' => '1207', 'address_line_1' => 'Road 1', 'timezone' => 'Asia/Dhaka', 'stock_accounting_method' => 'fifo',
        ]);
        $this->postJson('/api/v1/apps/marketing/activate')->assertOk();
    }

    private function contact(string $name, array $details = [], ?Workspace $business = null): int
    {
        return Contact::query()->create(['workspace_id' => ($business ?? $this->business)->id, 'contact_type' => 'individual', 'role' => 'customer', 'name' => $name, 'is_active' => true, ...$details])->id;
    }

    /** Contact $contact's document of $type, issued unless said, dated $date with base net $net, made in app $app, its lines' items $items. */
    private function sale(int $contact, string $date, string $net, string $app = 'sales', array $items = [], array $fields = []): int
    {
        $id = DB::table('sales_documents')->insertGetId([
            'workspace_id'   => $fields['workspace_id'] ?? $this->business->id, 'type' => 'invoice', 'status' => 'issued', 'contact_id' => $contact,
            'document_date'  => $date, 'currency' => 'BDT', 'net_total' => $net, 'grand_total' => $net, 'base_net_total' => $net, 'base_grand_total' => $net,
            'source_app_id'  => $this->apps[$app], 'created_at' => now(), 'updated_at' => now(), ...$fields,
        ]);
        foreach (array_values($items) as $position => $item) {
            DB::table('sales_document_lines')->insert(['sales_document_id' => $id, 'position' => $position + 1, 'item_id' => $item, 'name' => "Item {$item}", 'quantity' => 1, 'unit_price' => $net, 'amount' => $net, 'created_at' => now(), 'updated_at' => now()]);
        }

        return $id;
    }

    private function item(string $name, ?int $category = null, ?int $brand = null): int
    {
        return $this->business->items()->create(['name' => $name, 'category_id' => $category, 'brand_id' => $brand])->id;
    }

    private function plan(string $code, string $status = 'active'): int
    {
        return DB::table('customer_plans')->insertGetId(['workspace_id' => $this->business->id, 'code' => $code, 'name' => ucfirst($code), 'status' => $status, 'currency' => 'BDT', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function subscribe(int $contact, int $plan, string $status, ?string $dunning = null): void
    {
        static $number = 0;
        $location = $this->business->locations()->value('id') ?? $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Main Shop', 'code' => 'MAIN', 'timezone' => 'Asia/Dhaka'])->id;
        DB::table('customer_subscriptions')->insert([
            'workspace_id' => $this->business->id, 'number' => 'SUB-'.(++$number), 'contact_id' => $contact, 'customer_plan_id' => $plan, 'plan_version' => 1, 'location_id' => $location,
            'currency'     => 'BDT', 'status' => $status, 'dunning' => $dunning, 'start_date' => '2026-01-01', 'anchor_date' => '2026-01-01', 'interval_count' => 1, 'interval_unit' => 'month',
            'timing'       => 'advance', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** The names dynamic audience $id chooses with rules $filters. */
    private function chosen(int $id, array $filters): array
    {
        $this->putJson(self::AUDIENCES."/{$id}/filters", ['filters' => $filters])->assertOk();

        return array_column($this->getJson(self::AUDIENCES."/{$id}/contacts")->assertOk()->json('data'), 'name');
    }

    public function test_purchases_last_purchases_and_subscriptions_choose_contacts(): void
    {
        $furniture = $this->business->itemCategories()->create(['name' => 'Furniture'])->id;
        $lighting  = $this->business->itemCategories()->create(['name' => 'Lighting'])->id;
        $otobi     = $this->business->itemBrands()->create(['name' => 'Otobi'])->id;
        $chair     = $this->item('Office Chair', $furniture, $otobi);
        $lamp      = $this->item('Desk Lamp', $lighting);
        $desk      = $this->item('Standing Desk', $furniture);

        $karim = $this->contact('Karim Rahman');
        $nadia = $this->contact('Nadia Islam');
        $rahim = $this->contact('Rahim Traders', ['contact_type' => 'business', 'role' => 'supplier']);
        $salma = $this->contact('Salma Begum');
        // Salma's copies, merged into her one after another: Salma B. into her, S. Begum into Salma B.
        $copy  = $this->contact('Salma B.');
        $older = $this->contact('S. Begum');
        Contact::query()->whereKey($copy)->update(['is_active' => false, 'merged_into_id' => $salma]);
        Contact::query()->whereKey($older)->update(['is_active' => false, 'merged_into_id' => $copy]);
        $gone  = $this->contact('Old Customer', ['is_active' => false]);
        $other = $this->businessOf(User::factory()->create());
        $theirs = $this->contact('Elsewhere', [], $other);

        // Karim: a chair at the POS 10 days ago, 200 of it credited since; a lamp in Sales in June.
        $invoice = $this->sale($karim, '2026-11-10', '1000.00', 'pos', [$chair]);
        $this->sale($karim, '2026-11-12', '200.00', 'sales', [], ['type' => 'credit_note', 'source_id' => $invoice]);
        $this->sale($karim, '2026-06-01', '500.00', 'sales', [$lamp]);
        // Nadia: a desk online in March, a deposit of 1000 before it - the deposit not a purchase of its own.
        $this->sale($nadia, '2026-02-20', '1000.00', 'sales', [], ['is_deposit' => true]);
        $this->sale($nadia, '2026-03-01', '2000.00', 'ecommerce', [$desk]);
        // Rahim: a draft and a void invoice, neither a sale.
        $this->sale($rahim, '2026-11-15', '999.00', 'sales', [$chair], ['status' => 'draft']);
        $this->sale($rahim, '2026-11-16', '999.00', 'sales', [$chair], ['status' => 'void']);
        // Salma's, through her copies: a subscription's invoice, and a POS sale two merges back.
        $this->sale($copy, '2026-11-01', '700.00', 'subscriptions');
        $this->sale($older, '2026-10-25', '300.00', 'pos', [$lamp]);
        // Never in: an archived contact's purchase, another business's.
        $this->sale($gone, '2026-11-10', '5000.00', 'pos', [$chair]);
        $this->sale($theirs, '2026-11-10', '5000.00', 'pos', [], ['workspace_id' => $other->id]);

        $gold   = $this->plan('gold');
        $silver = $this->plan('silver');
        $this->subscribe($salma, $gold, 'active', 'past_due');
        $this->subscribe($karim, $silver, 'paused');
        $this->subscribe($karim, $gold, 'cancelled');
        $this->subscribe($nadia, $gold, 'draft');

        $id = $this->postJson(self::AUDIENCES, ['name' => 'Buyers', 'type' => 'dynamic'])->assertCreated()->json('data.id');
        $all = ['Karim Rahman', 'Nadia Islam', 'Rahim Traders', 'Salma Begum'];
        $this->assertSame($all, $this->chosen($id, []));

        // How many purchases: in the last 30 days, ever - a deposit not one; at most none, those who never bought.
        $this->assertSame(['Karim Rahman', 'Salma Begum'], $this->chosen($id, ['purchase_days' => 30, 'purchases_min' => 1]));
        $this->assertSame(['Karim Rahman', 'Salma Begum'], $this->chosen($id, ['purchases_min' => 2]));
        $this->assertSame(['Rahim Traders'], $this->chosen($id, ['purchases_max' => 0]));
        $this->assertSame(['Karim Rahman', 'Nadia Islam', 'Rahim Traders'], $this->chosen($id, ['purchase_days' => 30, 'purchases_max' => 1]));

        // What they spent, less what was credited.
        $this->assertSame(['Karim Rahman', 'Nadia Islam'], $this->chosen($id, ['spent_min' => 1200]));
        $this->assertSame(['Salma Begum'], $this->chosen($id, ['purchase_days' => 30, 'spent_min' => 900]));
        $this->assertSame(['Rahim Traders', 'Salma Begum'], $this->chosen($id, ['spent_max' => 1000]));
        $this->assertSame(['Karim Rahman', 'Salma Begum'], $this->chosen($id, ['purchase_days' => 30, 'spent_min' => 500, 'spent_max' => 1000]));

        // What they bought, and where.
        $this->assertSame(['Karim Rahman'], $this->chosen($id, ['bought_item_ids' => [$chair]]));
        $this->assertSame(['Karim Rahman', 'Nadia Islam'], $this->chosen($id, ['bought_category_ids' => [$furniture]]));
        $this->assertSame(['Karim Rahman'], $this->chosen($id, ['purchase_days' => 30, 'bought_category_ids' => [$furniture]]));
        $this->assertSame(['Karim Rahman'], $this->chosen($id, ['bought_brand_ids' => [$otobi]]));
        $this->assertSame(['Karim Rahman', 'Salma Begum'], $this->chosen($id, ['bought_item_ids' => [$lamp]]));
        $this->assertSame(['Karim Rahman', 'Salma Begum'], $this->chosen($id, ['bought_through' => ['pos']]));
        $this->assertSame(['Nadia Islam'], $this->chosen($id, ['bought_through' => ['ecommerce']]));
        $this->assertSame(['Salma Begum'], $this->chosen($id, ['bought_through' => ['subscriptions']]));
        $this->assertSame(['Karim Rahman', 'Nadia Islam'], $this->chosen($id, ['bought_through' => ['sales']]));

        // When they last bought.
        $this->assertSame(['Karim Rahman', 'Salma Begum'], $this->chosen($id, ['last_purchase' => 'within', 'last_purchase_days' => 30]));
        $this->assertSame(['Nadia Islam'], $this->chosen($id, ['last_purchase' => 'over', 'last_purchase_days' => 30]));
        $this->assertSame(['Rahim Traders'], $this->chosen($id, ['last_purchase' => 'never']));
        $this->assertSame(['Karim Rahman', 'Nadia Islam', 'Salma Begum'], $this->chosen($id, ['last_purchase' => 'within', 'last_purchase_days' => 365]));

        // Subscriptions, as the Subscriptions app shows them - a draft none yet.
        $this->assertSame(['Karim Rahman', 'Salma Begum'], $this->chosen($id, ['subscription_plan_ids' => [$gold]]));
        $this->assertSame(['Salma Begum'], $this->chosen($id, ['subscription_statuses' => ['past_due']]));
        $this->assertSame(['Karim Rahman'], $this->chosen($id, ['subscription_statuses' => ['paused']]));
        $this->assertSame([], $this->chosen($id, ['subscription_statuses' => ['active']]));
        $this->assertSame(['Karim Rahman'], $this->chosen($id, ['subscription_plan_ids' => [$gold], 'subscription_statuses' => ['cancelled']]));

        // Together, with the contact's own rules.
        $this->assertSame(['Salma Begum'], $this->chosen($id, ['purchase_days' => 30, 'bought_through' => ['pos'], 'last_purchase' => 'within', 'last_purchase_days' => 30, 'subscription_statuses' => ['past_due']]));
        $this->assertSame(['Karim Rahman'], $this->chosen($id, ['contact_types' => ['individual'], 'roles' => ['customer'], 'purchase_days' => 30, 'bought_item_ids' => [$chair]]));

        // Counted as listed: in the list, on its page, in its preview.
        $this->getJson(self::AUDIENCES."/{$id}")->assertJsonPath('data.members_count', 1)->assertJsonPath('data.rule_items', [['id' => $chair, 'name' => 'Office Chair']]);
        $this->getJson(self::AUDIENCES."/{$id}/preview")->assertJsonPath('data.contacts', 1)->assertJsonPath('data.active', 1);
        $this->getJson(self::AUDIENCES)->assertJsonPath('data.0.members_count', 1);
    }

    public function test_the_rules_are_checked_kept_tidy_and_their_lists_offered(): void
    {
        $id     = $this->postJson(self::AUDIENCES, ['name' => 'Buyers', 'type' => 'dynamic'])->assertCreated()->json('data.id');
        $other  = $this->businessOf(User::factory()->create());
        $theirs = $other->items()->create(['name' => 'Their Chair'])->id;
        $put    = fn (array $filters) => $this->putJson(self::AUDIENCES."/{$id}/filters", ['filters' => $filters]);

        $put(['bought_item_ids' => [$theirs]])->assertUnprocessable()->assertJsonValidationErrors(['filters.bought_item_ids.0' => 'Choose one of your items.']);
        $put(['bought_through' => ['web']])->assertUnprocessable()->assertJsonValidationErrors(['filters.bought_through.0' => 'Choose where they bought from the list.']);
        $put(['last_purchase' => 'within'])->assertUnprocessable()->assertJsonValidationErrors(['filters.last_purchase_days' => 'Give the number of days.']);
        $put(['last_purchase' => 'lately', 'last_purchase_days' => 0])->assertUnprocessable()
            ->assertJsonValidationErrors(['filters.last_purchase' => 'Choose when they last bought from the list.', 'filters.last_purchase_days' => 'Give the days as a whole number from 1 to 3650.']);
        $put(['purchases_min' => 3, 'purchases_max' => 1])->assertUnprocessable()->assertJsonValidationErrors(['filters.purchases_max' => "At most can't be below at least."]);
        $put(['spent_min' => 500, 'spent_max' => 100])->assertUnprocessable()->assertJsonValidationErrors(['filters.spent_max' => "At most can't be below at least."]);
        $put(['spent_min' => -5, 'purchases_min' => 1.5, 'purchase_days' => 0])->assertUnprocessable()->assertJsonValidationErrors([
            'filters.spent_min' => 'Give an amount of 0 or more.', 'filters.purchases_min' => 'Give a whole number of purchases, from 0 to 100000.', 'filters.purchase_days' => 'Give the days as a whole number from 1 to 3650.',
        ]);
        $put(['subscription_statuses' => ['draft']])->assertUnprocessable()->assertJsonValidationErrors(['filters.subscription_statuses.0' => 'Choose a subscription status from the list.']);
        $this->postJson(self::AUDIENCES, ['name' => 'Odd', 'type' => 'dynamic', 'filters' => ['purchases_min' => 5, 'purchases_max' => 2]])->assertUnprocessable()
            ->assertJsonValidationErrors(['filters.purchases_max' => "At most can't be below at least."]);

        // Kept tidy: the period only with a rule it counts for; at least none no rule, at most nothing one; amounts with two decimals; lists in order, once.
        $put(['purchase_days' => 30, 'purchases_min' => 0, 'purchases_max' => 0, 'spent_min' => '0', 'spent_max' => '1500', 'bought_through' => ['pos', 'sales', 'pos'], 'last_purchase' => 'never', 'last_purchase_days' => 10, 'subscription_statuses' => ['cancelled', 'active']])
            ->assertOk()->assertJsonPath('data.filters', ['purchase_days' => 30, 'purchases_max' => 0, 'spent_max' => '1500.00', 'bought_through' => ['sales', 'pos'], 'last_purchase' => 'never', 'subscription_statuses' => ['active', 'cancelled']]);
        $put(['spent_min' => 99.999])->assertOk()->assertJsonPath('data.filters', ['spent_min' => '100.00']);
        $put(['purchase_days' => 30, 'last_purchase' => 'over', 'last_purchase_days' => 90])->assertOk()->assertJsonPath('data.filters', ['last_purchase' => 'over', 'last_purchase_days' => 90]);

        // What the rules pick from: categories, brands, plans past their draft - an archived one too - and the base currency.
        $this->business->itemCategories()->create(['name' => 'Furniture']);
        $this->business->itemBrands()->create(['name' => 'Otobi']);
        $gold = $this->plan('gold');
        $this->plan('draft', 'draft');
        $old = $this->plan('old', 'archived');
        $options = $this->getJson(self::AUDIENCES.'/filter-options')->assertOk();
        $this->assertSame(['Furniture'], array_column($options->json('data.categories'), 'name'));
        $this->assertSame(['Otobi'], array_column($options->json('data.brands'), 'name'));
        $this->assertSame([['id' => $gold, 'name' => 'Gold', 'status' => 'active'], ['id' => $old, 'name' => 'Old', 'status' => 'archived']], $options->json('data.plans'));
        $this->assertSame($this->business->fresh()->base_currency, $options->json('data.currency'));

        // A static audience's answers have no rule items; a viewer sees a dynamic one's.
        $this->postJson(self::AUDIENCES, ['name' => 'By Hand'])->assertCreated()->assertJsonMissingPath('data.rule_items');
        $viewer = User::factory()->create();
        $role   = $this->business->roles()->create(['name' => 'Viewer', 'permissions' => ['marketing.marketing.view', 'contacts.view']]);
        $this->business->members()->create(['user_id' => $viewer->id, 'status' => 'active', 'role_id' => $role->id, 'location_access' => WorkspaceMember::ALL_LOCATIONS]);
        Sanctum::actingAs($viewer);
        $this->getJson(self::AUDIENCES."/{$id}")->assertOk()->assertJsonPath('data.rule_items', [])->assertJsonPath('data.filters.last_purchase', 'over');
        $this->getJson(self::AUDIENCES.'/filter-options')->assertOk()->assertJsonPath('data.currency', $this->business->fresh()->base_currency);
    }
}
