<?php

namespace Tests\Feature;

use App\Models\User\EcommerceFulfilment;
use App\Models\User\EcommerceOrder;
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
 * Doc 19 Phase J4b: eCommerce's delivery and promotion reports (section
 * 19.41) - at Rahman Shop, its Standard delivery $5 in 2 to 4 days. On 29 Nov
 * Karim Rahman's two mugs and a towel with the code SAVE10 ($22.10) and Nadia
 * Islam's mug ($13), each sent by Standard that day; Salma Begum's towel to
 * collect at Dhaka ($3), ready that day; another of Karim's with SAVE10,
 * cancelled. Salma's collected on 30 Nov, Karim's arrived on 2 Dec - on
 * time - and Nadia's on 5 Dec, late.
 */
class EcommerceDeliveryReportsTest extends TestCase
{
    use AsksForReturns;
    use ChecksOutAStore;
    use OffersSalesLite;
    use RefreshDatabase;
    use RunsAStorefront;
    use SignsInStoreCustomers;
    use SignsIntoBusinesses;

    private const RANGE = ['range' => 'custom', 'date_from' => '2026-11-29', 'date_to' => '2026-12-05'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->openReturnsStore();
        $this->postJson('/api/v1/ecommerce/discounts', ['name' => 'Summer Sale', 'code' => 'SAVE10', 'kind' => 'percentage', 'value' => 10, 'applies_to' => 'order'])->assertCreated();

        $karim = $this->sold(['ceramic-mug' => 2, 'tea-towel' => 1], '22.10', ['discount_code' => 'SAVE10']);
        $this->ship($karim, ['Ceramic Mug' => 2, 'Tea Towel' => 1]);
        $nadia = $this->sold(['ceramic-mug' => 1], '13.00', ['customer' => ['name' => 'Nadia Islam', 'email' => 'nadia@example.test', 'phone' => '+8801700000002']]);
        $this->ship($nadia, ['Ceramic Mug' => 1]);
        $salma = $this->sold(['tea-towel' => 1], '3.00', [
            'customer' => ['name' => 'Salma Begum', 'email' => 'salma@example.test', 'phone' => '+8801700000003'],
            'delivery' => 'pickup', 'shipping_method_id' => null, 'pickup_point_id' => $this->ids['Dhaka'], 'payment_method_id' => $this->ids['Pay at the Shop'],
        ]);
        $this->postJson(self::ORDERS."/{$salma->id}/pickup", ['ready_on' => self::TODAY])->assertOk();
        $cancelled = $this->sold(['ceramic-mug' => 2, 'tea-towel' => 1], '22.10', ['discount_code' => 'SAVE10'], confirm: false);
        $this->postJson(self::ORDERS."/{$cancelled->id}/cancel", ['reason' => 'Ordered twice.'])->assertOk();

        $this->completed($salma, '2026-11-30');
        $this->completed($karim, '2026-12-02');
        $this->completed($nadia, '2026-12-05');
    }

    /** An order of $products for $total, paid on delivery by Standard unless $fields say - confirmed unless told. */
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

    /** $order's shipment or pickup delivered or collected on $day, marked so that day. */
    private function completed(EcommerceOrder $order, string $day): void
    {
        $this->travelTo("{$day} 10:00:00");
        $fulfilment = EcommerceFulfilment::query()->where('ecommerce_order_id', $order->id)->sole();
        $this->postJson(self::ORDERS."/{$order->id}/fulfilments/{$fulfilment->id}/complete", ['completed_on' => $day])->assertOk();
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

    public function test_shipping_method_performance_follows_the_orders_by_their_delivery(): void
    {
        $methods = $this->report('ecommerce-shipping-methods')->assertOk()->assertJsonPath('data.title', 'Shipping Method Performance');
        $keys    = ['group', 'orders', 'charged', 'average', 'free', 'delivered', 'days'];

        $this->assertSame($keys, array_column($methods->json('data.columns'), 'key'));
        $this->assertSame([
            ['group' => 'Standard', 'orders' => 2, 'charged' => '10.00', 'average' => '5.00', 'free' => 0, 'delivered' => 2, 'days' => '4.5'],
            ['group' => 'Pickup - Dhaka', 'orders' => 1, 'charged' => '0.00', 'average' => '0.00', 'free' => 1, 'delivered' => 1, 'days' => '1.0'],
        ], $this->rows($methods, $keys));
        $this->assertEquals(['group' => 'Total', 'orders' => 3, 'charged' => '10.00', 'average' => '3.33', 'free' => 1, 'delivered' => 3, 'days' => '3.3'], $methods->json('data.totals'));
    }

    public function test_fulfilment_performance_times_each_shipment_and_pickup(): void
    {
        $fulfilment = $this->report('ecommerce-fulfilment')->assertOk()->assertJsonPath('data.columns.0.label', 'Month');
        $keys       = ['group', 'sent', 'days_to_send', 'delivered', 'days_to_deliver', 'on_time', 'late', 'on_time_rate', 'out'];

        $this->assertSame($keys, array_column($fulfilment->json('data.columns'), 'key'));
        $this->assertSame([
            ['group' => 'Nov 2026', 'sent' => 3, 'days_to_send' => '0.0', 'delivered' => 3, 'days_to_deliver' => '3.3', 'on_time' => 1, 'late' => 1, 'on_time_rate' => '50.0', 'out' => 0],
            ['group' => 'Dec 2026', 'sent' => 0, 'days_to_send' => null, 'delivered' => 0, 'days_to_deliver' => null, 'on_time' => 0, 'late' => 0, 'on_time_rate' => null, 'out' => 0],
        ], $this->rows($fulfilment, $keys));
        $this->assertEquals(['group' => 'Total', 'sent' => 3, 'days_to_send' => '0.0', 'delivered' => 3, 'days_to_deliver' => '3.3', 'on_time' => 1, 'late' => 1, 'on_time_rate' => '50.0', 'out' => 0], $fulfilment->json('data.totals'));

        $this->assertSame([['group' => 'No carrier', 'sent' => 2, 'late' => 1], ['group' => 'Collected', 'sent' => 1, 'late' => 0]], $this->rows($this->report('ecommerce-fulfilment', ['group_by' => 'carrier']), ['group', 'sent', 'late']));
        $this->assertSame([['group' => 'Standard', 'on_time_rate' => '50.0'], ['group' => 'Pickup - Dhaka', 'on_time_rate' => null]], $this->rows($this->report('ecommerce-fulfilment', ['group_by' => 'delivery_method']), ['group', 'on_time_rate']));
        $this->assertSame([['group' => 'Dhaka', 'sent' => 3]], $this->rows($this->report('ecommerce-fulfilment', ['group_by' => 'sent_from']), ['group', 'sent']));
        // Another report's grouping is not this one's: by month.
        $this->report('ecommerce-fulfilment', ['group_by' => 'customer'])->assertOk()->assertJsonPath('data.columns.0.label', 'Month');

        // Sent the day before none.
        $this->report('ecommerce-fulfilment', ['date_from' => '2026-11-28', 'date_to' => '2026-11-28', 'group_by' => 'day'])->assertOk()->assertJsonPath('data.rows.0.sent', 0)->assertJsonPath('data.totals.sent', 0);
    }

    public function test_discount_usage_counts_each_discount_the_orders_took(): void
    {
        $discounts = $this->report('ecommerce-discounts')->assertOk()->assertJsonPath('data.title', 'Discount and Promotion Usage');
        $keys      = ['group', 'code', 'kind', 'orders', 'given', 'value', 'average'];

        $this->assertSame($keys, array_column($discounts->json('data.columns'), 'key'));
        // The cancelled order's use aside.
        $this->assertSame([['group' => 'Summer Sale', 'code' => 'SAVE10', 'kind' => 'Percentage', 'orders' => 1, 'given' => '1.90', 'value' => '22.10', 'average' => '1.90']], $this->rows($discounts, $keys));
        $this->assertEquals(['group' => 'Total', 'orders' => 1, 'given' => '1.90', 'value' => '22.10', 'average' => '1.90'], $discounts->json('data.totals'));
        $this->assertSame(['1.90', '22.10'], array_column($discounts->json('data.summary'), 'value'));
    }

    public function test_they_join_the_ecommerce_group_in_its_order(): void
    {
        $catalog = collect($this->getJson('/api/v1/reports')->assertOk()->json('data'))->where('category', 'eCommerce')->pluck('name')->values()->all();

        $this->assertSame([
            'Payment Method Performance', 'Payment Failures', 'Shipping Method Performance', 'Fulfilment Performance', 'Average Order Value', 'Discount and Promotion Usage',
        ], array_slice($catalog, 9, 6));
    }
}
