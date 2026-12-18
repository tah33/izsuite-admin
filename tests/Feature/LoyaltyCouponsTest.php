<?php

namespace Tests\Feature;

use App\Models\Shared\ActivityLog;
use App\Models\User\CustomerGroup;
use App\Models\User\EcommerceDiscount;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Models\User\WorkspaceMember;
use App\Services\Api\Ecommerce\EcommerceDiscountService;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\OffersLoyalty;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 21 Phase G1a: Loyalty's coupons (21.26) - added with their code in
 * capitals, one across the coupons and the online store's discounts;
 * listed and found by where they stand today; refused what does not fit;
 * kept once active; and changed only by those who may.
 */
class LoyaltyCouponsTest extends TestCase
{
    use OffersLoyalty;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const COUPONS = '/api/v1/loyalty/coupons';

    private User $user;

    private Workspace $business;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->offerLoyalty();

        // 06:00 in UTC is noon in Dhaka: the business's today is 20 Nov 2026.
        $this->travelTo(Carbon::parse('2026-11-20 06:00:00', 'UTC'));
        $this->user     = $this->signIn(User::factory()->create(['first_name' => 'Nadia', 'last_name' => 'Karim']));
        $this->business = $this->businessOf($this->user);
        $this->business->forceFill(['base_currency' => 'USD'])->save();
        $this->business->businessSetting()->create([
            'user_id' => $this->user->id, 'business_name' => 'Main Business', 'language' => 'en', 'country' => 'BD', 'state' => 'Dhaka', 'email' => 'hello@main.test',
            'city'    => 'Dhaka', 'zip_code' => '1207', 'address_line_1' => 'Road 1', 'timezone' => 'Asia/Dhaka', 'stock_accounting_method' => 'fifo',
        ]);

        $this->postJson('/api/v1/apps/loyalty/activate')->assertOk();
    }

    public function test_a_coupon_is_added_with_its_code_in_capitals_then_listed_and_shown_with_what_it_is_for(): void
    {
        $regulars = CustomerGroup::query()->create(['workspace_id' => $this->business->id, 'name' => 'Regulars'])->id;
        $coffee   = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Coffee', 'unit' => 'Cup', 'sale_price' => '3.00'])->id;
        $pastries = $this->postJson('/api/v1/item-categories', ['name' => 'Pastries'])->assertCreated()->json('data.id');

        $coupon = $this->coupon([
            'name' => '  Winter Ten ', 'code' => ' winter-10 ', 'max_discount' => 50, 'starts_on' => '2026-11-01', 'ends_on' => '2026-12-31',
            'all_customers' => false, 'group_ids' => [$regulars], 'all_items' => false, 'items' => [['item_id' => $coffee], ['item_category_id' => $pastries], ['item_id' => $coffee]],
            'minimum' => 100, 'usage_limit' => 500, 'per_customer_limit' => 1, 'combines' => true,
        ])->assertCreated()->assertJsonPath('message', 'Coupon added.')
            ->assertJsonPath('data.name', 'Winter Ten')
            ->assertJsonPath('data.code', 'WINTER-10')
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.max_discount', '50.00')
            ->assertJsonPath('data.groups', ['Regulars'])
            ->assertJsonPath('data.items.0.subject', 'Coffee')
            ->assertJsonPath('data.items.1.subject', 'Pastries')
            ->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.per_customer_limit', 1)
            ->assertJsonPath('data.combines', true)
            ->assertJsonPath('data.activated', true)
            ->assertJsonPath('data.created_by', 'Nadia Karim')
            ->json('data.id');

        $this->assertTrue(ActivityLog::query()->where('description', 'Added coupon Winter Ten (WINTER-10)')->exists());

        $row = $this->getJson(self::COUPONS)->assertOk()->assertJsonPath('pagination.total', 1)->json('data.0');
        $this->assertSame(['id', 'name', 'code', 'discount_type', 'discount_value', 'max_discount', 'starts_on', 'ends_on', 'channels', 'status', 'uses'], array_keys($row));
        $this->assertSame(['WINTER-10', 'active', ['sales']], [$row['code'], $row['status'], $row['channels']]);

        $this->getJson(self::COUPONS."/{$coupon}")->assertOk()->assertJsonPath('data.group_ids', [$regulars])->assertJsonPath('data.minimum', '100.00');
        $this->getJson(self::COUPONS.'?search=winter')->assertOk()->assertJsonPath('pagination.total', 1);
        $this->getJson(self::COUPONS.'?search=autumn')->assertOk()->assertJsonPath('pagination.total', 0);
    }

    public function test_where_a_coupon_stands_today_and_the_list_found_by_it(): void
    {
        $this->coupon(['code' => 'DRAFTED', 'status' => 'draft'])->assertCreated()->assertJsonPath('data.status', 'draft');
        $this->coupon(['code' => 'LATER', 'starts_on' => '2026-12-01'])->assertCreated()->assertJsonPath('data.status', 'scheduled');
        $this->coupon(['code' => 'NOW'])->assertCreated()->assertJsonPath('data.status', 'active');
        $short = $this->coupon(['code' => 'SHORT', 'ends_on' => '2026-11-25'])->assertCreated()->assertJsonPath('data.status', 'active')->json('data.id');
        $off   = $this->coupon(['code' => 'OFF', 'status' => 'draft'])->assertCreated()->json('data.id');
        $this->putJson(self::COUPONS."/{$off}", $this->fields(['code' => 'OFF', 'status' => 'disabled']))->assertOk()->assertJsonPath('data.status', 'disabled');

        // A week on, SHORT's last day has passed.
        $this->travelTo(Carbon::parse('2026-11-27 06:00:00', 'UTC'));
        $this->getJson(self::COUPONS."/{$short}")->assertOk()->assertJsonPath('data.status', 'expired')->assertJsonPath('data.saved_status', 'active');

        foreach (['draft' => ['DRAFTED'], 'scheduled' => ['LATER'], 'active' => ['NOW'], 'expired' => ['SHORT'], 'disabled' => ['OFF']] as $state => $codes) {
            $this->assertSame($codes, array_column($this->getJson(self::COUPONS."?status={$state}")->assertOk()->json('data'), 'code'), $state);
        }

        $this->getJson(self::COUPONS.'?status=ended')->assertUnprocessable()->assertJsonValidationErrors('status');
    }

    public function test_a_code_is_one_across_the_coupons_and_the_online_stores_discounts(): void
    {
        $this->coupon(['code' => 'WINTER-10'])->assertCreated();
        $this->coupon(['code' => 'winter-10'])->assertUnprocessable()->assertJsonPath('errors.code.0', 'Another coupon has this code: choose another.');

        EcommerceDiscount::query()->forceCreate(['workspace_id' => $this->business->id, 'name' => 'Summer', 'code' => 'SUMMER', 'kind' => 'amount', 'value' => 5]);
        $this->coupon(['code' => 'summer'])->assertUnprocessable()->assertJsonPath('errors.code.0', "One of your online store's discounts has this code: choose another.");

        // Another business may have the same code.
        $other = User::factory()->create()->workspaces()->create(['name' => 'Other Business']);
        EcommerceDiscount::query()->forceCreate(['workspace_id' => $other->id, 'name' => 'Spring', 'code' => 'SPRING', 'kind' => 'amount', 'value' => 5]);
        $this->coupon(['code' => 'SPRING'])->assertCreated();

        // And the online store's discounts refuse a coupon's code.
        try {
            app(EcommerceDiscountService::class)->create($this->business, $this->user, [
                'name' => 'Winter', 'code' => 'Winter-10', 'kind' => 'amount', 'value' => 5, 'applies_to' => 'order',
            ]);
            $this->fail('A coupon\'s code was taken by a discount.');
        } catch (ValidationException $e) {
            $this->assertSame(['code' => ['One of your loyalty coupons has this code: choose another.']], $e->errors());
        }
    }

    public function test_what_a_coupon_is_refused(): void
    {
        $theirs = CustomerGroup::query()->create(['workspace_id' => User::factory()->create()->workspaces()->create(['name' => 'Other Business'])->id, 'name' => 'Theirs'])->id;

        $refusals = [
            [['discount_value' => 120], 'discount_value', 'Take off 100% at most.'],
            [['discount_type' => 'amount', 'discount_value' => null], 'discount_value', 'Say what it takes off.'],
            [['code' => 'TEN %'], 'code', 'Use letters, digits and dashes.'],
            [['channels' => []], 'channels', 'Choose where it is taken.'],
            [['channels' => ['store']], 'channels', 'Online Store needs its app: turn it on in the Apps Center first.'],
            [['discount_type' => 'free_shipping', 'discount_value' => null], 'discount_type', 'Free shipping is for the Online Store: choose it among its channels.'],
            [['usage_limit' => 2, 'per_customer_limit' => 5], 'per_customer_limit', 'Allow one customer no more uses than it has in all.'],
            [['starts_on' => '2026-12-10', 'ends_on' => '2026-12-01'], 'ends_on', 'End it on its first day or after.'],
            [['ends_on' => '2026-11-19'], 'ends_on', 'Its last day has passed: choose a later one, or none.'],
            [['all_items' => false, 'items' => []], 'items', 'Choose the items, categories or brands it is for, or the whole sale.'],
            [['all_items' => false, 'items' => [['item_id' => null]]], 'items.0', 'Choose an item, a category or a brand.'],
            [['all_customers' => false, 'group_ids' => []], 'group_ids', 'Choose its customer groups, or every customer.'],
            [['all_customers' => false, 'group_ids' => [$theirs]], 'group_ids', "Choose among the business's customer groups."],
            [['status' => 'disabled'], 'status', 'Add it as a draft, or active.'],
        ];

        foreach ($refusals as [$fields, $field, $message]) {
            $this->coupon($fields)->assertUnprocessable()->assertJsonValidationErrors([$field => $message]);
        }

        // A draft may end in the past: it is not taken until it is made active.
        $this->coupon(['code' => 'OLD', 'ends_on' => '2026-11-19', 'status' => 'draft'])->assertCreated()->assertJsonPath('data.status', 'draft');
        $this->getJson(self::COUPONS)->assertOk()->assertJsonPath('pagination.total', 1);
    }

    public function test_a_coupon_once_active_is_kept_disabled_not_made_a_draft_again_or_deleted(): void
    {
        $draft = $this->coupon(['code' => 'DRAFTED', 'status' => 'draft'])->assertCreated()->assertJsonPath('data.activated', false)->json('data.id');
        $this->deleteJson(self::COUPONS."/{$draft}")->assertOk()->assertJsonPath('message', 'Coupon deleted.');
        $this->getJson(self::COUPONS."/{$draft}")->assertNotFound();
        $this->assertTrue(ActivityLog::query()->where('description', 'Deleted coupon Winter Ten (DRAFTED)')->exists());

        $coupon = $this->coupon(['code' => 'KEPT', 'ends_on' => '2026-11-25'])->assertCreated()->json('data.id');
        $this->putJson(self::COUPONS."/{$coupon}", $this->fields(['code' => 'KEPT', 'ends_on' => '2026-11-25', 'status' => 'draft']))
            ->assertUnprocessable()->assertJsonPath('errors.status.0', 'It has been active: disable it instead.');
        $this->deleteJson(self::COUPONS."/{$coupon}")->assertUnprocessable()->assertJsonPath('errors.status.0', 'It has been active: it is kept, with its history. Disable it instead.');

        $this->putJson(self::COUPONS."/{$coupon}", $this->fields(['name' => 'Kept Ten', 'code' => 'KEPT', 'ends_on' => '2026-11-25', 'status' => 'disabled']))
            ->assertOk()->assertJsonPath('message', 'Coupon saved.')->assertJsonPath('data.status', 'disabled')->assertJsonPath('data.activated', true);
        $this->assertTrue(ActivityLog::query()->where('description', 'Changed coupon Kept Ten (KEPT)')->exists());

        // Once its last day has passed it is saved as it is, but made active again only with a later one.
        $this->travelTo(Carbon::parse('2026-11-27 06:00:00', 'UTC'));
        $this->putJson(self::COUPONS."/{$coupon}", $this->fields(['code' => 'KEPT', 'ends_on' => '2026-11-25', 'status' => 'active']))
            ->assertUnprocessable()->assertJsonPath('errors.ends_on.0', 'Its last day has passed: choose a later one, or none.');
        $this->putJson(self::COUPONS."/{$coupon}", $this->fields(['code' => 'KEPT', 'ends_on' => null, 'status' => 'active']))->assertOk()->assertJsonPath('data.status', 'active');
        $this->putJson(self::COUPONS."/{$coupon}", $this->fields(['code' => 'KEPT', 'ends_on' => '2026-11-26', 'status' => 'active']))
            ->assertUnprocessable()->assertJsonPath('errors.ends_on.0', 'Its last day has passed: choose a later one, or none.');
    }

    public function test_coupons_are_seen_with_loyalty_and_changed_only_with_manage_coupons(): void
    {
        $coupon = $this->coupon()->assertCreated()->json('data.id');

        $this->getJson(self::COUPONS.'/options')->assertOk()
            ->assertJsonPath('data.channels', [['value' => 'sales', 'label' => 'Sales']])
            ->assertJsonStructure(['data' => ['channels', 'groups', 'categories', 'brands']]);

        Sanctum::actingAs($this->member(['loyalty.loyalty.view']));
        $this->getJson(self::COUPONS)->assertOk()->assertJsonPath('pagination.total', 1);
        $this->getJson(self::COUPONS."/{$coupon}")->assertOk();
        $this->coupon(['code' => 'MINE'])->assertForbidden();
        $this->putJson(self::COUPONS."/{$coupon}", $this->fields())->assertForbidden();
        $this->deleteJson(self::COUPONS."/{$coupon}")->assertForbidden();

        Sanctum::actingAs($this->member(['loyalty.loyalty.view', 'loyalty.coupons.manage']));
        $this->coupon(['code' => 'MINE'])->assertCreated();

        Sanctum::actingAs($this->member(['sales.invoices.view']));
        $this->getJson(self::COUPONS)->assertForbidden();
    }

    /** The fields of a coupon: 10% off any sale through Sales, for everyone, active - with $more. */
    private function fields(array $more = []): array
    {
        return [
            'name' => 'Winter Ten', 'code' => 'WINTER-10', 'discount_type' => 'percentage', 'discount_value' => 10, 'channels' => ['sales'],
            'all_customers' => true, 'all_items' => true, 'status' => 'active', ...$more,
        ];
    }

    private function coupon(array $more = []): TestResponse
    {
        return $this->postJson(self::COUPONS, $this->fields($more));
    }

    /** A member of the business with a role of $permissions, at every location. */
    private function member(array $permissions): User
    {
        $user = User::factory()->create(['first_name' => 'Rafi', 'last_name' => 'Ahmed']);
        $role = $this->business->roles()->create(['name' => 'Role '.$user->id, 'permissions' => $permissions]);
        $this->business->members()->create(['user_id' => $user->id, 'status' => 'active', 'role_id' => $role->id, 'location_access' => WorkspaceMember::ALL_LOCATIONS]);

        return $user;
    }
}
