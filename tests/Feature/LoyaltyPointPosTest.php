<?php

namespace Tests\Feature;

use App\Models\Admin\Currency;
use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
use App\Models\User\Contact;
use App\Models\User\Item;
use App\Models\User\PosHeldOrder;
use App\Models\User\PosOrder;
use App\Models\User\PosPaymentMethod;
use App\Models\User\User;
use App\Models\User\Workspace;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\OffersLoyalty;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 21 Phase G3c: loyalty points redeemed at the Point of Sale (21.24) -
 * a cart priced with its customer's points, after its coupon, and the sale
 * spending them as it is made, checked again with their member locked; the
 * walk-in customer has none; points spent meanwhile refused with nothing
 * made; held carts keeping their points, left out as they are resumed when
 * they cannot be spent; the receipt's row; a return giving back its share.
 *
 * Rafi Ahmed is a member of Rewards Club: Stars, one per 10 spent, 100
 * redeemed for 5.00, 50 at least, half a sale at most - with 1,000.
 */
class LoyaltyPointPosTest extends TestCase
{
    use OffersLoyalty;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const SELL = '/api/v1/pos/sell';

    private const ORDERS = '/api/v1/pos/orders';

    private const HELD = '/api/v1/pos/held-orders';

    private const MEMBERS = '/api/v1/loyalty/members';

    private User $user;

    private Workspace $business;

    private Contact $walkIn;

    private Contact $customer;

    private Item $mug;

    private Item $tea;

    private int $cash;

    private int $member;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        Currency::firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'symbol' => '$', 'is_default' => true, 'is_active' => true]);
        $this->offerLoyalty();
        Application::create(['app_key' => 'pos', 'name' => 'Point of Sale', 'family_key' => 'pos', 'edition' => 'full', 'category_id' => Application::where('app_key', 'loyalty')->value('category_id'), 'sort_order' => 30, 'is_active' => true, 'status' => 'available'])
            ->packages()->attach(Package::pluck('id'));

        $this->travelTo(Carbon::parse('2026-11-20 10:00:00', 'UTC'));
        $this->user     = $this->signIn(User::factory()->create(['first_name' => 'Nadia', 'last_name' => 'Karim']));
        $this->business = $this->businessOf($this->user);
        $this->business->forceFill(['base_currency' => 'USD', 'tax_mode' => 'later'])->save();
        $dhaka = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Dhaka', 'code' => 'DHK']);
        $this->business->paymentAccounts()->create(['type' => 'cash', 'name' => 'Shop Till', 'currency' => 'USD']);

        $this->postJson('/api/v1/apps/loyalty/activate')->assertOk();
        $this->postJson('/api/v1/apps/pos/activate')->assertOk();
        $this->cash = (int) $this->getJson('/api/v1/pos/registers/options')->assertOk()->json('data.payment_methods.0.id');

        $this->walkIn   = $this->business->contacts()->create(['contact_type' => 'individual', 'role' => 'customer', 'name' => 'Walk-in Customer']);
        $this->customer = $this->business->contacts()->create(['contact_type' => 'individual', 'role' => 'customer', 'name' => 'Rafi Ahmed']);
        $this->business->posSetting()->firstOrFail()->update(['walk_in_contact_id' => $this->walkIn->id]);
        $this->mug = $this->business->items()->create(['type' => 'physical', 'usage' => 'both', 'name' => 'Mug', 'unit' => 'Piece', 'sale_price' => '8.00']);
        $this->tea = $this->business->items()->create(['type' => 'physical', 'usage' => 'both', 'name' => 'Black Tea', 'unit' => 'Piece', 'sale_price' => '3.50']);

        $register = $this->postJson('/api/v1/pos/registers', ['name' => 'Front Counter', 'code' => 'R1', 'location_id' => $dhaka->id, 'currency' => 'USD', 'payment_method_ids' => [$this->cash], 'cashier_ids' => [$this->user->id]])
            ->assertCreated()->json('data.id');
        $this->postJson('/api/v1/pos/sessions', ['pos_register_id' => $register, 'opening_float' => '50'])->assertCreated();

        $programme = $this->postJson('/api/v1/loyalty/programmes', [
            'name' => 'Rewards Club', 'points_name' => 'Stars', 'earn_points' => 1, 'earn_per' => 10, 'starts_on' => '2026-11-01', 'channels' => ['pos'],
            'redeem_points' => 100, 'redeem_value' => '5.00', 'redeem_minimum' => 50, 'redeem_max_percent' => 50,
        ])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/loyalty/programmes/{$programme}/activate")->assertOk();
        $this->member = $this->postJson(self::MEMBERS, ['programme_id' => $programme, 'contact_id' => $this->customer->id])->assertCreated()->json('data.id');
        $this->postJson(self::MEMBERS."/{$this->member}/adjust", ['points' => 1000, 'reason' => 'Welcome gift'])->assertSuccessful();
    }

    public function test_a_cart_is_priced_with_its_customers_points_and_the_sale_spends_them_as_it_is_made(): void
    {
        // Three mugs, 24.00: 200 Stars take 10.00 off, before tax.
        $this->quote([[$this->mug, '3']], ['contact_id' => $this->customer->id, 'loyalty_points' => 200])->assertOk()
            ->assertJsonPath('data.points', ['points' => 200, 'amount' => '10.00'])
            ->assertJsonPath('data.points_refused', null)
            ->assertJsonPath('data.points_available', ['available' => 1000, 'name' => 'Stars'])
            ->assertJsonPath('data.discount_total', '10.00')
            ->assertJsonPath('data.grand_total', '14.00')
            ->assertJsonPath('data.beyond_limit', false);
        // Asked with none, their Stars; without the field, nothing of points.
        $this->quote([[$this->mug, '3']], ['contact_id' => $this->customer->id, 'loyalty_points' => ''])->assertOk()
            ->assertJsonPath('data.points', null)->assertJsonPath('data.points_available.available', 1000);
        $this->quote([[$this->mug, '3']], ['contact_id' => $this->customer->id])->assertOk()->assertJsonMissingPath('data.points')->assertJsonPath('data.grand_total', '24.00');

        $order   = $this->sell([[$this->mug, '3']], '14.00', ['loyalty_points' => 200])->assertCreated()->assertJsonPath('data.total', '14.00')->json('data.id');
        $invoice = PosOrder::findOrFail($order)->invoice;

        $this->assertSame([200, '10.00', '10.00', '14.00'], [$invoice->points_redeemed, (string) $invoice->points_discount, (string) $invoice->discount_total, (string) $invoice->grand_total]);
        // 800 left - and the 1 Star the sale earns on the 14.00 left, available at once: paid in full, with no days to return.
        $this->assertSame(801, $this->available());
        $this->assertContains(['redeemed', -200, 'Redeemed on invoice R1-00001'], $this->entries());
        $this->assertSame(1, ActivityLog::where('description', 'like', 'Sold R1-00001 % for USD 14.00 with 200 loyalty points (USD 10.00 off)%')->count());
    }

    public function test_the_walk_in_customer_has_none_and_points_gone_meanwhile_are_refused_with_nothing_made(): void
    {
        $this->quote([[$this->mug, '3']], ['contact_id' => $this->walkIn->id, 'loyalty_points' => 100])->assertOk()
            ->assertJsonPath('data.points_refused', 'This customer has no loyalty membership whose points are redeemed here.')
            ->assertJsonPath('data.points_available', null);

        // Five mugs, 40.00: 300 Stars, 15.00, priced - then 800 of the 1,000 taken away before the sale is made.
        $this->quote([[$this->mug, '5']], ['contact_id' => $this->customer->id, 'loyalty_points' => 300])->assertOk()->assertJsonPath('data.grand_total', '25.00');
        $this->postJson(self::MEMBERS."/{$this->member}/adjust", ['points' => -800, 'reason' => 'Corrected'])->assertSuccessful();

        $this->sell([[$this->mug, '5']], '25.00', ['loyalty_points' => 300])->assertUnprocessable()
            ->assertJsonPath('errors.loyalty_points.0', 'The customer has 200 Stars available.');
        $this->assertSame(0, PosOrder::count());
        $this->assertSame(200, $this->available());

        // The most a sale's half lets them pay: 20.00, 400 Stars.
        $this->postJson(self::MEMBERS."/{$this->member}/adjust", ['points' => 800, 'reason' => 'Put back'])->assertSuccessful();
        $this->quote([[$this->mug, '5']], ['contact_id' => $this->customer->id, 'loyalty_points' => 500])->assertOk()
            ->assertJsonPath('data.points_refused', 'Stars pay at most 50% of a sale - 400 Stars on this one.');
    }

    public function test_a_held_cart_keeps_its_points_and_resuming_it_checks_them_again(): void
    {
        $hold = fn () => $this->postJson(self::HELD, ['contact_id' => $this->customer->id, 'lines' => $this->lines([[$this->mug, '3']]), 'loyalty_points' => 200])->assertCreated()->json('data.id');

        $held = PosHeldOrder::findOrFail($hold());
        $this->assertSame([200, '14.00'], [$held->cart['loyalty_points'], (string) $held->grand_total]);
        $this->assertSame(1000, $this->available());
        $this->postJson(self::HELD."/{$held->id}/resume")->assertOk()
            ->assertJsonPath('data.loyalty_points', 200)
            ->assertJsonPath('data.total', '14.00')
            ->assertJsonPath('data.changes', []);

        // Spent elsewhere since it was held: left out as the cart is resumed, saying why.
        $held = $hold();
        $this->postJson(self::MEMBERS."/{$this->member}/adjust", ['points' => -900, 'reason' => 'Corrected'])->assertSuccessful();
        $this->postJson(self::HELD."/{$held}/resume")->assertOk()
            ->assertJsonPath('data.loyalty_points', null)
            ->assertJsonPath('data.total', '24.00')
            ->assertJsonPath('data.changes', ['The 200 loyalty points cannot be spent now: the customer has 100 Stars available. They are left out.']);
    }

    public function test_the_receipt_shows_the_points_apart_and_a_return_gives_back_its_share(): void
    {
        Http::preventStrayRequests();
        Http::fake(['*/forms/chromium/convert/html' => Http::response('%PDF-1.7 fake', 200, ['Content-Type' => 'application/pdf'])]);

        // 1.00 off of the sale's own, then 200 Stars: 10.00 - on rows of their own.
        $order = $this->sell([[$this->mug, '3']], '13.00', ['loyalty_points' => 200, 'discount_type' => 'amount', 'discount_value' => '1'])->assertCreated()->json('data.id');
        $this->get(self::ORDERS."/{$order}/receipt", ['Accept' => 'application/json'])->assertOk();
        /** @var Request $request */
        [$request] = Http::recorded()->last();
        $html = (string) collect($request->data())->firstWhere('filename', 'index.html')['contents'];
        $this->assertMatchesRegularExpression('#<td>Discount</td><td class="num">−[^<]*1\.00</td>#u', $html);
        $this->assertMatchesRegularExpression('#<td>Loyalty Points \(200\)</td><td class="num">−[^<]*10\.00</td>#u', $html);
        $this->assertSame(801, $this->available());

        // One mug of three brought back: its share of what the sale came to - 13.00 - gives back the same share of the 200, rounded down.
        $line = $this->getJson('/api/v1/pos/returns/lookup?receipt=R1-00001')->assertOk()->json('data.lines.0.line_id');
        $this->postJson('/api/v1/pos/returns', ['order_id' => $order, 'lines' => [['line_id' => $line, 'quantity' => '1', 'condition' => 'resellable']], 'reason' => 'Chipped', 'refund' => 'cash'])->assertCreated();
        $invoice = PosOrder::findOrFail($order)->invoice->fresh();
        $back    = intdiv(200 * (int) round((float) $invoice->credited_amount * 100), (int) round((float) $invoice->grand_total * 100));
        $this->assertGreaterThan(0, $back);
        $this->assertSame(801 + $back, $this->available());
        $this->assertContains(['redeemed', $back, 'Given back: invoice R1-00001 credited'], $this->entries());
    }

    /** Rafi Ahmed's Stars available. */
    /** Doc 18 section 18.10: a sale waiting for its payment holds the points it spends, earning none; cancelled, they are the member's again. */
    public function test_a_sale_waiting_for_its_payment_holds_its_points_until_it_is_cancelled_and_earns_as_it_is_completed(): void
    {
        PosPaymentMethod::query()->update(['confirms_later' => true]);
        $sell = fn () => $this->sell([[$this->mug, '3']], '14.00', ['loyalty_points' => 200])->assertCreated()->assertJsonPath('data.status', 'payment_pending')->json('data.id');

        $first = $sell();
        $this->assertSame(800, $this->available());
        $this->postJson(self::ORDERS."/{$first}/cancel", ['reason' => 'It never came'])->assertOk();
        $this->assertSame(1000, $this->available());
        $this->assertContains(['redeemed', 200, 'Given back: invoice R1-00001 voided'], $this->entries());

        // Completed, it earns its Star on the 14.00 left, as any sale.
        $second = $sell();
        $this->postJson('/api/v1/pos/order-payments/'.PosOrder::findOrFail($second)->payments()->sole()->id.'/confirm')->assertOk();
        $this->assertSame(801, $this->available());
    }

    private function available(): int
    {
        return $this->getJson(self::MEMBERS."/{$this->member}")->assertOk()->json('data.available_points');
    }

    /** Rafi Ahmed's entries, oldest first: [type, points, reason]. */
    private function entries(): array
    {
        return array_reverse(array_map(fn (array $entry) => [$entry['type'], $entry['points'], $entry['reason']],
            $this->getJson(self::MEMBERS."/{$this->member}/entries")->assertOk()->json('data')));
    }

    /** $lines, each [item, quantity, fields], as the cart sends them. */
    private function lines(array $lines): array
    {
        return array_map(fn (array $line) => ['item_id' => $line[0]->id, 'quantity' => $line[1], ...($line[2] ?? [])], $lines);
    }

    private function quote(array $lines, array $fields = []): TestResponse
    {
        return $this->getJson(self::SELL.'/quote?'.http_build_query(['lines' => $this->lines($lines), ...$fields]));
    }

    /** A sale of $lines to the customer, its $total paid in cash - with $fields. */
    private function sell(array $lines, string $total, array $fields = []): TestResponse
    {
        return $this->postJson(self::ORDERS, ['contact_id' => $this->customer->id, 'lines' => $this->lines($lines), 'total' => $total, 'payments' => [['method_id' => $this->cash, 'amount' => $total]], ...$fields]);
    }
}
