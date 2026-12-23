<?php

namespace Tests\Feature;

use App\Models\Shared\ActivityLog;
use App\Models\User\Audience;
use App\Models\User\Item;
use App\Models\User\ItemBrand;
use App\Models\User\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Settings > Items (Doc 04 sections 6 and 7): a business's item categories and
 * brands - two lists that work the same way - and whether it uses brands at
 * all.
 */
class ItemLabelsApiTest extends TestCase
{
    use RefreshDatabase;
    use SignsIntoBusinesses;

    protected function setUp(): void
    {
        parent::setUp();

        // Seeded first, so super-admin holds id 1 and the owner is not taken for an admin.
        $this->seed(RoleSeeder::class);
    }

    private function itemOf(User $user, array $overrides = []): Item
    {
        return $this->businessOf($user)->items()->create(['type' => 'physical', 'usage' => 'both', 'name' => 'Office Chair', 'unit' => 'Piece', ...$overrides]);
    }

    /* ---------------------------------------------------------- access */

    public function test_every_endpoint_needs_a_token_and_a_business(): void
    {
        $brand = $this->businessOf(User::factory()->create())->itemBrands()->create(['name' => 'Ergo']);

        foreach (['categories', 'brands'] as $list) {
            $this->getJson("/api/v1/item-{$list}")->assertUnauthorized();
            $this->postJson("/api/v1/item-{$list}", ['name' => 'New'])->assertUnauthorized();
            $this->putJson("/api/v1/item-{$list}/{$brand->id}", ['name' => 'Hijacked'])->assertUnauthorized();
            $this->deleteJson("/api/v1/item-{$list}/{$brand->id}")->assertUnauthorized();
        }

        $this->getJson('/api/v1/business-settings/items')->assertUnauthorized();
        $this->putJson('/api/v1/business-settings/items', ['brands_enabled' => true])->assertUnauthorized();

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/item-brands')->assertNotFound()->assertJsonPath('message', 'Create a workspace first.');
        $this->getJson('/api/v1/business-settings/items')->assertNotFound();

        $this->assertSame('Ergo', $brand->fresh()->name);
    }

    public function test_only_the_two_lists_exist(): void
    {
        $this->signIn();

        $this->getJson('/api/v1/item-colours')->assertNotFound();
        $this->postJson('/api/v1/item-colours', ['name' => 'Red'])->assertNotFound();
    }

    /* ---------------------------------------------------------- the lists */

    public function test_a_category_is_added_listed_renamed_and_deleted(): void
    {
        $user = $this->signIn();

        $added = $this->postJson('/api/v1/item-categories', ['name' => 'Chairs'])
            ->assertCreated()
            ->assertJsonPath('message', 'Category added successfully.')
            ->json('data');

        $this->assertSame(['name' => 'Chairs', 'items_count' => 0, 'is_active' => true, 'in_use' => false], array_diff_key($added, ['id' => true]));

        $id    = $added['id'];
        $other = $this->postJson('/api/v1/item-categories', ['name' => 'Accessories'])->assertCreated()->json('data.id');
        $item  = $this->itemOf($user, ['category_id' => $id]);

        $this->getJson('/api/v1/item-categories')
            ->assertOk()
            ->assertExactJson(['data' => [
                ['id' => $other, 'name' => 'Accessories', 'items_count' => 0, 'is_active' => true, 'in_use' => false],
                ['id' => $id, 'name' => 'Chairs', 'items_count' => 1, 'is_active' => true, 'in_use' => true],
            ]]);

        $this->putJson("/api/v1/item-categories/{$id}", ['name' => 'Seating'])
            ->assertOk()
            ->assertJsonPath('message', 'Category updated successfully.')
            ->assertJsonPath('data.name', 'Seating')
            ->assertJsonPath('data.items_count', 1);

        // The new name is what its items show.
        $this->getJson('/api/v1/items')->assertJsonPath('data.0.category', ['id' => $id, 'name' => 'Seating']);

        $item->update(['category_id' => null]);
        $this->deleteJson("/api/v1/item-categories/{$id}")
            ->assertOk()
            ->assertJsonPath('message', 'Category deleted successfully.');

        $this->assertSame(['Accessories'], array_column($this->getJson('/api/v1/item-categories')->json('data'), 'name'));
    }

    public function test_a_name_is_used_once_per_list_and_business_whatever_its_case(): void
    {
        $user   = $this->signIn();
        $second = $user->workspaces()->create(['name' => 'Second Business']);
        $id     = $this->postJson('/api/v1/item-categories', ['name' => 'Chairs'])->json('data.id');

        $this->postJson('/api/v1/item-categories', ['name' => 'chairs'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name' => 'This business already has the category "chairs".']);

        // The other list, another business, and the category's own name are fine.
        $this->postJson('/api/v1/item-brands', ['name' => 'Chairs'])->assertCreated();
        $this->postJson('/api/v1/item-categories', ['name' => 'Chairs'], $this->pick($second))->assertCreated();
        $this->putJson("/api/v1/item-categories/{$id}", ['name' => 'CHAIRS'])->assertOk()->assertJsonPath('data.name', 'CHAIRS');

        $this->postJson('/api/v1/item-brands', ['name' => 'CHAIRS'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name' => 'This business already has the brand "CHAIRS".']);

        $this->postJson('/api/v1/item-brands', ['name' => '   '])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name' => 'Enter a name.']);

        $this->postJson('/api/v1/item-brands', ['name' => str_repeat('b', 101)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('name');
    }

    public function test_one_in_use_is_not_deleted(): void
    {
        $user     = $this->signIn();
        $business = $this->businessOf($user);
        $category = $business->itemCategories()->create(['name' => 'Chairs']);
        $brand    = $business->itemBrands()->create(['name' => 'Ergo']);
        $item     = $this->itemOf($user, ['category_id' => $category->id, 'brand_id' => $brand->id]);
        $this->itemOf($user, ['name' => 'Stool', 'category_id' => $category->id, 'is_active' => false]);

        $this->deleteJson("/api/v1/item-categories/{$category->id}")->assertConflict()
            ->assertJsonPath('message', '"Chairs" is used by 2 items, so it cannot be deleted. Switch it off instead.');
        $this->deleteJson("/api/v1/item-brands/{$brand->id}")->assertConflict()
            ->assertJsonPath('message', '"Ergo" is used by 1 item, so it cannot be deleted. Switch it off instead.');
        $this->assertSame([$category->id, $brand->id], [$item->fresh()->category_id, $item->fresh()->brand_id]);
    }

    public function test_one_chosen_anywhere_else_is_not_deleted_either(): void
    {
        $user       = $this->signIn();
        $business   = $this->businessOf($user);
        $category   = $business->itemCategories()->create(['name' => 'Chairs']);
        $brand      = $business->itemBrands()->create(['name' => 'Ergo']);
        $other      = $this->businessOf(User::factory()->create());
        $theirs     = $other->itemCategories()->create(['name' => 'Chairs']);
        $own        = ['workspace_id' => $business->id, 'name' => 'Trade'];
        $inUse      = fn () => array_column($this->getJson('/api/v1/item-categories')->json('data'), 'in_use');

        $this->assertSame([false], $inUse());

        DB::table('price_list_rules')->insert(['price_list_id' => DB::table('price_lists')->insertGetId([...$own, 'currency' => 'USD']), 'target' => 'category', 'item_category_id' => $category->id, 'method' => 'discount', 'value' => '5']);
        DB::table('loyalty_programme_exclusions')->insert(['programme_id' => DB::table('loyalty_programmes')->insertGetId([...$own, 'points_name' => 'Points', 'channels' => '[]']), 'item_category_id' => $category->id]);
        DB::table('loyalty_coupon_items')->insert(['coupon_id' => DB::table('loyalty_coupons')->insertGetId([...$own, 'code' => 'TRADE', 'discount_type' => 'percentage', 'channels' => '[]']), 'item_category_id' => $category->id]);
        DB::table('ecommerce_discount_categories')->insert(['ecommerce_discount_id' => DB::table('ecommerce_discounts')->insertGetId([...$own, 'kind' => 'percent']), 'item_category_id' => $category->id]);
        DB::table('shipping_methods')->insert([...$own, 'shipping_zone_id' => DB::table('shipping_zones')->insertGetId([...$own, 'countries' => '[]']), 'kind' => 'flat', 'category_ids' => json_encode([$category->id])]);
        Audience::query()->create([...$own, 'type' => Audience::DYNAMIC, 'filters' => ['bought_category_ids' => [$category->id], 'bought_brand_ids' => [$brand->id]]]);

        $this->assertSame([true], $inUse());
        $this->deleteJson("/api/v1/item-categories/{$category->id}")->assertConflict()
            ->assertJsonPath('message', '"Chairs" is used by a price list, a loyalty programme, a coupon, an online discount, a shipping method and an audience, so it cannot be deleted. Switch it off instead.');
        $this->deleteJson("/api/v1/item-brands/{$brand->id}")->assertConflict()
            ->assertJsonPath('message', '"Ergo" is used by an audience, so it cannot be deleted. Switch it off instead.');

        // Another business's of the same name is its own.
        $this->assertSame(1, $other->itemCategories()->count());
        $this->assertNotNull($theirs->fresh());
    }

    public function test_one_switched_off_stays_on_its_items_and_is_given_to_no_other(): void
    {
        $user     = $this->signIn();
        $business = $this->businessOf($user);
        $business->forceFill(['brands_enabled' => true])->save();
        $category = $business->itemCategories()->create(['name' => 'Chairs']);
        $brand    = $business->itemBrands()->create(['name' => 'Ergo']);
        $item     = $this->itemOf($user, ['category_id' => $category->id, 'brand_id' => $brand->id]);
        $fields   = ['type' => 'physical', 'usage' => 'both', 'name' => 'Desk', 'unit' => 'Piece'];

        $this->putJson("/api/v1/item-categories/{$category->id}", ['name' => 'Chairs', 'is_active' => false])->assertOk()
            ->assertJsonPath('data.is_active', false)->assertJsonPath('data.in_use', true);
        $this->putJson("/api/v1/item-brands/{$brand->id}", ['name' => 'Ergo', 'is_active' => 'no'])->assertUnprocessable()->assertJsonValidationErrors('is_active');
        $this->putJson("/api/v1/item-brands/{$brand->id}", ['name' => 'Ergo', 'is_active' => false])->assertOk();

        $this->postJson('/api/v1/items', [...$fields, 'category_id' => $category->id, 'brand_id' => $brand->id])->assertUnprocessable()
            ->assertJsonValidationErrors(['category_id' => 'Chairs is switched off.', 'brand_id' => 'Ergo is switched off.']);
        $this->putJson("/api/v1/items/{$item->id}", [...$fields, 'category_id' => $category->id, 'brand_id' => $brand->id])->assertOk();
        $this->assertSame([$category->id, $brand->id], [$item->fresh()->category_id, $item->fresh()->brand_id]);

        // On again, as before; renamed alone, it stays as it was.
        $this->putJson("/api/v1/item-categories/{$category->id}", ['name' => 'Chairs', 'is_active' => true])->assertOk();
        $this->putJson("/api/v1/item-categories/{$category->id}", ['name' => 'Seating'])->assertOk()->assertJsonPath('data.is_active', true);
        $this->postJson('/api/v1/items', [...$fields, 'category_id' => $category->id])->assertCreated();

        $this->assertSame(
            ['Switched off item category "Chairs"', 'Switched off item brand "Ergo"', 'Switched on item category "Chairs"', 'Updated item category "Seating"'],
            ActivityLog::where('user_id', $user->id)->where('description', 'like', '% item % "%')->orderBy('id')->pluck('description')->reject(fn (string $text) => str_contains($text, 'Added item'))->values()->all(),
        );
    }

    public function test_another_business_category_or_brand_is_not_found(): void
    {
        $user    = $this->signIn();
        $sibling = $user->workspaces()->create(['name' => 'Second Business'])->itemCategories()->create(['name' => 'Theirs']);
        $foreign = $this->businessOf(User::factory()->create())->itemBrands()->create(['name' => 'Someone Else']);
        $this->businessOf($user)->itemCategories()->create(['name' => 'Mine']);

        $this->assertSame(['Mine'], array_column($this->getJson('/api/v1/item-categories')->json('data'), 'name'));
        $this->assertSame([], $this->getJson('/api/v1/item-brands')->json('data'));

        $this->putJson("/api/v1/item-categories/{$sibling->id}", ['name' => 'Hijacked'])->assertNotFound()->assertJsonPath('message', 'Category not found.');
        $this->deleteJson("/api/v1/item-categories/{$sibling->id}")->assertNotFound();
        $this->putJson("/api/v1/item-brands/{$foreign->id}", ['name' => 'Hijacked'])->assertNotFound()->assertJsonPath('message', 'Brand not found.');
        $this->deleteJson("/api/v1/item-brands/{$foreign->id}")->assertNotFound();

        // A category's id is not a brand's.
        $this->deleteJson("/api/v1/item-brands/{$sibling->id}")->assertNotFound();

        $this->assertSame(['Theirs', 'Someone Else'], [$sibling->fresh()->name, $foreign->fresh()->name]);
    }

    public function test_deleting_a_business_deletes_its_lists(): void
    {
        $user   = $this->signIn();
        $second = $user->workspaces()->create(['name' => 'Second Business']);
        $second->itemBrands()->create(['name' => 'Ergo']);
        $this->businessOf($user)->itemBrands()->create(['name' => 'Ergo']);

        $second->delete();

        $this->assertSame(1, ItemBrand::count());
    }

    public function test_each_write_is_logged_once_by_name(): void
    {
        $user = $this->signIn();

        $id = $this->postJson('/api/v1/item-categories', ['name' => 'Chairs'])->json('data.id');
        $this->putJson("/api/v1/item-categories/{$id}", ['name' => 'Seating'])->assertOk();
        $this->deleteJson("/api/v1/item-categories/{$id}")->assertOk();
        $this->postJson('/api/v1/item-brands', ['name' => 'Ergo'])->assertCreated();

        $logs = ActivityLog::where('user_id', $user->id)->orderBy('id')->get();

        $this->assertSame([
            'Added item category "Chairs"',
            'Updated item category "Seating"',
            'Deleted item category "Seating"',
            'Added item brand "Ergo"',
        ], $logs->pluck('description')->all());
        $this->assertSame(['name'], $logs[1]->properties['fields']);
    }

    /* ---------------------------------------------------------- Brand Management */

    public function test_brand_management_is_off_until_it_is_switched_on(): void
    {
        $user     = $this->signIn();
        $business = $this->businessOf($user);

        $this->getJson('/api/v1/business-settings/items')->assertOk()->assertExactJson(['data' => ['brands_enabled' => false, 'warranty_enabled' => true, 'default_unit' => null, 'units' => [], 'units_in_use' => [], 'sku_auto' => false, 'sku_prefix' => 'SKU-', 'barcode_format' => 'any']]);

        $this->putJson('/api/v1/business-settings/items', ['brands_enabled' => true])
            ->assertOk()
            ->assertJsonPath('message', 'Item settings saved successfully.')
            ->assertExactJson(['message' => 'Item settings saved successfully.', 'data' => ['brands_enabled' => true, 'warranty_enabled' => true, 'default_unit' => null, 'units' => [], 'units_in_use' => [], 'sku_auto' => false, 'sku_prefix' => 'SKU-', 'barcode_format' => 'any']]);

        $this->assertTrue($business->fresh()->brands_enabled);

        foreach ([[], ['brands_enabled' => 'yes'], ['brands_enabled' => null]] as $body) {
            $this->putJson('/api/v1/business-settings/items', $body)
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['brands_enabled' => 'Choose whether the business uses brands.']);
        }
    }

    public function test_the_sidebar_payload_tells_every_page_whether_brands_are_used(): void
    {
        $user    = $this->signIn();
        $version = $this->businessOf($user)->nav_version;

        $this->getJson('/api/v1/navigation')->assertJsonPath('data.workspace.brands_enabled', false);

        $this->putJson('/api/v1/business-settings/items', ['brands_enabled' => true])->assertOk();

        $this->getJson('/api/v1/navigation')->assertJsonPath('data.workspace.brands_enabled', true);
        $this->assertSame($version + 1, $this->businessOf($user)->fresh()->nav_version);
    }

    public function test_switching_brands_off_keeps_the_brands_and_the_items_choices(): void
    {
        $user     = $this->signIn();
        $business = $this->businessOf($user);
        $business->forceFill(['brands_enabled' => true])->save();
        $brand = $business->itemBrands()->create(['name' => 'Ergo']);
        $item  = $this->itemOf($user, ['brand_id' => $brand->id]);

        $this->putJson('/api/v1/business-settings/items', ['brands_enabled' => false])->assertOk();
        $this->putJson('/api/v1/business-settings/items', ['brands_enabled' => false])->assertOk();

        $this->assertSame($brand->id, $item->fresh()->brand_id);
        $this->assertSame(['Ergo'], array_column($this->getJson('/api/v1/item-brands')->json('data'), 'name'));

        $this->assertSame(
            [['Turned off Brand Management', ['brands_enabled']], ['Turned off Brand Management', []]],
            ActivityLog::where('user_id', $user->id)->orderBy('id')->get()->map(fn (ActivityLog $log) => [$log->description, $log->properties['fields']])->all(),
        );
    }
}
