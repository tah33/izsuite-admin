<?php

namespace Tests\Feature;

use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\User\CustomerSubscription;
use App\Models\User\EcommerceFulfilment;
use App\Models\User\EcommerceOrder;
use App\Models\User\FeedbackRequest;
use App\Models\User\SalesDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\AsksForFeedback;
use Tests\Concerns\ChecksOutAStore;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\RunsAStorefront;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 21 Phase I1a: what a customer can be asked about (21.29) - their online
 * orders and what was shipped of them, Sales' deliveries, their subscriptions
 * and the items they bought - each while its app is on, and only to those who
 * see such records.
 */
class MarketingFeedbackSubjectsTest extends TestCase
{
    use AsksForFeedback;
    use ChecksOutAStore;
    use OffersSalesLite;
    use RefreshDatabase;
    use RunsAStorefront;
    use SignsIntoBusinesses;

    private const ORDERS = '/api/v1/ecommerce/orders';

    private int $template;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->travelTo('2026-12-21 19:30:00');
        $this->openStorefront(['Ceramic Mug' => ['sale_price' => '8.00']]);
        $this->listed('Ceramic Mug');
        $this->setUpCheckout();
        $this->turnMarketingOn();
        $this->template = $this->template();
    }

    /** What $contact can be asked about, by what it is: [about => [[type, label], ...]]. */
    private function offered(int $contact): array
    {
        return array_map(
            fn (array $records) => array_map(fn (array $record) => [$record['type'], $record['label']], $records),
            $this->getJson("/api/v1/marketing/contacts/{$contact}/feedback-options")->assertOk()->json('data.subjects'),
        );
    }

    /** An app of $family offered in every plan and turned on. */
    private function turnOn(string $key, string $family): void
    {
        Application::create(['app_key' => $key, 'name' => ucfirst($key), 'family_key' => $family, 'edition' => 'full', 'category_id' => Application::query()->value('category_id'), 'sort_order' => 80, 'is_active' => true, 'status' => 'available'])
            ->packages()->attach(Package::pluck('id'));
        $this->postJson("/api/v1/apps/{$key}/activate")->assertOk();
    }

    public function test_an_online_order_its_shipment_and_its_items_are_asked_about(): void
    {
        $this->place($this->cartWith(['ceramic-mug' => 2]), $this->order('21.00', ['payment_method_id' => $this->ids['Cash on Delivery']]))->assertCreated();
        Sanctum::actingAs($this->user);
        $order = EcommerceOrder::query()->sole();
        $karim = $order->contact_id;

        // Not before it is confirmed; then by its day here - half past seven in the evening in London is the 22nd in Dhaka - and once, not as its invoice too.
        $this->assertSame([], $this->offered($karim));
        $this->postJson(self::ORDERS."/{$order->id}/confirm")->assertOk();
        $bought = ['sale' => [['online_order', "Order {$order->number} of 22 Dec 2026"]], 'product' => [['item', 'Ceramic Mug']]];
        $this->assertSame($bought, $this->offered($karim));

        // Shipped is not delivered.
        $line = $order->lines()->where('title', 'Ceramic Mug')->sole();
        $this->postJson(self::ORDERS."/{$order->id}/shipments", ['lines' => [['id' => $line->id, 'quantity' => 2]], 'shipped_on' => '2026-12-22'])->assertOk();
        $shipment = EcommerceFulfilment::query()->sole();
        $this->assertArrayNotHasKey('delivery', $this->offered($karim));
        $this->postJson(self::ORDERS."/{$order->id}/fulfilments/{$shipment->id}/complete", ['completed_on' => '2026-12-22'])->assertOk();
        $this->assertSame([['shipment', "Shipment 1 of order {$order->number}"]], $this->offered($karim)['delivery']);

        // Its invoice counts as the order: named by the invoice, it is asked about once, as the order.
        $invoice = SalesDocument::query()->where('type', 'invoice')->where('contact_id', $karim)->sole();
        $this->ask($this->template, $karim, ['about' => 'sale', 'subject_type' => 'invoice', 'subject_id' => $invoice->id])->assertCreated()->assertJsonPath('data.subject', "Order {$order->number} of 22 Dec 2026");
        $request = FeedbackRequest::query()->sole();
        $this->assertSame(['online_order', $order->id, $order->location_id], [$request->subject_type, $request->subject_id, $request->location_id]);
        $this->ask($this->template, $karim, ['about' => 'sale', 'subject_type' => 'online_order', 'subject_id' => $order->id])->assertStatus(409);
        $this->ask($this->template, $karim, ['about' => 'delivery', 'subject_type' => 'shipment', 'subject_id' => $shipment->id])->assertCreated();
        $this->assertStringContainsString("Thank you for shipment 1 of order {$order->number}.", $this->lastMail()->htmlBody);

        // Those who see invoices and not online orders are offered neither the order nor its shipment.
        Sanctum::actingAs($this->member(['marketing.feedback.ask', 'items.view']));
        $this->assertSame(['product' => [['item', 'Ceramic Mug']]], $this->offered($karim));
    }

    public function test_a_delivery_and_a_subscription_are_asked_about_and_those_of_a_merged_contact(): void
    {
        $this->turnOn('sales', 'sales');
        $this->turnOn('subscriptions', 'subscriptions');
        $rina  = $this->person('Rina Akter');
        $mug   = $this->items['Ceramic Mug'];
        $here  = $this->business->locations()->value('id');
        $order = $this->postJson('/api/v1/sales/orders', ['contact_id' => $rina, 'document_date' => '2026-12-20', 'currency' => 'USD', 'location_id' => $here, 'lines' => [['item_id' => $mug->id, 'name' => 'Ceramic Mug', 'quantity' => '2', 'unit' => 'Piece', 'unit_price' => '8.00']]])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/sales/orders/{$order}/confirm")->assertOk();
        $line     = $this->getJson("/api/v1/sales/orders/{$order}")->json('data.lines.0.id');
        $delivery = $this->postJson("/api/v1/sales/orders/{$order}/deliveries", ['lines' => [['line_id' => $line, 'quantity' => '2']]])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/sales/deliveries/{$delivery}/ready")->assertOk();
        $this->assertSame([], $this->offered($rina));
        $this->postJson("/api/v1/sales/deliveries/{$delivery}/deliver", ['delivered_on' => '2026-12-21', 'received_by' => 'Rina Akter'])->assertOk();

        $plan = $this->postJson('/api/v1/subscriptions/plans', [
            'code' => 'MUGS', 'name' => 'Mug Club', 'currency' => 'USD', 'interval_count' => 1, 'interval_unit' => 'month', 'timing' => 'advance', 'status' => 'active',
            'lines' => [['item_id' => $mug->id, 'billing_model' => 'fixed', 'quantity' => '1', 'unit_price' => '8']],
        ])->assertCreated()->json('data');
        $made = $this->postJson('/api/v1/subscriptions/subscriptions', [
            'contact_id' => $rina, 'customer_plan_id' => $plan['id'], 'plan_version' => 1, 'location_id' => $here, 'start_date' => '2026-12-22', 'lines' => [['quantity' => null]], 'invoice_method' => 'draft',
        ])->assertCreated()->json('data.id');
        // A draft has not started.
        $this->assertSame(['delivery' => [['delivery', 'Delivery DN-00001 of 21 Dec 2026']]], $this->offered($rina));
        $subscription = CustomerSubscription::query()->findOrFail($made);
        $subscription->forceFill(['status' => CustomerSubscription::ACTIVE, 'number' => $subscription->number ?? 'SUB-00001'])->save();
        $this->assertSame([['subscription', "Subscription {$subscription->number} (Mug Club)"]], $this->offered($rina)['subscription']);

        // Merged into another contact, their delivery stays where it was made, and the one kept is asked about it.
        $salma = $this->person('Salma Begum');
        $this->postJson("/api/v1/contacts/{$salma}/merge", ['merged_id' => $rina])->assertOk();
        $this->assertSame(['delivery', 'subscription'], array_keys($this->offered($salma)));
        $this->ask($this->template, $salma, ['about' => 'delivery', 'subject_type' => 'delivery', 'subject_id' => $delivery])->assertCreated()->assertJsonPath('data.subject', 'Delivery DN-00001 of 21 Dec 2026');
        $this->ask($this->template, $rina)->assertUnprocessable()->assertJsonValidationErrors(['contact_id']);

        // Subscriptions off, they are no longer offered.
        $this->postJson('/api/v1/apps/subscriptions/deactivate')->assertOk();
        $this->assertSame(['delivery'], array_keys($this->offered($salma)));
        $this->ask($this->template, $salma, ['about' => 'subscription', 'subject_type' => 'subscription', 'subject_id' => $made])->assertUnprocessable()->assertJsonValidationErrors(['subject_id' => 'Choose which subscription it is about.']);
    }

    /** Phase I2a: whatever its location, and with no one signed in. */
    public function test_a_journey_asks_about_an_online_order_and_about_a_subscription(): void
    {
        $this->turnOn('subscriptions', 'subscriptions');
        $journeys = '/api/v1/marketing/journeys';
        $journey  = function (string $name, string $trigger, array $more = []) use ($journeys) {
            $id = $this->postJson($journeys, ['name' => $name, 'trigger' => $trigger, 'steps' => [['kind' => 'feedback', 'feedback_template_id' => $this->template]], ...$more])->assertCreated()->json('data.id');
            $this->postJson("{$journeys}/{$id}/activate")->assertOk();
        };
        $run = function (string $at) {
            $this->travelTo($at);
            $this->app['auth']->forgetGuards();
            $this->artisan('marketing:run-journeys')->assertSuccessful();
            Sanctum::actingAs($this->user);
        };
        $journey('After a Purchase', 'completed_purchase');
        $journey('Before a Renewal', 'subscription_renewal', ['trigger_days' => 3]);
        $this->travel(1)->minutes();

        // An online order's invoice enters its customer, who is asked about the order.
        $this->place($this->cartWith(['ceramic-mug' => 2]), $this->order('21.00', ['payment_method_id' => $this->ids['Cash on Delivery']]))->assertCreated();
        Sanctum::actingAs($this->user);
        $order = EcommerceOrder::query()->sole();
        $this->postJson(self::ORDERS."/{$order->id}/confirm")->assertOk();
        $run('2026-12-21 19:45:00');
        $request = FeedbackRequest::query()->sole();
        $this->assertSame(['sale', 'online_order', $order->id, "Order {$order->number} of 22 Dec 2026", $order->location_id, $order->contact_id, 'journey'], [
            $request->about, $request->subject_type, $request->subject_id, $request->subject_label, $request->location_id, $request->contact_id, $request->source,
        ]);

        // A subscription, three days before it renews.
        $rina = $this->person('Rina Akter');
        $plan = $this->postJson('/api/v1/subscriptions/plans', [
            'code' => 'MUGS', 'name' => 'Mug Club', 'currency' => 'USD', 'interval_count' => 1, 'interval_unit' => 'month', 'timing' => 'advance', 'status' => 'active', 'term_periods' => 1, 'renewal' => 'automatic',
            'lines' => [['item_id' => $this->items['Ceramic Mug']->id, 'billing_model' => 'fixed', 'quantity' => '1', 'unit_price' => '8']],
        ])->assertCreated()->json('data');
        $subscription = $this->postJson('/api/v1/subscriptions/subscriptions', [
            'contact_id' => $rina, 'customer_plan_id' => $plan['id'], 'plan_version' => 1, 'location_id' => $order->location_id, 'start_date' => '2026-12-22', 'anchor_date' => '2026-12-22', 'lines' => [['quantity' => null]], 'addons' => [],
            'invoice_method' => 'draft', 'status' => 'active', 'agreed' => true,
        ])->assertCreated()->json('data');
        CustomerSubscription::query()->whereKey($subscription['id'])->update(['status' => CustomerSubscription::ACTIVE, 'renews_on' => '2026-12-31']);
        $run('2026-12-28 03:00:00');
        $asked = FeedbackRequest::query()->where('contact_id', $rina)->sole();
        $this->assertSame(['subscription', 'subscription', $subscription['id'], "Subscription {$subscription['number']} (Mug Club)"], [$asked->about, $asked->subject_type, $asked->subject_id, $asked->subject_label]);
        $this->assertSame(['Before a Renewal'], array_column(array_column($this->getJson(self::REQUESTS."?contact_id={$rina}")->assertOk()->json('data'), 'journey'), 'name'));
    }
}
