<?php

namespace Tests\Feature;

use App\Models\User\EcommerceOrder;
use App\Models\User\EcommercePaymentFailure;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
 * Doc 19 Phase J4a: eCommerce's payment reports and its Average Order Value
 * (section 19.41) - at Rahman Shop. On 29 Nov Karim Rahman's $28 order, paid
 * on delivery, confirmed and paid; Nadia Islam's $13 mug by bank transfer,
 * confirmed, its payment marked failed. On 30 Nov Nadia's marked failed
 * again, then paid; Karim's $8 towel by bank transfer marked failed and
 * cancelled; Salma Begum's $8 towel, paid on delivery, waiting.
 */
class EcommercePaymentReportsTest extends TestCase
{
    use AsksForReturns;
    use ChecksOutAStore;
    use OffersSalesLite;
    use RefreshDatabase;
    use RunsAStorefront;
    use SignsInStoreCustomers;
    use SignsIntoBusinesses;

    private const RANGE = ['range' => 'custom', 'date_from' => '2026-11-29', 'date_to' => '2026-11-30'];

    private EcommerceOrder $nadia;

    protected function setUp(): void
    {
        parent::setUp();

        $this->openReturnsStore();

        $karim = $this->sold(['ceramic-mug' => 2, 'tea-towel' => 1, 'e-book' => 1], '28.00', 'Cash on Delivery');
        $this->postJson(self::ORDERS."/{$karim->id}/payments", ['amount' => '28.00', 'payment_date' => '2026-11-29'])->assertOk();
        $this->nadia = $this->sold(['ceramic-mug' => 1], '13.00', 'Bank Transfer', ['customer' => ['name' => 'Nadia Islam', 'email' => 'nadia@example.test', 'phone' => '+8801700000002']]);
        $this->postJson(self::ORDERS."/{$this->nadia->id}/payment-failed", ['reason' => 'The transfer did not arrive.'])->assertOk();

        $this->travelTo('2026-11-30 10:00:00');
        $this->postJson(self::ORDERS."/{$this->nadia->id}/payment-failed", ['reason' => 'Still nothing.'])->assertOk();
        $this->postJson(self::ORDERS."/{$this->nadia->id}/payments", ['amount' => '13.00', 'payment_date' => '2026-11-30'])->assertOk();
        $towel = $this->sold(['tea-towel' => 1], '8.00', 'Bank Transfer', confirm: false);
        $this->postJson(self::ORDERS."/{$towel->id}/payment-failed", ['reason' => 'No transfer.'])->assertOk();
        $this->postJson(self::ORDERS."/{$towel->id}/cancel", ['reason' => 'Never paid.'])->assertOk();
        $this->sold(['tea-towel' => 1], '8.00', 'Cash on Delivery', ['customer' => ['name' => 'Salma Begum', 'email' => 'salma@example.test', 'phone' => '+8801700000003']], confirm: false);
    }

    /** An order of $products for $total by $method - with checkout's $fields - confirmed unless told. */
    private function sold(array $products, string $total, string $method, array $fields = [], bool $confirm = true): EcommerceOrder
    {
        $cart = $this->cartWith($products);
        $this->asCustomer(null)->withHeaders(['X-Cart-Token' => $cart])->postJson(self::STORE.'/checkout', $this->order($total, ['payment_method_id' => $this->ids[$method], ...$fields]))->assertCreated();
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

    public function test_payment_method_performance_follows_the_orders_placed_by_their_method(): void
    {
        $methods = $this->report('ecommerce-payment-methods')->assertOk()->assertJsonPath('data.title', 'Payment Method Performance');
        $keys    = ['group', 'orders', 'value', 'paid', 'paid_rate', 'received', 'failures', 'cancelled'];

        $this->assertSame($keys, array_column($methods->json('data.columns'), 'key'));
        $this->assertSame([
            ['group' => 'Bank Transfer', 'orders' => 2, 'value' => '21.00', 'paid' => 1, 'paid_rate' => '100.0', 'received' => '13.00', 'failures' => 3, 'cancelled' => 1],
            ['group' => 'Cash on Delivery', 'orders' => 2, 'value' => '36.00', 'paid' => 1, 'paid_rate' => '50.0', 'received' => '28.00', 'failures' => 0, 'cancelled' => 0],
        ], $this->rows($methods, $keys));
        $this->assertEquals(['group' => 'Total', 'orders' => 4, 'value' => '57.00', 'paid' => 2, 'paid_rate' => '66.7', 'received' => '41.00', 'failures' => 3, 'cancelled' => 1], $methods->json('data.totals'));
        $this->assertSame(['57.00', '41.00'], array_column($methods->json('data.summary'), 'value'));

        // The day before: none placed.
        $this->report('ecommerce-payment-methods', ['date_from' => '2026-11-28', 'date_to' => '2026-11-28'])->assertOk()->assertJsonPath('data.rows', [])->assertJsonPath('data.totals.paid_rate', null);
    }

    public function test_payment_failures_lists_each_time_a_payment_was_marked_failed(): void
    {
        $failures = $this->report('ecommerce-payment-failures')->assertOk();
        $keys     = ['date', 'order', 'customer', 'method', 'currency', 'owed', 'reason', 'by', 'now'];

        $this->assertSame($keys, array_column($failures->json('data.columns'), 'key'));
        $rows = $this->rows($failures, $keys);
        $this->assertSame([
            ['date' => '2026-11-29', 'order' => 'EC-00002', 'customer' => 'Nadia Islam', 'method' => 'Bank Transfer', 'currency' => 'USD', 'owed' => '13.00', 'reason' => 'The transfer did not arrive.', 'by' => $this->user->name, 'now' => 'Paid'],
            ['date' => '2026-11-30', 'order' => 'EC-00002', 'customer' => 'Nadia Islam', 'method' => 'Bank Transfer', 'currency' => 'USD', 'owed' => '13.00', 'reason' => 'Still nothing.', 'by' => $this->user->name, 'now' => 'Paid'],
        ], array_slice($rows, 0, 2));
        $this->assertSame(['2026-11-30', 'EC-00003', 'Karim Rahman', '8.00', 'No transfer.'], [$rows[2]['date'], $rows[2]['order'], $rows[2]['customer'], $rows[2]['owed'], $rows[2]['reason']]);
        $this->assertSame("/ecommerce/orders/{$this->nadia->id}", $failures->json('data.rows.0.link'));
        $this->assertEquals(['date' => 'Total', 'owed' => '34.00', 'currency' => 'USD'], $failures->json('data.totals'));

        // Kept as each was marked: the order's method, what it owed, why and by whom.
        $this->assertDatabaseHas('ecommerce_payment_failures', ['ecommerce_order_id' => $this->nadia->id, 'ecommerce_payment_method_id' => $this->ids['Bank Transfer'], 'method_type' => 'bank_transfer', 'reported' => false, 'reason' => 'Still nothing.', 'created_by' => $this->user->id]);
    }

    public function test_the_average_order_counts_each_invoiced_order_once(): void
    {
        $average = $this->report('ecommerce-average-order')->assertOk()->assertJsonPath('data.chart', ['label' => 'group', 'value' => 'average']);
        $keys    = ['group', 'orders', 'total', 'average', 'net_sales', 'average_net', 'items', 'per_order'];

        $this->assertSame($keys, array_column($average->json('data.columns'), 'key'));
        $this->assertSame([
            ['group' => '29 Nov 2026', 'orders' => 2, 'total' => '41.00', 'average' => '20.50', 'net_sales' => '41.00', 'average_net' => '20.50', 'items' => '5.000', 'per_order' => '2.50'],
            ['group' => '30 Nov 2026', 'orders' => 0, 'total' => '0.00', 'average' => null, 'net_sales' => '0.00', 'average_net' => null, 'items' => '0.000', 'per_order' => null],
        ], $this->rows($average, $keys));
        $this->assertSame(['20.50', '20.50'], array_column($average->json('data.summary'), 'value'));

        $this->assertSame([['group' => 'Rahman Shop', 'orders' => 2, 'average' => '20.50']], $this->rows($this->report('ecommerce-average-order', ['group_by' => 'storefront']), ['group', 'orders', 'average']));
        $this->assertSame('Day', $this->report('ecommerce-average-order', ['group_by' => 'customer'])->json('data.columns.0.label'));
    }

    public function test_they_join_the_ecommerce_group_and_need_its_reports_and_the_orders(): void
    {
        $catalog = collect($this->getJson('/api/v1/reports')->assertOk()->json('data'))->where('category', 'eCommerce')->pluck('name')->values()->all();
        $this->assertSame(['Payment Method Performance', 'Payment Failures', 'Average Order Value'], array_values(array_intersect(array_slice($catalog, 9), ['Payment Method Performance', 'Payment Failures', 'Average Order Value'])));

        Sanctum::actingAs($this->member(\App\Support\Permissions::expand(['reports.view', 'ecommerce.orders.view'])));
        $this->report('ecommerce-payment-failures')->assertNotFound();
        Sanctum::actingAs($this->member(\App\Support\Permissions::expand(['ecommerce.reports.view', 'ecommerce.orders.view'])));
        $this->report('ecommerce-payment-failures')->assertOk()->assertJsonCount(3, 'data.rows');
    }

    public function test_the_migration_fills_in_the_failures_marked_before_it(): void
    {
        $migration = require database_path('migrations/2025_01_01_000259_create_ecommerce_payment_failures.php');
        $migration->down();
        $migration->up();

        // One for each an order counted, dated as its e-mails went - the latest with its why - without what it owed or by whom.
        $nadia = EcommercePaymentFailure::query()->where('ecommerce_order_id', $this->nadia->id)->orderBy('id')->get();
        $this->assertSame([null, 'Still nothing.'], $nadia->pluck('reason')->all());
        $this->assertSame(['2026-11-29', '2026-11-30'], $nadia->map(fn (EcommercePaymentFailure $failure) => $failure->created_at->toDateString())->all());
        $this->assertSame(['Bank Transfer', 'Bank Transfer'], $nadia->pluck('method_name')->all());
        $this->assertNull($nadia[0]->owed);
        $this->assertNull($nadia[0]->created_by);
        $this->assertSame(3, DB::table('ecommerce_payment_failures')->count());

        $this->report('ecommerce-payment-failures')->assertOk()->assertJsonPath('data.rows.0.reason', 'Not recorded')->assertJsonPath('data.rows.0.by', 'Not recorded')->assertJsonPath('data.rows.0.owed', null);
    }
}
