<?php

namespace Tests\Feature;

use App\Models\User\EcommerceOrder;
use App\Models\User\SalesDocument;
use App\Services\Reports\ReportCatalog;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
 * Doc 19 Phase J3: eCommerce's sales reports (section 19.41) - at Rahman
 * Shop in Dhaka. On 29 Nov Karim Rahman's two mugs, a towel and an e-book
 * ($28 with delivery), from a Facebook campaign, confirmed; on 30 Nov Nadia
 * Islam's mug ($13), sent from Google, confirmed, paid and refunded by its
 * method; Karim's towel waiting to be confirmed, and another cancelled.
 */
class EcommerceSalesReportsTest extends TestCase
{
    use AsksForReturns;
    use ChecksOutAStore;
    use OffersSalesLite;
    use RefreshDatabase;
    use RunsAStorefront;
    use SignsInStoreCustomers;
    use SignsIntoBusinesses;

    private const RANGE = ['range' => 'custom', 'date_from' => '2026-11-29', 'date_to' => '2026-11-30'];

    private EcommerceOrder $first;

    private EcommerceOrder $second;

    protected function setUp(): void
    {
        parent::setUp();

        $this->openReturnsStore();
        $this->items['Ceramic Mug']->update(['category_id' => $this->kitchen->id, 'brand_id' => $this->business->itemBrands()->value('id')]);

        $this->first = $this->sold(['ceramic-mug' => 2, 'tea-towel' => 1, 'e-book' => 1], '28.00', ['campaign' => ['source' => 'facebook', 'medium' => 'cpc', 'campaign' => 'Winter Sale']]);

        $this->travelTo('2026-11-30 10:00:00');
        $this->second = $this->sold(['ceramic-mug' => 1], '13.00', [
            'customer' => ['name' => 'Nadia Islam', 'email' => 'nadia@example.test', 'phone' => '+8801700000002'],
            'campaign' => ['referrer' => 'https://www.google.com/search?q=mugs'],
        ]);
        $this->postJson(self::ORDERS."/{$this->second->id}/payments", ['amount' => '13.00', 'payment_date' => '2026-11-30'])->assertOk();
        $mug = SalesDocument::query()->findOrFail($this->second->refresh()->sales_document_id)->lines->first()->id;
        $this->postJson(self::ORDERS."/{$this->second->id}/refunds", ['lines' => [['line' => $mug, 'quantity' => 1, 'unit_price' => '8.00']], 'reason' => 'Chipped.', 'back' => 'method'])->assertOk();

        $this->sold(['tea-towel' => 1], '8.00', confirm: false);
        $cancelled = $this->sold(['tea-towel' => 1], '8.00', confirm: false);
        $this->postJson(self::ORDERS."/{$cancelled->id}/cancel", ['reason' => 'The customer asked us to.'])->assertOk();
    }

    /** An order of $products for $total, paid on delivery - with checkout's $fields - confirmed unless told. */
    private function sold(array $products, string $total, array $fields = [], bool $confirm = true): EcommerceOrder
    {
        $cart = $this->cartWith($products);
        $this->asCustomer(null)->withHeaders(['X-Cart-Token' => $cart])->postJson(self::STORE.'/checkout', $this->order($total, ['payment_method_id' => $this->ids['Cash on Delivery'], ...$fields]))->assertCreated();
        $this->flushHeaders();
        Sanctum::actingAs($this->user);
        $order = EcommerceOrder::query()->latest('id')->firstOrFail();

        if ($confirm) {
            $this->postJson(self::ORDERS."/{$order->id}/confirm")->assertOk();
        }

        return $order;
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

    /** A member of the business whose role holds $permissions and what they need. */
    private function as(array $permissions, ?array $locations = null): void
    {
        Sanctum::actingAs($this->member(Permissions::expand($permissions), $locations));
    }

    public function test_the_summary_counts_invoiced_orders_less_their_refunds_day_by_day(): void
    {
        $summary = $this->report('ecommerce-sales-summary')->assertOk()
            ->assertJsonPath('data.title', 'eCommerce Sales Summary')
            ->assertJsonPath('data.period', '29 Nov 2026 - 30 Nov 2026')
            ->assertJsonPath('data.chart', ['label' => 'group', 'value' => 'net']);

        $this->assertSame(['group', 'orders', 'net_sales', 'total', 'average', 'refunds', 'net'], array_column($summary->json('data.columns'), 'key'));
        $this->assertSame([
            ['group' => '29 Nov 2026', 'orders' => 1, 'net_sales' => '28.00', 'total' => '28.00', 'average' => '28.00', 'refunds' => '0.00', 'net' => '28.00'],
            ['group' => '30 Nov 2026', 'orders' => 1, 'net_sales' => '13.00', 'total' => '13.00', 'average' => '13.00', 'refunds' => '8.00', 'net' => '5.00'],
        ], $this->rows($summary, ['group', 'orders', 'net_sales', 'total', 'average', 'refunds', 'net']));
        // Only what the columns show: no tax while taxes do not show.
        $this->assertEquals(['group' => 'Total', 'orders' => 2, 'net_sales' => '41.00', 'total' => '41.00', 'average' => '20.50', 'refunds' => '8.00', 'net' => '33.00'], $summary->json('data.totals'));
        $this->assertSame(['group', 'orders', 'net_sales', 'total', 'refunds', 'average', 'net', 'link'], array_keys($summary->json('data.rows.0')));
        $this->assertSame(['Sales Before Tax', 'Refunds', 'Net Sales', 'Average Order'], array_column($summary->json('data.summary'), 'label'));
        $this->assertSame(['41.00', '8.00', '33.00', '20.50'], array_column($summary->json('data.summary'), 'value'));

        // By month, every month of the range; the quiet day before, a row of nothing.
        $this->report('ecommerce-sales-summary', ['group_by' => 'month'])->assertOk()->assertJsonPath('data.rows.0.group', 'Nov 2026')->assertJsonPath('data.rows.0.net', '33.00');
        $this->assertSame([0, 1], array_column($this->report('ecommerce-sales-summary', ['date_from' => '2026-11-28', 'date_to' => '2026-11-29'])->json('data.rows'), 'orders'));

        // A range too long to show day by day.
        $this->report('ecommerce-sales-summary', ['date_from' => '2025-01-01', 'date_to' => '2026-11-30'])->assertUnprocessable()->assertJsonValidationErrors('group_by');
    }

    public function test_the_sales_by_reports_group_one_way(): void
    {
        $this->assertSame([['group' => 'Rahman Shop', 'orders' => 2, 'net' => '33.00']], $this->rows($this->report('ecommerce-sales-by-storefront'), ['group', 'orders', 'net']));
        $this->assertSame([['group' => 'Bangladesh', 'orders' => 2, 'net' => '33.00']], $this->rows($this->report('ecommerce-sales-by-country'), ['group', 'orders', 'net']));
        $this->assertSame([['group' => 'Dhaka', 'orders' => 2, 'net' => '33.00']], $this->rows($this->report('ecommerce-sales-summary', ['group_by' => 'location']), ['group', 'orders', 'net']));

        // A customer's refunds take off their own sales; each opens their contact.
        $customers = $this->report('ecommerce-sales-by-customer')->assertJsonPath('data.title', 'Sales by Customer');
        $this->assertSame([
            ['group' => 'Karim Rahman', 'orders' => 1, 'net_sales' => '28.00', 'refunds' => '0.00', 'net' => '28.00'],
            ['group' => 'Nadia Islam', 'orders' => 1, 'net_sales' => '13.00', 'refunds' => '8.00', 'net' => '5.00'],
        ], $this->rows($customers, ['group', 'orders', 'net_sales', 'refunds', 'net']));
        $this->assertSame('/contacts/'.SalesDocument::query()->findOrFail($this->first->refresh()->sales_document_id)->contact_id, $customers->json('data.rows.0.link'));

        // The source its visit came from - its utm_source, else the site that sent it - or its campaign.
        $sources = $this->report('ecommerce-sales-by-source')->assertJsonPath('data.columns.0.label', 'Source');
        $this->assertSame([['group' => 'facebook', 'net' => '28.00'], ['group' => 'google.com', 'net' => '5.00']], $this->rows($sources, ['group', 'net']));
        $this->assertSame([['group' => 'Winter Sale', 'net' => '28.00'], ['group' => 'No campaign', 'net' => '5.00']], $this->rows($this->report('ecommerce-sales-by-source', ['group_by' => 'campaign']), ['group', 'net']));
        // Another grouping is not this report's: by source.
        $this->report('ecommerce-sales-by-source', ['group_by' => 'day'])->assertOk()->assertJsonPath('data.columns.0.label', 'Source');

        // Line by line: the products, less those refunded - delivery is no product's.
        $products = $this->report('ecommerce-sales-by-product');
        $this->assertSame(['group', 'quantity', 'net_sales', 'refunded_quantity', 'refunds', 'net'], array_column($products->json('data.columns'), 'key'));
        $this->assertSame([
            ['group' => 'Ceramic Mug', 'quantity' => '3.000', 'net_sales' => '24.00', 'refunded_quantity' => '1.000', 'refunds' => '8.00', 'net' => '16.00'],
            ['group' => 'E-Book', 'quantity' => '1.000', 'net_sales' => '4.00', 'refunded_quantity' => '0.000', 'refunds' => '0.00', 'net' => '4.00'],
            ['group' => 'Tea Towel', 'quantity' => '1.000', 'net_sales' => '3.00', 'refunded_quantity' => '0.000', 'refunds' => '0.00', 'net' => '3.00'],
        ], $this->rows($products, ['group', 'quantity', 'net_sales', 'refunded_quantity', 'refunds', 'net']));
        $this->assertSame('/items/'.$this->items['Ceramic Mug']->id, $products->json('data.rows.0.link'));
        $this->assertSame('23.00', $products->json('data.totals.net'));

        $this->assertSame([['group' => 'Kitchen', 'net' => '16.00'], ['group' => 'No category', 'net' => '7.00']], $this->rows($this->report('ecommerce-sales-by-category'), ['group', 'net']));
        $this->assertSame([['group' => 'Rahman', 'net' => '16.00'], ['group' => 'No brand', 'net' => '7.00']], $this->rows($this->report('ecommerce-sales-by-brand'), ['group', 'net']));
    }

    public function test_orders_by_status_counts_the_orders_placed_where_they_stand_now(): void
    {
        $statuses = $this->report('ecommerce-orders-by-status')->assertOk()->assertJsonPath('data.columns.0.label', 'Order Status');
        $this->assertSame([
            ['group' => 'Pending', 'orders' => 1, 'share' => '25.0', 'value' => '8.00', 'average' => '8.00'],
            ['group' => 'Confirmed', 'orders' => 2, 'share' => '50.0', 'value' => '41.00', 'average' => '20.50'],
            ['group' => 'Cancelled', 'orders' => 1, 'share' => '25.0', 'value' => '8.00', 'average' => '8.00'],
        ], $this->rows($statuses, ['group', 'orders', 'share', 'value', 'average']));
        $this->assertEquals(['group' => 'Total', 'orders' => 4, 'share' => '100.0', 'value' => '57.00', 'average' => '14.25'], $statuses->json('data.totals'));

        $this->assertSame([['group' => 'Unpaid', 'orders' => 3], ['group' => 'Partially Refunded', 'orders' => 1]], $this->rows($this->report('ecommerce-orders-by-status', ['group_by' => 'payment_status']), ['group', 'orders']));
        $this->report('ecommerce-orders-by-status', ['group_by' => 'delivery_status'])->assertOk()->assertJsonPath('data.columns.0.label', 'Delivery Status')->assertJsonPath('data.totals.orders', 4);
        // Another report's grouping is not this one's: by order status.
        $this->report('ecommerce-orders-by-status', ['group_by' => 'day'])->assertOk()->assertJsonPath('data.columns.0.label', 'Order Status');

        // The day before had none.
        $this->report('ecommerce-orders-by-status', ['date_from' => '2026-11-28', 'date_to' => '2026-11-28'])->assertOk()->assertJsonPath('data.rows', [])->assertJsonPath('data.totals.orders', 0);
    }

    public function test_a_storefront_or_location_narrows_them(): void
    {
        $this->getJson('/api/v1/reports/ecommerce/choices')->assertOk()->assertJsonPath('data.storefronts', [['id' => $this->store->id, 'name' => 'Rahman Shop']]);

        $this->report('ecommerce-sales-summary', ['storefront_id' => $this->store->id])->assertOk()
            ->assertJsonPath('data.period', '29 Nov 2026 - 30 Nov 2026 · Rahman Shop')
            ->assertJsonPath('data.totals.net', '33.00');
        $this->report('ecommerce-sales-summary', ['storefront_id' => 999])->assertUnprocessable()->assertJsonValidationErrors(['storefront_id' => 'Choose one of your storefronts.']);

        // A member at another location: none of its storefront or orders.
        $elsewhere = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Chattogram', 'code' => 'CTG']);
        $this->as(['ecommerce.reports.view', 'ecommerce.orders.view'], [$elsewhere->id]);
        $this->getJson('/api/v1/reports/ecommerce/choices')->assertOk()->assertJsonPath('data.storefronts', []);
        $this->report('ecommerce-sales-summary')->assertOk()->assertJsonPath('data.totals.orders', 0)->assertJsonPath('data.totals.net', '0.00');
        $this->report('ecommerce-orders-by-status')->assertOk()->assertJsonPath('data.totals.orders', 0);
        $this->report('ecommerce-sales-summary', ['storefront_id' => $this->store->id])->assertUnprocessable()->assertJsonValidationErrors('storefront_id');
    }

    public function test_they_need_view_ecommerce_reports_and_the_orders_and_their_export_its_own(): void
    {
        $catalog = collect($this->getJson('/api/v1/reports')->assertOk()->json('data'))->where('category', 'eCommerce');
        $this->assertSame([
            'eCommerce Sales Summary', 'Orders by Status', 'Sales by Storefront', 'Sales by Product', 'Sales by Category', 'Sales by Brand',
            'Sales by Country or Region', 'Sales by Customer', 'Sales by Source or Campaign',
        ], $catalog->pluck('name')->take(9)->values()->all());
        $this->assertSame(['period', 'group_by', 'location', 'storefront'], $catalog->firstWhere('key', 'ecommerce-sales-summary')['filters']);
        $this->assertContains('Orders by Status', array_column(ReportCatalog::namesFor('ecommerce'), 'name'));
        $this->assertContains('ecommerce.reports.view', Permissions::forTemplate('manager', ['ecommerce']));
        $this->assertContains('ecommerce.reports.export', Permissions::forTemplate('manager', ['ecommerce']));
        $this->assertContains('ecommerce.reports.view', Permissions::forTemplate('view_only', ['ecommerce']));
        $this->assertNotContains('ecommerce.reports.export', Permissions::forTemplate('view_only', ['ecommerce']));
        $this->assertSame(['reports.view', 'ecommerce.store.view'], array_values(array_intersect(Permissions::requires('ecommerce.reports.view'), ['reports.view', 'ecommerce.store.view'])));
        $group = collect($this->getJson('/api/v1/roles/permissions')->assertOk()->json('data'))->firstWhere('key', 'ecommerce.reports');
        $this->assertSame('eCommerce Reports', $group['label'] ?? $group['name'] ?? null);

        // Reports' View and eCommerce's orders, without View eCommerce Reports: none of them.
        $this->as(['reports.view', 'ecommerce.orders.view']);
        $this->assertSame([], collect($this->getJson('/api/v1/reports')->assertOk()->json('data'))->where('category', 'eCommerce')->all());
        $this->report('ecommerce-sales-summary')->assertNotFound()->assertJsonPath('message', 'There is no such report, or its app is not on.');
        $this->getJson('/api/v1/reports/ecommerce/choices')->assertForbidden();

        // View eCommerce Reports alone brings Reports' View, but not the orders it counts.
        $this->as(['ecommerce.reports.view']);
        $this->assertSame([], collect($this->getJson('/api/v1/reports')->assertOk()->json('data'))->where('category', 'eCommerce')->all());
        $this->getJson('/api/v1/reports/ecommerce/choices')->assertOk();

        // With the orders: each runs - and, with Reports' Export alone, its data stays.
        $this->as(['ecommerce.reports.view', 'ecommerce.orders.view', 'reports.export']);
        $this->report('ecommerce-sales-summary')->assertOk()->assertJsonPath('data.totals.net', '33.00');
        $this->get('/api/v1/reports/ecommerce-sales-summary/export?'.http_build_query(self::RANGE), ['Accept' => 'application/json'])->assertForbidden();
        $this->get('/api/v1/reports/ecommerce-orders-by-status/excel?'.http_build_query(self::RANGE), ['Accept' => 'application/json'])->assertForbidden();

        // Export eCommerce Data: as CSV, its rows then its totals.
        $this->as(['ecommerce.reports.export', 'ecommerce.orders.view']);
        $csv = $this->get('/api/v1/reports/ecommerce-sales-summary/export?'.http_build_query(self::RANGE))->assertOk()->streamedContent();
        $this->assertStringContainsString('"30 Nov 2026",1,13.00,13.00,13.00,8.00,5.00', $csv);
        $this->assertStringContainsString('Total,2,41.00,41.00,20.50,8.00,33.00', $csv);
        $this->get('/api/v1/reports/ecommerce-orders-by-status/excel?'.http_build_query(self::RANGE))->assertOk();
    }
}
