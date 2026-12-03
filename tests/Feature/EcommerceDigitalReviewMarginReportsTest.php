<?php

namespace Tests\Feature;

use App\Models\User\CatalogProduct;
use App\Models\User\EcommerceOrder;
use App\Models\User\EcommerceOrderDelivery;
use App\Models\User\SalesDocument;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\AsksForReturns;
use Tests\Concerns\ChecksOutAStore;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\RunsAStorefront;
use Tests\Concerns\SignsInStoreCustomers;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 19 Phase J5b: eCommerce's digital delivery, review and margin reports
 * (section 19.41) - at Rahman Shop, the mug's purchase price $5.00, the
 * e-book's $1.00, the towel's none. On 29 Nov three orders, each of two
 * mugs, a towel and an e-book ($28): the first paid, its e-book delivered by
 * hand on 30 Nov and downloaded twice, and a mug refunded; the second
 * waiting for payment; the third paid, its e-book delivered and its access
 * revoked.
 */
class EcommerceDigitalReviewMarginReportsTest extends TestCase
{
    use AsksForReturns;
    use ChecksOutAStore;
    use OffersSalesLite;
    use RefreshDatabase;
    use RunsAStorefront;
    use SignsInStoreCustomers;
    use SignsIntoBusinesses;

    private const RANGE = ['range' => 'custom', 'date_from' => '2026-11-29', 'date_to' => '2026-11-30'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->openReturnsStore();
        $this->items['Ceramic Mug']->update(['purchase_price' => '5.00']);
        $this->items['E-Book']->update(['purchase_price' => '1.00']);
    }

    private function report(string $key, array $query = []): TestResponse
    {
        return $this->getJson("/api/v1/reports/{$key}?".http_build_query([...self::RANGE, ...$query]));
    }

    /** Each row's $keys, in their order. */
    private function rows(TestResponse $response, array $keys): array
    {
        return array_map(fn (array $row) => array_combine($keys, array_map(fn (string $key) => $row[$key] ?? null, $keys)), $response->assertOk()->json('data.rows'));
    }

    /** The three orders - the e-book delivered on 30 Nov and downloaded twice, one waiting for payment, one revoked - and the first's mug refunded. */
    private function orders(): EcommerceOrder
    {
        $first = $this->placed();
        $this->postJson(self::ORDERS."/{$first->id}/payments", ['amount' => '28.00', 'payment_date' => self::TODAY])->assertOk();
        $this->placed();
        $third = $this->placed();
        $this->postJson(self::ORDERS."/{$third->id}/payments", ['amount' => '28.00', 'payment_date' => self::TODAY])->assertOk();
        $this->postJson(self::ORDERS."/{$third->id}/lines/{$this->line($third, 'E-Book')->id}/deliver", ['note' => 'Sent by e-mail.'])->assertOk();
        $this->postJson(self::ORDERS."/{$third->id}/lines/{$this->line($third, 'E-Book')->id}/revoke", ['reason' => 'Shared on a forum.'])->assertOk();

        $this->travelTo('2026-11-30 10:00:00');
        $this->postJson(self::ORDERS."/{$first->id}/lines/{$this->line($first, 'E-Book')->id}/deliver", ['note' => 'Sent by e-mail.'])->assertOk();
        $delivery = EcommerceOrderDelivery::query()->where('ecommerce_order_id', $first->id)->sole();
        foreach (['2026-11-30 11:00:00', '2026-11-30 12:00:00'] as $at) {
            DB::table('ecommerce_order_downloads')->insert(['workspace_id' => $this->business->id, 'ecommerce_order_delivery_id' => $delivery->id, 'file_name' => 'recipes.pdf', 'downloaded_at' => $at]);
        }

        $mug = SalesDocument::query()->findOrFail($first->refresh()->sales_document_id)->lines->first()->id;
        $this->postJson(self::ORDERS."/{$first->id}/refunds", ['lines' => [['line' => $mug, 'quantity' => 1, 'unit_price' => '8.00']], 'reason' => 'Chipped.', 'back' => 'method'])->assertOk();

        return $first;
    }

    /** A review of $title, written on $day, rated $rating and standing $status. */
    private function review(string $title, int $rating, string $status, string $day = '2026-11-29'): void
    {
        static $count = 0;
        $count++;

        DB::table('ecommerce_reviews')->insert([
            'workspace_id' => $this->business->id, 'storefront_id' => $this->store->id, 'catalog_product_id' => CatalogProduct::query()->where('title', $title)->value('id'),
            'customer_name' => "Customer {$count}", 'customer_email' => "c{$count}@example.test", 'rating' => $rating, 'title' => 'My view', 'body' => 'A few words.',
            'status' => $status, 'created_at' => Carbon::parse("{$day} 10:00:00"), 'updated_at' => Carbon::parse("{$day} 10:00:00"),
        ]);
    }

    public function test_digital_product_delivery_follows_each_digital_line_of_the_orders(): void
    {
        $this->orders();

        $delivery = $this->report('ecommerce-digital-delivery')->assertOk()->assertJsonPath('data.columns.0.label', 'Product');
        $keys     = ['group', 'ordered', 'delivered', 'waiting', 'revoked', 'downloads', 'days'];

        $this->assertSame($keys, array_column($delivery->json('data.columns'), 'key'));
        $this->assertSame([['group' => 'E-Book', 'ordered' => 3, 'delivered' => 1, 'waiting' => 1, 'revoked' => 1, 'downloads' => 2, 'days' => '1.0']], $this->rows($delivery, $keys));
        $this->assertSame('/items/'.$this->items['E-Book']->id, $delivery->json('data.rows.0.link'));
        $this->assertEquals(['group' => 'Total', 'ordered' => 3, 'delivered' => 1, 'waiting' => 1, 'revoked' => 1, 'downloads' => 2, 'days' => '1.0'], $delivery->json('data.totals'));

        $this->assertSame([['group' => 'By hand', 'ordered' => 3]], $this->rows($this->report('ecommerce-digital-delivery', ['group_by' => 'digital_method']), ['group', 'ordered']));
        $this->assertSame([['group' => 'Nov 2026', 'ordered' => 3]], $this->rows($this->report('ecommerce-digital-delivery', ['group_by' => 'month']), ['group', 'ordered']));
        // Another report's grouping is not this one's: by product.
        $this->report('ecommerce-digital-delivery', ['group_by' => 'customer'])->assertOk()->assertJsonPath('data.columns.0.label', 'Product');
    }

    public function test_the_review_summary_counts_each_products_reviews_where_they_stand(): void
    {
        $this->review('Ceramic Mug', 5, 'published');
        $this->review('Ceramic Mug', 4, 'reported');
        $this->review('Ceramic Mug', 2, 'pending');
        $this->review('Ceramic Mug', 1, 'published', '2026-11-28');
        $this->review('Tea Towel', 1, 'rejected');
        $this->review('Tea Towel', 3, 'archived');

        $reviews = $this->report('ecommerce-reviews')->assertOk()->assertJsonPath('data.title', 'Product Review Summary');
        $keys    = ['group', 'reviews', 'rating', 'shown', 'waiting', 'reported', 'rejected', 'archived', 'low'];

        $this->assertSame($keys, array_column($reviews->json('data.columns'), 'key'));
        $this->assertSame([
            ['group' => 'Ceramic Mug', 'reviews' => 3, 'rating' => '4.5', 'shown' => 2, 'waiting' => 1, 'reported' => 1, 'rejected' => 0, 'archived' => 0, 'low' => 1],
            ['group' => 'Tea Towel', 'reviews' => 2, 'rating' => null, 'shown' => 0, 'waiting' => 0, 'reported' => 0, 'rejected' => 1, 'archived' => 1, 'low' => 1],
        ], $this->rows($reviews, $keys));
        $this->assertEquals(['group' => 'Total', 'reviews' => 5, 'rating' => '4.5', 'shown' => 2, 'waiting' => 1, 'reported' => 1, 'rejected' => 1, 'archived' => 1, 'low' => 2], $reviews->json('data.totals'));
    }

    public function test_the_margin_takes_each_items_cost_now_from_its_net_sales(): void
    {
        $this->orders();

        $margin = $this->report('ecommerce-margin')->assertOk()->assertJsonPath('data.title', 'Estimated Online Sales Margin');
        $keys   = ['group', 'quantity', 'net', 'cost', 'margin', 'percent'];

        $this->assertSame($keys, array_column($margin->json('data.columns'), 'key'));
        $this->assertSame([
            ['group' => 'Ceramic Mug', 'quantity' => '5.000', 'net' => '40.00', 'cost' => '25.00', 'margin' => '15.00', 'percent' => '37.5'],
            ['group' => 'E-Book', 'quantity' => '3.000', 'net' => '12.00', 'cost' => '3.00', 'margin' => '9.00', 'percent' => '75.0'],
            ['group' => 'Tea Towel', 'quantity' => '3.000', 'net' => '9.00', 'cost' => null, 'margin' => null, 'percent' => null],
        ], $this->rows($margin, $keys));
        $this->assertEquals(['group' => 'Total of products with a cost', 'net' => '52.00', 'cost' => '28.00', 'margin' => '24.00', 'percent' => '46.2'], $margin->json('data.totals'));
        $this->assertSame(['52.00', '24.00'], array_column($margin->json('data.summary'), 'value'));
    }

    public function test_they_end_the_ecommerce_group_and_need_what_they_show(): void
    {
        $catalog = collect($this->getJson('/api/v1/reports')->assertOk()->json('data'))->where('category', 'eCommerce')->pluck('name')->values()->all();
        $this->assertSame(['Digital Product Delivery', 'Product Review Summary', 'Estimated Online Sales Margin'], array_slice($catalog, 18));
        $this->assertCount(21, $catalog);

        // With the orders alone: neither the reviews nor the margin.
        Sanctum::actingAs($this->member(Permissions::expand(['ecommerce.reports.view', 'ecommerce.orders.view'])));
        $names = collect($this->getJson('/api/v1/reports')->assertOk()->json('data'))->where('category', 'eCommerce')->pluck('name')->all();
        $this->assertContains('Digital Product Delivery', $names);
        $this->assertNotContains('Product Review Summary', $names);
        $this->assertNotContains('Estimated Online Sales Margin', $names);
        $this->report('ecommerce-margin')->assertNotFound();

        // Moderate Reviews brings the reviews, items' costs the margin.
        Sanctum::actingAs($this->member(Permissions::expand(['ecommerce.reports.view', 'ecommerce.reviews.moderate'])));
        $this->report('ecommerce-reviews')->assertOk();
        $this->report('ecommerce-digital-delivery')->assertNotFound();
        Sanctum::actingAs($this->member(Permissions::expand(['ecommerce.reports.view', 'ecommerce.orders.view', 'items.costs'])));
        $this->report('ecommerce-margin')->assertOk();
    }
}
