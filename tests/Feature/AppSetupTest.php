<?php

namespace Tests\Feature;

use App\Models\Billing\Package;
use App\Models\User\PosRegister;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Services\User\Apps\AppSetup;
use App\Services\User\Apps\SyncAppsWithPackage;
use Database\Seeders\AppCatalogSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\FillsEveryTable;
use Tests\TestCase;

/**
 * What an app needs before its first use, and what is checked before one is
 * turned on (Doc 13 sections 6 and 7).
 */
class AppSetupTest extends TestCase
{
    use FillsEveryTable, RefreshDatabase;

    private User $owner;

    private Workspace $business;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->seed(AppCatalogSeeder::class);

        $this->owner    = User::factory()->create();
        $this->business = $this->owner->workspaces()->create(['name' => 'Karim Stores']);
        $this->onPlan('premium');
        Sanctum::actingAs($this->owner);
    }

    private function onPlan(string $key): void
    {
        app(SyncAppsWithPackage::class)->changePackage($this->business, Package::where('key', $key)->firstOrFail());
        $this->business->refresh();
    }

    /** @return array<string, bool> family => whether the Apps Center says it needs setting up */
    private function needsSetup(): array
    {
        return collect($this->getJson('/api/v1/apps-center')->assertOk()->json('data.categories'))
            ->flatMap(fn (array $category) => $category['families'])
            ->pluck('needs_setup', 'family_key')
            ->all();
    }

    /** @return array<string, bool> each step of $family's, and whether it is done */
    private function steps(string $family): array
    {
        return array_column($this->getJson("/api/v1/apps-center/{$family}")->assertOk()->json('data.setup'), 'done', 'label');
    }

    private function location(string $name): int
    {
        return $this->business->locations()->create(['user_id' => $this->owner->id, 'name' => $name, 'code' => strtoupper(substr($name, 0, 4))])->id;
    }

    public function test_an_app_needs_setting_up_until_its_steps_are_done(): void
    {
        // Said before it is turned on; off, it asks for nothing.
        $this->getJson('/api/v1/apps/pos/activation')->assertOk()
            ->assertJsonPath('data.setup', ['Add an item to sell', 'Add a register'])->assertJsonPath('data.over', null);
        $this->assertFalse($this->needsSetup()['pos']);

        $this->postJson('/api/v1/apps/pos/activate')->assertOk();
        $this->assertTrue($this->needsSetup()['pos']);
        $this->assertSame(['Add an item to sell' => false, 'Add a register' => false], $this->steps('pos'));
        $this->getJson('/api/v1/apps-center/pos')->assertJsonPath('data.setup.1', [
            'label' => 'Add a register', 'help' => 'Where it stands, its currency, the payments it takes and its cashiers.', 'route' => '/pos/registers', 'done' => false,
        ]);

        // Something it only buys is nothing to sell.
        $this->business->items()->create(['type' => 'physical', 'unit' => 'Piece', 'usage' => 'purchase', 'name' => 'Packing Tape']);
        $this->assertFalse($this->steps('pos')['Add an item to sell']);
        $this->business->items()->create(['type' => 'physical', 'unit' => 'Piece', 'usage' => 'sales', 'name' => 'Mug']);
        $this->assertSame(['Add an item to sell' => true, 'Add a register' => false], $this->steps('pos'));

        $register = new PosRegister;
        $register->forceFill(['workspace_id' => $this->business->id, 'name' => 'Front', 'code' => 'R1', 'location_id' => $this->location('Dhaka'), 'currency' => 'USD', 'receipt_prefix' => 'R1-', 'status' => 'active'])->save();
        $this->assertFalse($this->needsSetup()['pos']);
        $this->assertSame(['Add an item to sell' => true, 'Add a register' => true], $this->steps('pos'));

        // Its only register under maintenance is still there; out of use, it asks again.
        $register->update(['status' => 'maintenance']);
        $this->assertFalse($this->needsSetup()['pos']);
        $register->update(['status' => 'inactive']);
        $this->assertTrue($this->needsSetup()['pos']);
    }

    public function test_each_step_is_read_from_the_businesss_own_records(): void
    {
        $done = fn (array $fields) => collect(['ecommerce', 'subscriptions', 'loyalty'])
            ->flatMap(fn (string $family) => app(AppSetup::class)->steps(Workspace::findOrFail($this->businessWithEverything($this->owner, $fields)['workspaces']['id']), $family))
            ->pluck('done', 'label')
            ->all();

        $ready  = [
            'storefronts'               => ['status' => 'live'],
            'catalog_products'          => ['status' => 'published'],
            'ecommerce_payment_methods' => ['is_active' => 1],
            'shipping_methods'          => ['is_active' => 1],
            'pickup_points'             => ['is_active' => 0],
            'customer_plans'            => ['status' => 'active'],
            'loyalty_programmes'        => ['status' => 'draft'],
            'loyalty_coupons'           => ['status' => 'active'],
            'loyalty_gift_cards'        => ['status' => 'disabled'],
            'items'                     => ['type' => 'physical', 'is_active' => 1],
        ];

        $this->assertSame([
            'Make a storefront'     => true, 'Publish a product' => true, 'Add a way to pay' => true, 'Add a way to deliver' => true, 'Open the storefront' => true,
            'Make a plan'           => true, 'Start a programme, or make a coupon or a gift card' => true,
        ], $done($ready));

        // Set aside for a while, or on sale from a day of their own: the business has them.
        $this->assertNotContains(false, $done([
            ...$ready,
            'storefronts'        => ['status' => 'maintenance'],
            'catalog_products'   => ['status' => 'scheduled', 'sales_method' => 'fixed_price'],
            'customer_plans'     => ['status' => 'inactive'],
            'loyalty_programmes' => ['status' => 'paused'],
            'loyalty_coupons'    => ['status' => 'disabled'],
        ]));

        $begun = [
            ...$ready,
            'storefronts'               => ['status' => 'draft'],
            'catalog_products'          => ['status' => 'draft'],
            'ecommerce_payment_methods' => ['is_active' => 0],
            'shipping_methods'          => ['is_active' => 0],
            'customer_plans'            => ['status' => 'draft'],
            'loyalty_coupons'           => ['status' => 'draft'],
        ];

        $this->assertSame([
            'Make a storefront'     => true, 'Publish a product' => false, 'Add a way to pay' => false, 'Add a way to deliver' => false, 'Open the storefront' => false,
            'Make a plan'           => false, 'Start a programme, or make a coupon or a gift card' => false,
        ], $done($begun));

        // A programme for referrals is one too.
        $this->assertTrue($done([...$begun, 'loyalty_referral_programmes' => ['status' => 'active']])['Start a programme, or make a coupon or a gift card']);

        $store = fn (array $fields) => array_values(array_slice($done([...$begun, ...$fields]), 0, 4));

        // Selling files only, it needs a way to pay and no delivery; an archived storefront is none.
        $this->assertSame([false, true, false, true], $store(['catalog_products' => ['status' => 'published', 'sales_method' => 'fixed_price'], 'items' => ['type' => 'digital', 'is_active' => 1], 'storefronts' => ['status' => 'archived']]));

        // Selling by quotation only, it needs neither; at a price as well, both.
        $this->assertSame([true, true, true, true], $store(['catalog_products' => ['status' => 'published', 'sales_method' => 'quotation']]));
        $this->assertSame([true, true, false, false], $store(['catalog_products' => ['status' => 'published', 'sales_method' => 'fixed_price']]));
        $this->assertSame([true, true, false, false], $store(['catalog_products' => ['status' => 'scheduled', 'sales_method' => 'fixed_price']]));
    }

    public function test_the_other_apps_are_ready_as_they_are_turned_on(): void
    {
        foreach (['crm', 'marketing', 'sales'] as $app) {
            $this->getJson("/api/v1/apps/{$app}/activation")->assertOk()->assertJsonPath('data.setup', []);
            $this->postJson("/api/v1/apps/{$app}/activate")->assertOk();
        }

        $this->assertSame([], array_keys(array_filter($this->needsSetup())));
        $this->getJson('/api/v1/apps-center/crm')->assertOk()->assertJsonPath('data.setup', []);
    }

    public function test_no_app_is_turned_on_while_the_business_is_over_its_plan(): void
    {
        $this->onPlan('standard');
        Package::where('key', 'standard')->update(['user_limit' => 1, 'location_limit' => 1]);
        $role   = $this->business->roles()->create(['name' => 'Seller', 'permissions' => []])->id;
        $member = fn (User $user) => $this->business->members()->create(['user_id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'status' => 'active', 'role_id' => $role]);
        $member($this->owner);
        $row    = $member(User::factory()->create());
        $this->location('Dhaka');
        $port   = $this->location('Port');

        $this->getJson('/api/v1/apps/crm/activation')->assertOk()
            ->assertJsonPath('data.over', ['users' => ['used' => 2, 'limit' => 1], 'locations' => ['used' => 2, 'limit' => 1]]);
        $this->postJson('/api/v1/apps/crm/activate')->assertUnprocessable()
            ->assertJsonPath('errors.app.0', 'Your business is over its plan: 2 users of 1, and 2 locations of 1. Bring it within the plan in Settings → Apps & Subscription first.');

        // Within one of the two, the other is still said; turning one off is never held back.
        $row->update(['status' => 'suspended']);
        $this->getJson('/api/v1/apps/crm/activation')->assertJsonPath('data.over', ['users' => null, 'locations' => ['used' => 2, 'limit' => 1]]);
        $this->postJson('/api/v1/apps/crm/activate')->assertUnprocessable()
            ->assertJsonPath('errors.app.0', 'Your business is over its plan: 2 locations of 1. Bring it within the plan in Settings → Apps & Subscription first.');
        $this->postJson('/api/v1/apps/purchases_lite/deactivate')->assertOk();

        DB::table('locations')->where('id', $port)->update(['is_active' => false]);
        $this->getJson('/api/v1/apps/crm/activation')->assertJsonPath('data.over', null);
        $this->postJson('/api/v1/apps/crm/activate')->assertOk();
    }
}
