<?php

namespace Tests\Feature;

use App\Models\Admin\Currency;
use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
use App\Models\User\Contact;
use App\Models\User\Item;
use App\Models\User\LoyaltyCouponRedemption;
use App\Models\User\PosHeldOrder;
use App\Models\User\PosOrder;
use App\Models\User\PosPaymentMethod;
use App\Models\User\SalesDocument;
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
 * Doc 21 Phase G2c: loyalty coupons at the Point of Sale (section 21.26) -
 * a cart priced with its coupon and the sale redeeming it as it is made,
 * checked again with the coupon locked; the walk-in customer none to a
 * coupon; the cashier's limit measuring the sale's own discounts; a cash
 * sale rounded after its coupon; held carts keeping their coupon, checked
 * again as they are resumed; the receipt's row; a return giving none back.
 */
class LoyaltyCouponPosTest extends TestCase
{
    use OffersLoyalty;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const SELL = '/api/v1/pos/sell';

    private const ORDERS = '/api/v1/pos/orders';

    private const HELD = '/api/v1/pos/held-orders';

    private User $user;

    private Workspace $business;

    private Contact $walkIn;

    private Contact $customer;

    private Item $mug;

    private Item $tea;

    private int $cash;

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
    }

    public function test_a_cart_is_priced_with_its_coupon_and_the_sale_redeems_it_as_it_is_made(): void
    {
        $coupon = $this->coupon();

        // Three mugs, 24.00: 10% off is 2.40, before tax.
        $this->quote([[$this->mug, '3']], ['contact_id' => $this->customer->id, 'coupon_code' => ' counter-10 '])->assertOk()
            ->assertJsonPath('data.coupon', ['code' => 'COUNTER-10', 'amount' => '2.40'])
            ->assertJsonPath('data.coupon_refused', null)
            ->assertJsonPath('data.subtotal', '24.00')
            ->assertJsonPath('data.discount_total', '2.40')
            ->assertJsonPath('data.grand_total', '21.60')
            ->assertJsonPath('data.beyond_limit', false);
        // Without a code, the quote says nothing of coupons.
        $this->quote([[$this->mug, '3']])->assertOk()->assertJsonMissingPath('data.coupon')->assertJsonPath('data.grand_total', '24.00');

        $order   = $this->sell([[$this->mug, '3']], '21.60', ['coupon_code' => 'counter-10'])->assertCreated()->assertJsonPath('data.total', '21.60')->json('data.id');
        $invoice = PosOrder::findOrFail($order)->invoice;

        $this->assertSame(['2.40', '2.40', '21.60'], [(string) $invoice->coupon_discount, (string) $invoice->discount_total, (string) $invoice->grand_total]);
        $redemption = LoyaltyCouponRedemption::sole();
        $this->assertSame(
            [$coupon, 'COUNTER-10', 'pos', $invoice->id, $this->customer->id, '2.40', 'USD', '2.40', true, null],
            [$redemption->coupon_id, $redemption->code, $redemption->channel, $redemption->sales_document_id, $redemption->contact_id, (string) $redemption->amount, $redemption->currency, (string) $redemption->base_amount, $redemption->redeemed_at !== null, $redemption->released_at],
        );

        // A use: on the coupon, and listed with its sale.
        $this->getJson("/api/v1/loyalty/coupons/{$coupon}")->assertOk()->assertJsonPath('data.uses', 1);
        $this->getJson("/api/v1/loyalty/coupons/{$coupon}/redemptions")->assertOk()
            ->assertJsonPath('data.0.channel', 'pos')
            ->assertJsonPath('data.0.sale', ['id' => $invoice->id, 'number' => 'R1-00001'])
            ->assertJsonPath('data.0.customer', 'Rafi Ahmed')
            ->assertJsonPath('data.0.amount', '2.40');
        $this->assertSame(1, ActivityLog::where('description', 'like', 'Sold R1-00001 % for USD 21.60 with the coupon COUNTER-10 (USD 2.40 off)%')->count());
    }

    public function test_the_walk_in_customer_is_none_to_a_coupon_and_the_cashiers_limit_measures_the_sales_own_discounts(): void
    {
        $this->putJson('/api/v1/business-settings/pos/selling', ['discount_limit' => '10', 'cash_rounding' => null])->assertOk();
        $this->coupon(['name' => 'Once Each', 'code' => 'ONCE-EACH', 'discount_value' => 50, 'per_customer_limit' => 1]);
        $this->coupon(['name' => 'Sales Only', 'code' => 'SALES-ONLY', 'channels' => ['sales']]);

        // No customer, or the walk-in one: none whose uses can be counted.
        foreach ([[], ['contact_id' => $this->walkIn->id]] as $who) {
            $this->quote([[$this->mug, '1']], [...$who, 'coupon_code' => 'once-each'])->assertOk()
                ->assertJsonPath('data.coupon', null)
                ->assertJsonPath('data.coupon_refused', "This coupon counts each customer's uses: choose the customer first.")
                ->assertJsonPath('data.grand_total', '8.00');
        }
        $this->quote([[$this->mug, '1']], ['contact_id' => $this->customer->id, 'coupon_code' => 'sales-only'])->assertOk()
            ->assertJsonPath('data.coupon_refused', 'This coupon is not taken at the Point of Sale.');

        // Half off, beyond the cashier's 10% - but none of the cashier's discounts.
        $this->quote([[$this->mug, '1']], ['contact_id' => $this->customer->id, 'coupon_code' => 'once-each'])->assertOk()
            ->assertJsonPath('data.coupon', ['code' => 'ONCE-EACH', 'amount' => '4.00'])
            ->assertJsonPath('data.grand_total', '4.00')
            ->assertJsonPath('data.beyond_limit', false);
        // The sale's own 15% is beyond it; the coupon is taken after it - half of 6.80.
        $this->quote([[$this->mug, '1']], ['contact_id' => $this->customer->id, 'coupon_code' => 'once-each', 'discount_type' => 'percent', 'discount_value' => '15'])->assertOk()
            ->assertJsonPath('data.coupon', ['code' => 'ONCE-EACH', 'amount' => '3.40'])
            ->assertJsonPath('data.discount_total', '4.60')
            ->assertJsonPath('data.grand_total', '3.40')
            ->assertJsonPath('data.beyond_limit', true);

        // A coupon that cannot be taken refuses the sale at its field: nothing is made.
        $this->postJson(self::ORDERS, ['contact_id' => $this->walkIn->id, 'lines' => $this->lines([[$this->mug, '1']]), 'total' => '8.00', 'payments' => [['method_id' => $this->cash, 'amount' => '8.00']], 'coupon_code' => 'once-each'])
            ->assertUnprocessable()->assertJsonValidationErrors(['coupon_code' => "This coupon counts each customer's uses: choose the customer first."]);
        $this->assertSame([0, 0], [PosOrder::query()->count(), SalesDocument::query()->count()]);

        // Sold to the customer once: their one use is spent.
        $this->sell([[$this->mug, '1']], '4.00', ['coupon_code' => 'ONCE-EACH'])->assertCreated();
        $this->quote([[$this->mug, '1']], ['contact_id' => $this->customer->id, 'coupon_code' => 'once-each'])->assertOk()
            ->assertJsonPath('data.coupon_refused', 'This customer has used this coupon as many times as one may.');
    }

    public function test_a_cash_sale_rounds_after_its_coupon_and_one_used_up_as_the_sale_is_made_refuses_it_with_nothing_made(): void
    {
        $this->putJson('/api/v1/business-settings/pos/selling', ['discount_limit' => null, 'cash_rounding' => '0.05'])->assertOk();
        $this->coupon(['name' => 'Seven', 'code' => 'SEVEN', 'discount_value' => 7, 'usage_limit' => 1]);

        // Three teas, 10.50: 7% is 0.74 (0.735), so 9.76 - paid in cash, 9.75.
        $this->quote([[$this->tea, '3']], ['contact_id' => $this->customer->id, 'coupon_code' => 'seven'])->assertOk()->assertJsonPath('data.grand_total', '9.76');
        $order   = $this->sell([[$this->tea, '3']], '9.76', ['coupon_code' => 'seven', 'payments' => [['method_id' => $this->cash, 'amount' => '9.75']]])->assertCreated()->assertJsonPath('data.total', '9.75')->json('data.id');
        $invoice = PosOrder::findOrFail($order)->invoice;
        $this->assertSame(['0.74', '0.74', '9.75'], [(string) $invoice->coupon_discount, (string) $invoice->discount_total, (string) $invoice->grand_total]);

        // Its one use gone: the next sale is refused at the field.
        $this->sell([[$this->tea, '1']], '3.50', ['coupon_code' => 'seven'])
            ->assertUnprocessable()->assertJsonValidationErrors(['coupon_code' => 'This coupon has been used as many times as it may be.']);

        // Another register takes a coupon's last use between the cart's pricing and its making: checked again, the coupon locked,
        // as the sale is made - refused, and nothing of it is kept.
        $last = $this->coupon(['name' => 'Last One', 'code' => 'LAST-ONE', 'usage_limit' => 1]);
        SalesDocument::created(fn () => LoyaltyCouponRedemption::query()->create([
            'workspace_id' => $this->business->id, 'coupon_id' => $last, 'code' => 'LAST-ONE', 'channel' => LoyaltyCouponRedemption::POS, 'amount' => '1.00', 'currency' => 'USD', 'redeemed_at' => now(),
        ]));
        $this->sell([[$this->tea, '1']], '3.15', ['coupon_code' => 'last-one'])->assertUnprocessable()
            ->assertJsonValidationErrors(['coupon_code' => 'Coupon LAST-ONE cannot be taken now: this coupon has been used as many times as it may be. Take it off the sale to complete it.']);
        $this->assertSame([1, 1, 1], [PosOrder::query()->count(), SalesDocument::query()->count(), LoyaltyCouponRedemption::query()->count()]);
    }

    public function test_a_held_cart_keeps_its_coupon_and_resuming_it_checks_the_coupon_again(): void
    {
        $coupon = $this->coupon();
        $hold   = fn () => $this->postJson(self::HELD, ['contact_id' => $this->customer->id, 'lines' => $this->lines([[$this->mug, '3']]), 'coupon_code' => ' counter-10 '])->assertCreated()->json('data.id');

        $held = PosHeldOrder::findOrFail($hold());
        $this->assertSame(['COUNTER-10', '21.60'], [$held->cart['coupon_code'], (string) $held->grand_total]);
        $this->postJson(self::HELD."/{$held->id}/resume")->assertOk()
            ->assertJsonPath('data.coupon_code', 'COUNTER-10')
            ->assertJsonPath('data.total', '21.60')
            ->assertJsonPath('data.changes', []);

        // Disabled since it was held: left out as the cart is resumed, saying why.
        $held = $hold();
        $this->putJson("/api/v1/loyalty/coupons/{$coupon}", $this->fields(['status' => 'disabled']))->assertOk();
        $this->postJson(self::HELD."/{$held}/resume")->assertOk()
            ->assertJsonPath('data.coupon_code', null)
            ->assertJsonPath('data.total', '24.00')
            ->assertJsonPath('data.changes', ['Coupon COUNTER-10 cannot be taken now: this coupon is disabled. It is left out.']);
    }

    public function test_the_receipt_shows_the_coupon_apart_from_the_sales_own_discount_and_a_return_gives_none_of_it_back(): void
    {
        $coupon = $this->coupon();
        Http::preventStrayRequests();
        Http::fake(['*/forms/chromium/convert/html' => Http::response('%PDF-1.7 fake', 200, ['Content-Type' => 'application/pdf'])]);

        // 1.00 off of the sale's own, then 10% of the 23.00 left: 2.30 - on rows of their own.
        $order = $this->sell([[$this->mug, '3']], '20.70', ['coupon_code' => 'counter-10', 'discount_type' => 'amount', 'discount_value' => '1'])->assertCreated()->json('data.id');
        $this->get(self::ORDERS."/{$order}/receipt", ['Accept' => 'application/json'])->assertOk();
        /** @var Request $request */
        [$request] = Http::recorded()->last();
        $html = (string) collect($request->data())->firstWhere('filename', 'index.html')['contents'];
        $this->assertMatchesRegularExpression('#<td>Discount</td><td class="num">−[^<]*1\.00</td>#u', $html);
        $this->assertMatchesRegularExpression('#<td>Coupon COUNTER-10</td><td class="num">−[^<]*2\.30</td>#u', $html);

        // One mug of three brought back: its 8.00 less its share of both discounts, a third of 3.30 - the coupon's use kept.
        $line = $this->getJson('/api/v1/pos/returns/lookup?receipt=R1-00001')->assertOk()->json('data.lines.0.line_id');
        $this->getJson("/api/v1/pos/returns/quote?order_id={$order}&lines[0][line_id]={$line}&lines[0][quantity]=1")->assertOk()->assertJsonPath('data.total', '6.90');
        $this->postJson('/api/v1/pos/returns', ['order_id' => $order, 'lines' => [['line_id' => $line, 'quantity' => '1', 'condition' => 'resellable']], 'reason' => 'Chipped', 'refund' => 'cash'])
            ->assertCreated()->assertJsonPath('data.total', '6.90')->assertJsonPath('data.refunded', '6.90');
        $this->assertNull(LoyaltyCouponRedemption::sole()->released_at);
        $this->getJson("/api/v1/loyalty/coupons/{$coupon}")->assertOk()->assertJsonPath('data.uses', 1);
    }

    /** Doc 18 section 18.10: a sale waiting for its payment holds its coupon's use, and gives it back as it is cancelled. */
    public function test_a_sale_waiting_for_its_payment_holds_its_coupon_until_it_is_cancelled(): void
    {
        $coupon = $this->coupon(['usage_limit' => 1]);
        PosPaymentMethod::query()->update(['confirms_later' => true]);

        $order = $this->sell([[$this->mug, '3']], '21.60', ['coupon_code' => 'COUNTER-10'])->assertCreated()->assertJsonPath('data.status', 'payment_pending')->json('data.id');
        $this->getJson("/api/v1/loyalty/coupons/{$coupon}")->assertOk()->assertJsonPath('data.uses', 1);
        $this->sell([[$this->mug, '3']], '21.60', ['coupon_code' => 'COUNTER-10'])->assertUnprocessable()->assertJsonValidationErrors('coupon_code');

        $this->postJson(self::ORDERS."/{$order}/cancel", ['reason' => 'It never came'])->assertOk();
        $this->assertNotNull(LoyaltyCouponRedemption::sole()->released_at);
        $this->getJson("/api/v1/loyalty/coupons/{$coupon}")->assertOk()->assertJsonPath('data.uses', 0);
        $this->sell([[$this->mug, '3']], '21.60', ['coupon_code' => 'COUNTER-10'])->assertCreated();
    }

    private function coupon(array $more = []): int
    {
        return $this->postJson('/api/v1/loyalty/coupons', $this->fields($more))->assertCreated()->json('data.id');
    }

    private function fields(array $more = []): array
    {
        return [
            'name' => 'Counter Ten', 'code' => 'COUNTER-10', 'discount_type' => 'percentage', 'discount_value' => 10, 'channels' => ['pos'],
            'all_customers' => true, 'all_items' => true, 'status' => 'active', ...$more,
        ];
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
