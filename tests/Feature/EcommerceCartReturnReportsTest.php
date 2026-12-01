<?php

namespace Tests\Feature;

use App\Models\User\EcommerceCart;
use App\Models\User\EcommerceOrder;
use App\Models\User\EcommerceReturn;
use App\Models\User\SalesDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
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
 * Doc 19 Phase J5a: eCommerce's cart, return and refund reports (section
 * 19.41) - at Rahman Shop, on 29 and 30 Nov.
 */
class EcommerceCartReturnReportsTest extends TestCase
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

    /** A guest's cart of $products started now, then as $fields say: its token. */
    private function cart(array $products, array $fields = []): string
    {
        $this->asCustomer(null);
        $token = $this->cartWith($products);
        EcommerceCart::query()->latest('id')->firstOrFail()->forceFill($fields)->save();
        $this->flushHeaders();
        Sanctum::actingAs($this->user);

        return $token;
    }

    /**
     * On 29 Nov four carts started: Karim Rahman's two mugs, abandoned at
     * noon, its recovery e-mail sent on 30 Nov and placed after it (EC-00001);
     * Salma Begum's towel, abandoned; a mug with no customer yet; Nadia
     * Islam's towel, abandoned and used again since.
     */
    private function carts(): void
    {
        $abandoned = ['status' => EcommerceCart::ABANDONED, 'abandoned_at' => Carbon::parse('2026-11-29 12:00:00')];
        $karim     = $this->cart(['ceramic-mug' => 2], [...$abandoned, 'customer_name' => 'Karim Rahman', 'customer_email' => 'karim@example.test', 'marketing' => true]);
        $this->cart(['tea-towel' => 1], [...$abandoned, 'customer_name' => 'Salma Begum', 'customer_email' => 'salma@example.test']);
        $this->cart(['ceramic-mug' => 1]);
        $this->cart(['tea-towel' => 1], [...$abandoned, 'status' => EcommerceCart::ACTIVE, 'customer_name' => 'Nadia Islam', 'customer_email' => 'nadia@example.test', 'marketing' => true]);

        $this->travelTo('2026-11-30 10:00:00');
        EcommerceCart::query()->orderBy('id')->firstOrFail()->forceFill(['recovery_sent_at' => Carbon::parse('2026-11-30 09:00:00')])->save();
        $this->asCustomer(null)->withHeaders(['X-Cart-Token' => $karim])->postJson(self::STORE.'/checkout', $this->order('21.00', ['payment_method_id' => $this->ids['Cash on Delivery']]))->assertCreated();
        $this->flushHeaders();
        Sanctum::actingAs($this->user);
    }

    public function test_the_abandoned_cart_report_lists_each_cart_abandoned_and_where_it_stands(): void
    {
        $this->carts();

        $report = $this->report('ecommerce-abandoned-carts')->assertOk()->assertJsonPath('data.title', 'Abandoned Cart Report');
        $keys   = ['date', 'customer', 'now', 'email', 'storefront', 'items', 'currency', 'value', 'marketing', 'recovery'];

        $this->assertSame($keys, array_column($report->json('data.columns'), 'key'));
        $this->assertSame([
            ['date' => '2026-11-29', 'customer' => 'Karim Rahman', 'now' => 'Recovered EC-00001', 'email' => 'karim@example.test', 'storefront' => 'Rahman Shop', 'items' => '2.000', 'currency' => 'USD', 'value' => '16.00', 'marketing' => 'Yes', 'recovery' => '2026-11-30'],
            ['date' => '2026-11-29', 'customer' => 'Salma Begum', 'now' => 'Abandoned', 'email' => 'salma@example.test', 'storefront' => 'Rahman Shop', 'items' => '1.000', 'currency' => 'USD', 'value' => '3.00', 'marketing' => 'No', 'recovery' => null],
            ['date' => '2026-11-29', 'customer' => 'Nadia Islam', 'now' => 'Active again', 'email' => 'nadia@example.test', 'storefront' => 'Rahman Shop', 'items' => '1.000', 'currency' => 'USD', 'value' => '3.00', 'marketing' => 'Yes', 'recovery' => null],
        ], $this->rows($report, $keys));
        $this->assertSame('/ecommerce/orders/'.EcommerceOrder::query()->value('id'), $report->json('data.rows.0.link'));
        $this->assertNull($report->json('data.rows.1.link'));
        $this->assertEquals(['date' => 'Total', 'items' => '4.000', 'currency' => 'USD', 'value' => '22.00'], $report->json('data.totals'));
        $this->assertSame(['22.00', '16.00'], array_column($report->json('data.summary'), 'value'));
    }

    public function test_cart_conversion_counts_the_carts_started_where_they_stand(): void
    {
        $this->carts();

        $conversion = $this->report('ecommerce-cart-conversion')->assertOk()->assertJsonPath('data.columns.0.label', 'Month');
        $keys       = ['group', 'carts', 'checkout', 'abandoned', 'placed', 'recovered', 'rate', 'checkout_rate'];

        $this->assertSame($keys, array_column($conversion->json('data.columns'), 'key'));
        $this->assertSame([['group' => 'Nov 2026', 'carts' => 4, 'checkout' => 3, 'abandoned' => 3, 'placed' => 1, 'recovered' => 1, 'rate' => '25.0', 'checkout_rate' => '33.3']], $this->rows($conversion, $keys));
        $this->assertEquals(['group' => 'Total', 'carts' => 4, 'checkout' => 3, 'abandoned' => 3, 'placed' => 1, 'recovered' => 1, 'rate' => '25.0', 'checkout_rate' => '33.3'], $conversion->json('data.totals'));

        $this->assertSame([['group' => '29 Nov 2026', 'carts' => 4], ['group' => '30 Nov 2026', 'carts' => 0]], $this->rows($this->report('ecommerce-cart-conversion', ['group_by' => 'day']), ['group', 'carts']));
        $this->assertSame([['group' => 'Rahman Shop', 'carts' => 4]], $this->rows($this->report('ecommerce-cart-conversion', ['group_by' => 'storefront']), ['group', 'carts']));
    }

    public function test_the_return_and_refund_report_counts_returns_asked_and_refunds_made(): void
    {
        // EC-00001: a mug sent back as damaged, received and refunded by its method - completed.
        $first = $this->placed();
        $this->postJson(self::ORDERS."/{$first->id}/payments", ['amount' => '28.00', 'payment_date' => self::TODAY])->assertOk();
        $this->ship($first);
        $id = $this->asked($first);
        Sanctum::actingAs($this->user);
        $this->postJson(self::RETURNS."/{$id}/approve")->assertOk();
        $this->postJson(self::RETURNS."/{$id}/receive", ['received_on' => self::TODAY, 'lines' => [['id' => EcommerceReturn::query()->findOrFail($id)->lines->sole()->id, 'condition' => 'damaged']]])->assertOk();
        $mug = SalesDocument::query()->findOrFail($first->refresh()->sales_document_id)->lines->first()->id;
        $this->postJson(self::ORDERS."/{$first->id}/refunds", ['lines' => [['line' => $mug, 'quantity' => 1, 'unit_price' => '8.00']], 'reason' => 'It arrived chipped.', 'back' => 'method', 'return_id' => $id])->assertOk();

        // EC-00002, on 30 Nov: a mug no longer needed, a replacement asked for, rejected; its towel refunded without a return.
        $this->travelTo('2026-11-30 10:00:00');
        $second = $this->placed();
        $this->postJson(self::ORDERS."/{$second->id}/payments", ['amount' => '28.00', 'payment_date' => '2026-11-30'])->assertOk();
        $this->postJson(self::ORDERS."/{$second->id}/shipments", [
            'lines' => [['id' => $this->line($second, 'Ceramic Mug')->id, 'quantity' => 2], ['id' => $this->line($second, 'Tea Towel')->id, 'quantity' => 0]], 'shipped_on' => '2026-11-30',
        ])->assertOk();
        $rejected = $this->asked($second, ['reason' => 'unwanted', 'resolution' => 'replacement']);
        Sanctum::actingAs($this->user);
        $this->postJson(self::RETURNS."/{$rejected}/reject", ['reason' => 'Opened mugs are not taken back.'])->assertOk();
        $towel = SalesDocument::query()->findOrFail($second->refresh()->sales_document_id)->lines->get(1)->id;
        $this->postJson(self::ORDERS."/{$second->id}/refunds", ['lines' => [['line' => $towel, 'quantity' => 1, 'unit_price' => '3.00']], 'reason' => 'Never sent.', 'back' => 'method'])->assertOk();

        $report = $this->report('ecommerce-returns-refunds')->assertOk()->assertJsonPath('data.columns.0.label', 'Month');
        $keys   = ['group', 'returns', 'items', 'completed', 'closed', 'refunds', 'credited', 'paid_back', 'kept'];

        $this->assertSame($keys, array_column($report->json('data.columns'), 'key'));
        $this->assertSame([['group' => 'Nov 2026', 'returns' => 2, 'items' => '2.000', 'completed' => 1, 'closed' => 1, 'refunds' => 2, 'credited' => '11.00', 'paid_back' => '11.00', 'kept' => '0.00']], $this->rows($report, $keys));
        $this->assertSame(['11.00', '11.00'], array_column($report->json('data.summary'), 'value'));

        $this->assertSame([
            ['group' => 'Damaged', 'returns' => 1, 'completed' => 1, 'closed' => 0, 'refunds' => 1, 'credited' => '8.00'],
            ['group' => 'No longer needed', 'returns' => 1, 'completed' => 0, 'closed' => 1, 'refunds' => 0, 'credited' => '0.00'],
            ['group' => 'No return - the order refunded', 'returns' => 0, 'completed' => 0, 'closed' => 0, 'refunds' => 1, 'credited' => '3.00'],
        ], $this->rows($this->report('ecommerce-returns-refunds', ['group_by' => 'return_reason']), ['group', 'returns', 'completed', 'closed', 'refunds', 'credited']));
        $this->assertSame(['A refund', 'A replacement', 'No return - the order refunded'], array_column($this->report('ecommerce-returns-refunds', ['group_by' => 'resolution'])->json('data.rows'), 'group'));
        $this->assertSame([['group' => '29 Nov 2026', 'returns' => 1, 'refunds' => 1], ['group' => '30 Nov 2026', 'returns' => 1, 'refunds' => 1]], $this->rows($this->report('ecommerce-returns-refunds', ['group_by' => 'day']), ['group', 'returns', 'refunds']));
    }

    public function test_they_join_the_ecommerce_group_in_its_order(): void
    {
        $catalog = collect($this->getJson('/api/v1/reports')->assertOk()->json('data'))->where('category', 'eCommerce')->pluck('name')->values()->all();

        $this->assertSame(['Abandoned Cart Report', 'Cart Conversion Rate', 'Return and Refund Report'], array_slice($catalog, 15, 3));
    }
}
