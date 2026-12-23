<?php

namespace Tests\Feature;

use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\User\EcommerceCart;
use App\Models\User\EcommerceOrder;
use App\Models\User\PriceList;
use App\Services\Api\Ecommerce\EcommerceCartRecovery;
use App\Support\FeatureCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\ChecksOutAStore;
use Tests\Concerns\HoldsFeaturesBack;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\RunsAStorefront;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * A storefront's currencies (Doc 19 section 19.4): those its visitors choose
 * among, and what they see, buy and are billed in then. The business keeps
 * its books in US dollars; a euro is 1.25 of them, a taka 0.008.
 */
class EcommerceStoreCurrenciesTest extends TestCase
{
    use ChecksOutAStore;
    use HoldsFeaturesBack;
    use OffersSalesLite;
    use RefreshDatabase;
    use RunsAStorefront;
    use SignsIntoBusinesses;

    private const EUROS = ['X-Store-Currency' => 'EUR'];

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->openStorefront([
            'Ceramic Mug' => ['sale_price' => '8.00'],
            'Black Tea'   => ['sale_price' => '3.50'],
        ]);
        $this->listed('Ceramic Mug');
        $this->listed('Black Tea');
        $this->setUpCheckout();

        $this->business->forceFill(['additional_currencies' => ['EUR', 'BDT']])->save();
        $this->store->update(['currencies' => ['USD', 'EUR', 'BDT']]);
    }

    /** $currency's rate, in dollars, from the first of 2026. */
    private function rate(string $currency, string $rate): void
    {
        $this->business->exchangeRates()->create(['base_currency' => 'USD', 'currency' => $currency, 'rate' => $rate, 'effective_date' => '2026-01-01']);
    }

    /** A bank transfer into an account in $currency. */
    private function takesPaymentsIn(string $currency): void
    {
        $account = $this->business->paymentAccounts()->create(['name' => "{$currency} Bank", 'type' => 'bank', 'currency' => $currency]);

        $this->ids["{$currency} Transfer"] = $this->postJson('/api/v1/business-settings/ecommerce/payment-methods', ['name' => "{$currency} Transfer", 'type' => 'bank_transfer', 'payment_account_id' => $account->id, 'instructions' => 'Pay into the account.'])
            ->assertCreated()->json('data.id');
    }

    /** The store sells in euros too. */
    private function sellInEuros(): void
    {
        $this->rate('EUR', '1.25');
        $this->takesPaymentsIn('EUR');
    }

    public function test_a_visitor_chooses_among_the_currencies_the_store_can_be_paid_in(): void
    {
        // Without a rate, then without a way to pay in it, a currency is not offered: its form says what each waits for.
        $this->withHeaders(self::EUROS)->getJson(self::STORE)->assertOk()->assertJsonPath('data.currency', 'USD')->assertJsonPath('data.currencies', ['USD']);
        $this->getJson('/api/v1/ecommerce/storefronts/options')->assertOk()->assertJsonPath('data.waiting', ['EUR' => 'rate', 'BDT' => 'rate']);
        $this->rate('EUR', '1.25');
        $this->rate('BDT', '0.008');
        $this->getJson(self::STORE)->assertJsonPath('data.currencies', ['USD']);
        $this->getJson('/api/v1/ecommerce/storefronts/options')->assertJsonPath('data.waiting', ['EUR' => 'payment', 'BDT' => 'payment']);
        $this->takesPaymentsIn('EUR');
        $this->getJson('/api/v1/ecommerce/storefronts/options')->assertJsonPath('data.waiting', ['BDT' => 'payment']);

        // Chosen, the store's prices are in it, and what is asked by price is too.
        $this->getJson(self::STORE)->assertJsonPath('data.currency', 'EUR')->assertJsonPath('data.currencies', ['USD', 'EUR']);
        $this->getJson(self::STORE.'/products/ceramic-mug')->assertJsonPath('data.price', '6.40');
        $this->getJson(self::STORE.'/facets')->assertJsonPath('data.price', ['min' => '2.80', 'max' => '6.40']);
        $this->assertSame(['Black Tea'], $this->shown('?price_max=3'));
        $this->withHeaders(['X-Store-Currency' => 'eur'])->getJson(self::STORE)->assertJsonPath('data.currency', 'EUR');

        // One it does not sell in, or none at all, changes nothing - and one visitor's choice is not the next one's.
        foreach (['BDT', 'GBP', 'euros'] as $other) {
            $this->withHeaders(['X-Store-Currency' => $other])->getJson(self::STORE.'/products/ceramic-mug')->assertOk()->assertJsonPath('data.price', '8.00');
        }

        $this->flushHeaders()->getJson(self::STORE)->assertJsonPath('data.currency', 'USD');
        $this->assertSame([], $this->shown('?price_max=3'));

        // Taken off the storefront's list, or no longer one of the business's, it is not offered.
        $this->store->update(['currencies' => ['USD', 'BDT']]);
        $this->getJson(self::STORE)->assertJsonPath('data.currencies', ['USD']);
        $this->store->update(['currencies' => ['USD', 'EUR']]);
        $this->business->forceFill(['additional_currencies' => ['BDT']])->save();
        $this->getJson(self::STORE)->assertJsonPath('data.currencies', ['USD']);
        $this->business->forceFill(['additional_currencies' => ['EUR']])->save();

        // Held back, each store sells in its default one alone.
        $this->holdBack(FeatureCatalog::STORE_CURRENCIES);
        $this->withHeaders(self::EUROS)->getJson(self::STORE)->assertJsonPath('data.currency', 'USD')->assertJsonPath('data.currencies', ['USD']);
        $this->giveBack(FeatureCatalog::STORE_CURRENCIES);

        // A default currency without a rate sells in the business's base one, as before.
        $this->store->update(['currency' => 'BDT', 'currencies' => ['BDT', 'EUR']]);
        $this->getJson(self::STORE)->assertJsonPath('data.currency', 'EUR')->assertJsonPath('data.currencies', ['BDT', 'EUR']);
        $this->business->exchangeRates()->where('currency', 'BDT')->delete();
        $this->getJson(self::STORE)->assertJsonPath('data.currencies', ['USD', 'EUR']);
    }

    public function test_a_cart_follows_its_visitors_currency_and_its_order_keeps_it(): void
    {
        $this->sellInEuros();
        $token = $this->cartWith(['ceramic-mug' => 2]);
        $this->withHeaders(['X-Cart-Token' => $token])->getJson(self::STORE.'/cart')->assertJsonPath('data.currency', 'USD')->assertJsonPath('data.grand_total', '16.00');

        // Priced again in euros, no price is said to have been another: only one changed in the same currency is.
        $this->withHeaders(self::EUROS)->getJson(self::STORE.'/cart')
            ->assertJsonPath('data.currency', 'EUR')
            ->assertJsonPath('data.lines.0.unit_price', '6.40')
            ->assertJsonPath('data.lines.0.price_was', null)
            ->assertJsonPath('data.grand_total', '12.80');
        $this->assertSame(['EUR', '12.80'], [EcommerceCart::sole()->currency, (string) EcommerceCart::sole()->grand_total]);
        $this->items['Ceramic Mug']->update(['sale_price' => '10.00']);
        $this->getJson(self::STORE.'/cart')->assertJsonPath('data.lines.0.unit_price', '8.00')->assertJsonPath('data.lines.0.price_was', '6.40');

        // Its checkout: the delivery in euros, and the ways to pay that take them.
        $quote = $this->quote($token, ['address' => ['country' => 'BD'], 'delivery' => 'shipping', 'shipping_method_id' => $this->ids['Standard']])->assertOk()
            ->assertJsonPath('data.totals.currency', 'EUR')
            ->assertJsonPath('data.totals.shipping', '4.00')
            ->assertJsonPath('data.totals.grand_total', '20.00');
        $this->assertSame(['EUR Transfer'], collect($quote->json('data.payment_methods'))->pluck('name')->all());

        // A total shown in dollars is not one agreed to in euros.
        $fields = $this->order('25.00', ['payment_method_id' => $this->ids['EUR Transfer']]);
        $this->place($token, $fields)->assertStatus(409)->assertJsonPath('message', 'The total is now EUR 20.00: review your order, then place it again.');
        $this->place($token, [...$fields, 'expected_total' => '20.00'])->assertCreated()->assertJsonPath('data.currency', 'EUR')->assertJsonPath('data.totals.grand_total', '20.00');

        $order = EcommerceOrder::sole();
        $this->assertSame(['EUR', '1.25', '20.00', '25.00'], [$order->currency, rtrim((string) $order->exchange_rate, '0'), (string) $order->grand_total, (string) $order->base_grand_total]);

        // The business changes and confirms it in euros, whichever currency the store starts in.
        $this->flushHeaders();
        Sanctum::actingAs($this->user);
        $this->getJson("/api/v1/ecommerce/orders/{$order->id}/confirmation")->assertOk()->assertJsonPath('data.prices', []);
        $lines = [
            ['id' => $order->lines->firstWhere('item_id', $this->items['Ceramic Mug']->id)->id, 'quantity' => 2],
            ['catalog_product_id' => $this->items['Black Tea']->catalogProduct->id, 'quantity' => 1],
        ];
        $this->putJson("/api/v1/ecommerce/orders/{$order->id}/products", ['lines' => $lines])->assertOk();
        $this->assertSame(['2.80', '22.80'], [(string) $order->lines()->firstWhere('item_id', $this->items['Black Tea']->id)->unit_price, (string) $order->refresh()->grand_total]);

        $this->store->update(['currencies' => ['USD']]);
        $kept = $order->lines()->whereNotNull('catalog_product_id')->get()->map(fn ($line) => ['id' => $line->id, 'quantity' => 1])->all();
        $this->putJson("/api/v1/ecommerce/orders/{$order->id}/products", ['lines' => [...$kept, $lines[1]]])->assertStatus(409)
            ->assertJsonPath('message', "Rahman Shop does not sell in EUR now, which order {$order->number} is in: its products' quantities can change, or some be taken off, but none be added.");
        $this->postJson("/api/v1/ecommerce/orders/{$order->id}/confirm")->assertOk();
        $this->assertSame(['EUR', '22.80'], [$this->business->salesDocuments()->sole()->currency, (string) $this->business->salesDocuments()->sole()->grand_total]);
    }

    public function test_a_price_list_prices_every_currency_the_store_sells_in(): void
    {
        $this->sellInEuros();
        $sales = Application::create(['app_key' => 'sales', 'name' => 'Sales', 'family_key' => 'sales', 'edition' => 'full', 'category_id' => Application::first()->category_id, 'sort_order' => 10, 'is_active' => true, 'status' => 'available']);
        $sales->packages()->attach(Package::pluck('id'));
        $this->postJson('/api/v1/apps/sales/activate')->assertOk();

        // The store's list, in dollars: a price of its own for the mug, a tenth off the tea.
        $list = PriceList::query()->forceCreate(['workspace_id' => $this->business->id, 'name' => 'Online Prices', 'currency' => 'USD', 'is_active' => true, 'all_customers' => true, 'all_locations' => true]);
        $list->rules()->create(['target' => 'item', 'item_id' => $this->items['Ceramic Mug']->id, 'min_quantity' => 1, 'method' => 'fixed', 'value' => '7.00', 'position' => 1]);
        $list->rules()->create(['target' => 'item', 'item_id' => $this->items['Black Tea']->id, 'min_quantity' => 1, 'method' => 'discount', 'value' => '10', 'position' => 2]);
        $this->store->update(['price_list_id' => $list->id]);

        $this->assertSame(['3.15', '7.00'], $this->prices());
        $this->withHeaders(self::EUROS);
        $this->assertSame(['2.52', '5.60'], $this->prices());

        // Sold at that price, and by that list.
        $this->postJson(self::STORE.'/cart/lines', ['product' => 'ceramic-mug', 'quantity' => 2])->assertCreated()->assertJsonPath('data.lines.0.unit_price', '5.60')->assertJsonPath('data.grand_total', '11.20');

        // A list in a third currency is none of either's.
        $list->update(['currency' => 'BDT']);
        $this->assertSame(['2.80', '6.40'], $this->prices());
    }

    public function test_a_cart_recovered_stays_in_its_customers_currency(): void
    {
        $this->sellInEuros();
        $this->withHeaders(self::EUROS);
        $this->cartWith(['ceramic-mug' => 1]);
        $token = Str::after(app(EcommerceCartRecovery::class)->journeyLink(EcommerceCart::sole()), '?recover=');

        // Opened in a browser that chose none, and in one that chose another.
        foreach ([[], ['X-Store-Currency' => 'USD']] as $chosen) {
            $this->flushHeaders()->withHeaders($chosen)->postJson(self::STORE.'/cart/recover', ['token' => $token])->assertOk()
                ->assertJsonPath('data.currency', 'EUR')->assertJsonPath('data.grand_total', '6.40');
        }
    }

    /** What the store shows the tea and the mug at. */
    private function prices(): array
    {
        return array_map(fn (string $slug) => $this->getJson(self::STORE."/products/{$slug}")->assertOk()->json('data.price'), ['black-tea', 'ceramic-mug']);
    }
}
