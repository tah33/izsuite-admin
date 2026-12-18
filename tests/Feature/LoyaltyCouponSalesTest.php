<?php

namespace Tests\Feature;

use App\Models\User\LoyaltyCoupon;
use App\Models\User\LoyaltyCouponRedemption;
use App\Models\User\SalesDocument;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Services\Documents\DocumentFormat;
use App\Services\Documents\DocumentSheet;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\MakesSalesDocuments;
use Tests\Concerns\OffersLoyalty;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 21 Phase G2a: a coupon taken on an invoice - checked as it is priced
 * and saved, redeemed as it is issued, released as it is voided.
 *
 * The invoice is 2 chairs (300.00 less 10%: 270.00, VAT 15%) and delivery
 * (25.00, no tax): 295.00. A coupon of 20.00 is shared 18.31 and 1.69, so
 * the chairs' VAT is 15% of 251.69 - 37.75 - and it comes to 312.75.
 */
class LoyaltyCouponSalesTest extends TestCase
{
    use MakesSalesDocuments;
    use OffersLoyalty;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const DAY = '2026-11-20';

    private User $user;

    private Workspace $business;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->offerLoyalty();

        // 06:00 in UTC is noon in Dhaka: the business's today is 20 Nov 2026.
        $this->travelTo(Carbon::parse('2026-11-20 06:00:00', 'UTC'));
        $this->user     = $this->signIn(User::factory()->create(['first_name' => 'Nadia', 'last_name' => 'Karim']));
        $this->business = $this->businessOf($this->user);
        $this->business->forceFill(['base_currency' => 'USD'])->save();
        $this->business->businessSetting()->create([
            'user_id' => $this->user->id, 'business_name' => 'Main Business', 'language' => 'en', 'country' => 'BD', 'state' => 'Dhaka', 'email' => 'hello@main.test',
            'city'    => 'Dhaka', 'zip_code' => '1207', 'address_line_1' => 'Road 1', 'timezone' => 'Asia/Dhaka', 'stock_accounting_method' => 'fifo',
        ]);

        $this->setUpSales();
        $this->postJson('/api/v1/apps/loyalty/activate')->assertOk();
    }

    public function test_a_coupon_takes_off_the_lines_it_is_for_as_the_invoice_is_priced_and_saved_and_is_a_use_once_issued(): void
    {
        $coupon = $this->coupon(['code' => 'autumn-10', 'max_discount' => 20, 'all_items' => false, 'items' => [['item_id' => $this->chair->id]]]);

        // Priced as the form is filled in: 10% of the chairs' 270.00 is 27.00, at most 20.00.
        $this->calculate('autumn-10')->assertOk()
            ->assertJsonPath('data.coupon', ['code' => 'AUTUMN-10', 'amount' => '20.00'])
            ->assertJsonPath('data.coupon_refused', null)
            ->assertJsonPath('data.discount_total', '20.00')
            ->assertJsonPath('data.grand_total', '312.75');
        // Without a code, the totals say nothing of coupons.
        $this->postJson('/api/v1/sales/calculate', $this->calculation())->assertOk()->assertJsonMissingPath('data.coupon');

        $id = $this->postJson('/api/v1/sales/invoices', $this->invoice(['document_date' => self::DAY, 'coupon_code' => ' Autumn-10 ']))->assertCreated()
            ->assertJsonPath('data.coupon', ['code' => 'AUTUMN-10', 'amount' => '20.00'])
            ->assertJsonPath('data.discount_total', '20.00')
            ->assertJsonPath('data.grand_total', '312.75')
            ->json('data.id');

        $redemption = LoyaltyCouponRedemption::sole();
        $this->assertSame([$coupon, $id, 'sales', '20.00', null], [$redemption->coupon_id, $redemption->sales_document_id, $redemption->channel, $redemption->amount, $redemption->redeemed_at]);
        // A draft's coupon is not yet a use.
        $this->getJson("/api/v1/loyalty/coupons/{$coupon}")->assertOk()->assertJsonPath('data.uses', 0);

        $this->postJson("/api/v1/sales/invoices/{$id}/issue")->assertOk();

        $this->assertNotNull($redemption->fresh()->redeemed_at);
        $this->assertSame('20.00', $redemption->fresh()->base_amount);
        $this->getJson("/api/v1/loyalty/coupons/{$coupon}")->assertOk()->assertJsonPath('data.uses', 1);
        $this->getJson('/api/v1/loyalty/coupons')->assertOk()->assertJsonPath('data.0.uses', 1);
        $this->getJson("/api/v1/loyalty/coupons/{$coupon}/redemptions")->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.sale.id', $id)
            ->assertJsonPath('data.0.sale.number', SalesDocument::find($id)->number)
            ->assertJsonPath('data.0.customer', 'Uddin Traders')
            ->assertJsonPath('data.0.amount', '20.00')
            ->assertJsonPath('data.0.released_at', null);

        // Its PDF shows it on a row of its own, under its code - no other discount.
        $rows = app(DocumentSheet::class)->totals(SalesDocument::find($id)->load('couponRedemption'), new DocumentFormat('d M Y', 'comma_dot'), 'USD');
        $this->assertSame(['Coupon AUTUMN-10'], array_values(array_filter(array_column($rows, 0), fn (string $label) => str_contains($label, 'Coupon') || $label === 'Discount')));
        $this->assertStringEndsWith('20.00', $rows[1][1]);
    }

    public function test_a_coupon_that_cannot_be_taken_says_why_at_its_field_and_the_invoice_is_not_saved(): void
    {
        $regulars = DB::table('customer_groups')->insertGetId(['workspace_id' => $this->business->id, 'name' => 'Regulars', 'created_at' => now(), 'updated_at' => now()]);
        $table    = $this->business->items()->create(['type' => 'physical', 'usage' => 'sales', 'name' => 'Table', 'unit' => 'Piece', 'sale_price' => '90.00'])->id;

        $this->coupon(['code' => 'DRAFT-1', 'status' => 'draft']);
        $off = $this->coupon(['code' => 'OFF-1']);
        $this->putJson("/api/v1/loyalty/coupons/{$off}", $this->fields(['code' => 'OFF-1', 'status' => 'disabled']))->assertOk();
        $this->coupon(['code' => 'SOON-1', 'starts_on' => '2026-12-01']);
        $this->coupon(['code' => 'LATE-1', 'ends_on' => '2026-11-25']);
        LoyaltyCoupon::find($this->coupon(['code' => 'POS-1']))->forceFill(['channels' => ['pos']])->save();
        $this->coupon(['code' => 'GROUP-1', 'all_customers' => false, 'group_ids' => [$regulars]]);
        $this->coupon(['code' => 'TABLE-1', 'all_items' => false, 'items' => [['item_id' => $table]]]);
        $this->coupon(['code' => 'BIG-1', 'minimum' => 300]);

        $refused = fn (string $code, array $more = []) => $this->calculate($code, $more)->assertOk()->assertJsonPath('data.coupon', null)->assertJsonPath('data.discount_total', '0.00')->json('data.coupon_refused');

        $this->assertSame('No coupon has this code.', $refused('NOPE'));
        $this->assertSame('This coupon is a draft: make it active first.', $refused('DRAFT-1'));
        $this->assertSame('This coupon is disabled.', $refused('OFF-1'));
        $this->assertSame('This coupon is taken from 01 Dec 2026.', $refused('SOON-1'));
        $this->assertSame('This coupon ended on 25 Nov 2026.', $refused('LATE-1', ['document_date' => '2026-11-30']));
        $this->assertSame('This coupon is not taken in Sales.', $refused('POS-1'));
        $this->assertSame('This coupon is for some customers only: choose the customer first.', $refused('GROUP-1', ['contact_id' => null]));
        $this->assertSame('This coupon is not for this customer.', $refused('GROUP-1'));
        $this->assertSame('This coupon is for items this sale does not have.', $refused('TABLE-1'));
        $this->assertStringContainsString('300.00 or more.', $refused('BIG-1'));

        // Saved, it is refused at its field, and nothing is kept.
        $this->postJson('/api/v1/sales/invoices', $this->invoice(['document_date' => self::DAY, 'coupon_code' => 'GROUP-1']))->assertUnprocessable()
            ->assertJsonValidationErrors(['coupon_code' => 'This coupon is not for this customer.']);
        $this->assertSame(0, SalesDocument::count());

        // Once a regular, the customer takes it; Loyalty off, no coupon is taken.
        DB::table('customer_group_contacts')->insert(['customer_group_id' => $regulars, 'contact_id' => $this->customer->id, 'added_by' => $this->user->id, 'added_at' => now()]);
        $this->calculate('GROUP-1')->assertOk()->assertJsonPath('data.coupon.amount', '29.50');
        $this->postJson('/api/v1/apps/loyalty/deactivate')->assertOk();
        $this->assertSame('Coupons need the Loyalty app: turn it on in the Apps Center first.', $refused('GROUP-1'));
    }

    public function test_a_coupon_comes_after_the_invoices_own_discount_which_its_minimum_is_measured_after(): void
    {
        $this->coupon(['code' => 'FIFTEEN', 'discount_type' => 'amount', 'discount_value' => 15, 'minimum' => 270]);

        // 10% off 295.00 leaves 265.50: short of the 270.00 it needs.
        $this->assertStringContainsString('270.00 or more.', $this->calculate('FIFTEEN', ['discount_type' => 'percent', 'discount_value' => 10])->json('data.coupon_refused'));

        $this->calculate('FIFTEEN', ['discount_type' => 'percent', 'discount_value' => 5])->assertOk()
            ->assertJsonPath('data.coupon.amount', '15.00')
            ->assertJsonPath('data.discount_total', '29.75');

        $id = $this->postJson('/api/v1/sales/invoices', $this->invoice(['document_date' => self::DAY, 'discount_type' => 'percent', 'discount_value' => 5, 'coupon_code' => 'FIFTEEN']))->assertCreated()
            ->assertJsonPath('data.discount_type', 'percent')
            ->assertJsonPath('data.discount_value', '5.0000')
            ->assertJsonPath('data.discount_total', '29.75')
            ->assertJsonPath('data.coupon.amount', '15.00')
            ->json('data.id');

        $this->assertSame('15.00', SalesDocument::find($id)->coupon_discount);
    }

    public function test_a_coupons_last_use_goes_to_the_invoice_issued_first_and_comes_back_when_it_is_voided(): void
    {
        $coupon = $this->coupon(['code' => 'ONCE', 'discount_type' => 'amount', 'discount_value' => 20, 'usage_limit' => 1]);
        $first  = $this->draft('invoices', ['document_date' => self::DAY, 'coupon_code' => 'ONCE']);
        $second = $this->draft('invoices', ['document_date' => self::DAY, 'coupon_code' => 'ONCE']);

        $this->postJson("/api/v1/sales/invoices/{$first}/issue")->assertOk();

        $this->assertSame('This coupon has been used as many times as it may be.', $this->calculate('ONCE')->json('data.coupon_refused'));
        $this->postJson("/api/v1/sales/invoices/{$second}/issue")->assertUnprocessable()
            ->assertJsonValidationErrors(['coupon_code' => 'Coupon ONCE cannot be taken now: this coupon has been used as many times as it may be. Take it off the invoice to issue it.']);
        $this->assertSame('draft', SalesDocument::find($second)->status->value);

        $this->postJson("/api/v1/sales/invoices/{$first}/void")->assertOk();

        $this->assertNotNull(LoyaltyCouponRedemption::query()->where('sales_document_id', $first)->value('released_at'));
        $this->getJson("/api/v1/loyalty/coupons/{$coupon}")->assertJsonPath('data.uses', 0);

        $this->postJson("/api/v1/sales/invoices/{$second}/issue")->assertOk();

        $this->getJson("/api/v1/loyalty/coupons/{$coupon}")->assertJsonPath('data.uses', 1);
        $this->getJson("/api/v1/loyalty/coupons/{$coupon}/redemptions")->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.sale.id', $second)
            ->assertJsonPath('data.0.released_at', null)
            ->assertJsonPath('data.1.sale.id', $first);
        $this->assertNotNull($this->getJson("/api/v1/loyalty/coupons/{$coupon}/redemptions")->json('data.1.released_at'));
    }

    public function test_a_coupon_counts_each_customers_uses(): void
    {
        $this->coupon(['code' => 'EACH', 'discount_type' => 'amount', 'discount_value' => 5, 'per_customer_limit' => 1]);
        $other = $this->business->contacts()->create(['contact_type' => 'business', 'role' => 'customer', 'name' => 'Karim Stores']);

        $this->issuedInvoice(['document_date' => self::DAY, 'coupon_code' => 'EACH']);

        $this->assertSame('This customer has used this coupon as many times as one may.', $this->calculate('EACH')->json('data.coupon_refused'));
        $this->assertSame("This coupon counts each customer's uses: choose the customer first.", $this->calculate('EACH', ['contact_id' => null])->json('data.coupon_refused'));
        $this->calculate('EACH', ['contact_id' => $other->id])->assertOk()->assertJsonPath('data.coupon.amount', '5.00');
    }

    public function test_a_drafts_coupon_is_kept_changed_or_taken_off_and_a_credit_note_shares_what_it_took_off(): void
    {
        $this->coupon(['code' => 'FLAT-20', 'discount_type' => 'amount', 'discount_value' => 20]);
        $id = $this->draft('invoices', ['document_date' => self::DAY, 'coupon_code' => 'FLAT-20']);

        // Saved without a word of it, it keeps its coupon - worked out on its lines now.
        $this->putJson("/api/v1/sales/invoices/{$id}", $this->invoice(['document_date' => self::DAY, 'discount_type' => 'amount', 'discount_value' => 280]))->assertOk()
            ->assertJsonPath('data.coupon', ['code' => 'FLAT-20', 'amount' => '15.00'])
            ->assertJsonPath('data.discount_total', '295.00');
        $this->putJson("/api/v1/sales/invoices/{$id}", $this->invoice(['document_date' => self::DAY, 'coupon_code' => null]))->assertOk()
            ->assertJsonPath('data.coupon', null)
            ->assertJsonPath('data.discount_total', '0.00');
        $this->assertSame(0, LoyaltyCouponRedemption::count());

        $this->putJson("/api/v1/sales/invoices/{$id}", $this->invoice(['document_date' => self::DAY, 'coupon_code' => 'FLAT-20']))->assertOk()->assertJsonPath('data.coupon.amount', '20.00');
        $this->deleteJson("/api/v1/sales/invoices/{$id}")->assertOk();
        $this->assertSame(0, LoyaltyCouponRedemption::count());

        // Credited whole, an invoice with its coupon gives back what was paid - none of the coupon.
        $invoice = $this->issuedInvoice(['document_date' => self::DAY, 'coupon_code' => 'FLAT-20']);
        $lines   = SalesDocument::find($invoice)->lines()->orderBy('id')->pluck('id')->all();

        $this->assertSame('312.75', SalesDocument::find($invoice)->grand_total);
        $this->postJson("/api/v1/sales/invoices/{$invoice}/credit-notes", [
            'document_date' => self::DAY,
            'reason'        => 'Returned',
            'lines'         => [['source_line_id' => $lines[0], 'quantity' => 2, 'unit_price' => '150.00'], ['source_line_id' => $lines[1], 'quantity' => 1, 'unit_price' => '25.00']],
        ])->assertCreated()->assertJsonPath('data.discount_total', '20.00')->assertJsonPath('data.grand_total', '312.75');
    }

    /** An active coupon of 10% off the whole sale, in Sales - with $more; its id. */
    private function coupon(array $more = []): int
    {
        return $this->postJson('/api/v1/loyalty/coupons', $this->fields($more))->assertCreated()->json('data.id');
    }

    private function fields(array $more = []): array
    {
        return [
            'name' => 'Autumn Ten', 'code' => 'AUTUMN-10', 'discount_type' => 'percentage', 'discount_value' => 10, 'channels' => ['sales'],
            'all_customers' => true, 'all_items' => true, 'status' => 'active', ...$more,
        ];
    }

    /** What the invoice form asks /sales/calculate as it is filled in - with $more. */
    private function calculation(array $more = []): array
    {
        $invoice = $this->invoice(['document_date' => self::DAY]);

        return ['lines' => $invoice['lines'], 'contact_id' => $invoice['contact_id'], 'document_date' => $invoice['document_date'], ...$more];
    }

    private function calculate(string $code, array $more = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/v1/sales/calculate', $this->calculation(['coupon_code' => $code, ...$more]));
    }
}
