<?php

namespace Tests\Feature;

use App\Models\Admin\Currency;
use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
use App\Models\User\Contact;
use App\Models\User\Item;
use App\Models\User\LoyaltyReferral;
use App\Models\User\LoyaltyReferralCode;
use App\Models\User\PosHeldOrder;
use App\Models\User\PosOrder;
use App\Models\User\PosPaymentMethod;
use App\Models\User\SalesDocument;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Support\FeatureCatalog;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\HoldsFeaturesBack;
use Tests\Concerns\MakesSalesDocuments;
use Tests\Concerns\OffersLoyalty;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 21 Phase H3e: a referral code staff take (21.28) - kept on a draft
 * invoice, its referral recorded as the invoice is issued, and at the Point
 * of Sale as the sale is made; refused at its field, saying why, and again
 * as the sale is made; what the form, the till and the invoice's page show.
 */
class LoyaltyReferralStaffTest extends TestCase
{
    use HoldsFeaturesBack;
    use MakesSalesDocuments;
    use OffersLoyalty;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const INVOICES = '/api/v1/sales/invoices';

    private const PROGRAMMES = '/api/v1/loyalty/referral-programmes';

    private const HELD = '/api/v1/pos/held-orders';

    private User $user;

    private Workspace $business;

    private Item $mug;

    private int $programme;

    /** Karim Rahman's code. */
    private string $code;

    /** @var array<string, Contact> by first name */
    private array $people;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->seed(RoleSeeder::class);
        Currency::firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'symbol' => '$', 'is_default' => true, 'is_active' => true]);
        $this->offerLoyalty();
        $this->travelTo('2026-12-22 10:00:00');
        $this->user     = $this->signIn(User::factory()->create(['first_name' => 'Nadia', 'last_name' => 'Karim']));
        $this->business = $this->businessOf($this->user);
        $this->business->forceFill(['base_currency' => 'USD'])->save();
        $this->setUpSales();
        $this->mug = $this->business->items()->create(['type' => 'physical', 'usage' => 'both', 'name' => 'Mug', 'unit' => 'Piece', 'sale_price' => '8.00']);

        foreach (['Karim Rahman', 'Salma Begum', 'Rafi Ahmed', 'Tina Das', 'Mina Khan'] as $name) {
            $first = explode(' ', $name)[0];
            $this->people[$first] = $this->business->contacts()->create(['contact_type' => 'individual', 'role' => 'customer', 'name' => $name, 'email' => strtolower($first).'@example.test']);
        }

        $this->postJson('/api/v1/apps/loyalty/activate')->assertOk();
        $thanks = $this->postJson('/api/v1/loyalty/coupons', [
            'name' => 'Thanks Ten', 'code' => 'THANKS-10', 'discount_type' => 'percentage', 'discount_value' => 10, 'channels' => ['sales'], 'all_customers' => true, 'all_items' => true, 'status' => 'draft',
        ])->assertCreated()->json('data.id');
        $this->programme = $this->postJson(self::PROGRAMMES, [
            'name' => 'Friends Bring Friends', 'referrer_reward' => 'coupon', 'referrer_coupon_id' => $thanks, 'referrer_valid_days' => 30,
            'referred_reward' => 'coupon', 'referred_coupon_id' => $thanks, 'referred_valid_days' => 14, 'qualification' => 'first_purchase', 'waiting_days' => 14, 'ends_on' => '2027-03-31',
        ])->assertCreated()->json('data.id');
        $this->postJson(self::PROGRAMMES."/{$this->programme}/activate")->assertOk();
        $this->code = $this->postJson('/api/v1/loyalty/referrers', ['contact_id' => $this->people['Karim']->id])->assertCreated()->json('data.code');
    }

    public function test_a_draft_invoice_keeps_the_code_and_its_referral_is_recorded_as_it_is_issued(): void
    {
        // As the form asks: its field offered to a new customer, once one is chosen - then whose code it is, and what it gives them. No total changes.
        $this->asked(null, null)->assertJsonPath('data.referral_offered', false)->assertJsonPath('data.referral', null)->assertJsonPath('data.referral_refused', null);
        $this->asked(null, 'Salma')->assertJsonPath('data.referral_offered', true)->assertJsonPath('data.referral', null)->assertJsonPath('data.referral_refused', null);
        $this->asked(' '.strtolower($this->code).' ', 'Salma')
            ->assertJsonPath('data.referral_offered', true)
            ->assertJsonPath('data.referral', ['code' => $this->code, 'referrer' => 'Karim Rahman', 'gives' => 'A code for 10% off, lasting 14 days', 'waiting_days' => 14, 'minimum' => null, 'currency' => 'USD'])
            ->assertJsonPath('data.referral_refused', null)
            ->assertJsonPath('data.grand_total', '16.00');
        // Beside a coupon's and points' - and, not asked, none of it.
        $this->asked($this->code, 'Salma', ['coupon_code' => null, 'loyalty_points' => null])->assertJsonPath('data.referral.code', $this->code)->assertJsonPath('data.coupon', null);
        $this->postJson('/api/v1/sales/calculate', ['lines' => $this->mugs()])->assertOk()->assertJsonMissingPath('data.referral_offered')->assertJsonMissingPath('data.referral');

        // The draft keeps it: no referral yet. A save that does not say keeps it; an empty one takes it off.
        $id   = $this->drafted('Salma', $this->code)->assertCreated()->assertJsonPath('data.referral', ['id' => null, 'code' => $this->code, 'referrer' => null, 'status' => null])->json('data.id');
        $save = fn (array $more) => $this->putJson(self::INVOICES."/{$id}", [...$this->invoiced('Salma'), ...$more])->assertOk();
        $save([])->assertJsonPath('data.referral.code', $this->code);
        $save(['referral_code' => ''])->assertJsonPath('data.referral', null);
        $save(['referral_code' => strtolower($this->code)])->assertJsonPath('data.referral.code', $this->code);
        $this->assertSame(0, LoyaltyReferral::count());

        // Issued, its referral is recorded, and shown on its page and in Loyalty's list.
        $this->postJson(self::INVOICES."/{$id}/issue")->assertOk();
        $referral = LoyaltyReferral::sole();
        $number   = SalesDocument::findOrFail($id)->number;
        $this->assertSame(
            [$this->programme, $this->code, $this->people['Karim']->id, $this->people['Salma']->id, 'sales', $id, null, 'pending', null, null],
            [$referral->referral_programme_id, $referral->code, $referral->referrer_contact_id, $referral->referred_contact_id, $referral->channel, $referral->sales_document_id, $referral->ecommerce_order_id, $referral->status, $referral->ip_address, $referral->paid_on],
        );
        $this->getJson(self::INVOICES."/{$id}")->assertOk()->assertJsonPath('data.referral', ['id' => $referral->id, 'code' => $this->code, 'referrer' => 'Karim Rahman', 'status' => 'pending']);
        $this->getJson('/api/v1/loyalty/referrals')->assertOk()->assertJsonPath('data.0.channel', 'sales')->assertJsonPath('data.0.order', null)->assertJsonPath('data.0.invoice', ['id' => $id, 'number' => $number]);
        $this->assertSame(1, ActivityLog::where('description', "Referral {$this->code} recorded on invoice {$number}: Salma Begum, referred by Karim Rahman")->count());

        // Paid in full, it is rewarded once its days to wait have passed: each side a code of their own.
        $this->pay($id, $this->account(), '16.00', ['payment_date' => '2026-12-22'])->assertCreated();
        $this->assertSame('2026-12-22', $referral->fresh()->paid_on->toDateString());
        $this->travelTo('2027-01-05 10:00:00');
        $this->artisan('loyalty:settle-referrals')->expectsOutput('Settled 1 referral.')->assertSuccessful();
        $referral->refresh();
        $this->assertSame(['rewarded', $this->people['Karim']->id, $this->people['Salma']->id], [$referral->status, $referral->referrerCoupon->contact_id, $referral->referredCoupon->contact_id]);
        $this->getJson(self::INVOICES."/{$id}")->assertOk()->assertJsonPath('data.referral.status', 'rewarded');
    }

    public function test_a_code_not_taken_is_refused_at_its_field_and_again_as_the_invoice_is_issued(): void
    {
        $this->issued('Mina');
        $own   = "This is Karim Rahman's own referral code: it is for the friends they refer.";
        $known = 'Referral codes are for new customers: Mina Khan has bought from you before.';

        // Said as it is typed - and its field not offered to a customer who has bought.
        $this->asked('NOBODY-2222', 'Salma')->assertJsonPath('data.referral', null)->assertJsonPath('data.referral_refused', 'There is no referral code NOBODY-2222: check it, or leave it out.');
        $this->asked($this->code, null)->assertJsonPath('data.referral_refused', 'Choose the customer first: a referral code is for a new one.');
        $this->asked($this->code, 'Karim')->assertJsonPath('data.referral_refused', $own);
        $this->asked($this->code, 'Mina')->assertJsonPath('data.referral_offered', false)->assertJsonPath('data.referral_refused', $known);
        $this->asked($this->code, 'Salma', ['document_date' => '2027-04-01'])->assertJsonPath('data.referral_offered', false)->assertJsonPath('data.referral_refused', 'No referral programme takes codes on this date.');

        // And the save refused, at the field.
        $this->drafted('Karim', $this->code)->assertUnprocessable()->assertJsonValidationErrors(['referral_code' => $own]);
        $this->drafted('Mina', $this->code)->assertUnprocessable()->assertJsonValidationErrors(['referral_code' => $known]);

        // Drafts count against no limit: of two, with one referral for each referrer, the first issued takes it.
        $this->reprogrammed(['per_referrer_limit' => 1]);
        $first  = $this->drafted('Salma', $this->code)->assertCreated()->json('data.id');
        $second = $this->drafted('Rafi', $this->code)->assertCreated()->json('data.id');
        $this->postJson(self::INVOICES."/{$first}/issue")->assertOk();
        $this->postJson(self::INVOICES."/{$second}/issue")->assertUnprocessable()
            ->assertJsonValidationErrors(['referral_code' => "Referral code {$this->code} cannot be taken now: referral code {$this->code} has been used as often as it may be. Take it off the invoice to issue it."]);
        $this->assertSame(['draft', null, 1], [SalesDocument::findOrFail($second)->status->value, SalesDocument::findOrFail($second)->number, LoyaltyReferral::count()]);

        // The first voided, its referral is ruled out and counts no more: the second is issued with its own.
        $this->postJson(self::INVOICES."/{$first}/void", ['reason' => 'Wrong customer'])->assertOk();
        $this->assertSame(['disqualified', 'Its invoice was voided.'], [LoyaltyReferral::sole()->status, LoyaltyReferral::sole()->reason]);
        $this->postJson(self::INVOICES."/{$second}/issue")->assertOk();

        // Two drafts for one customer: only their first purchase carries it. Taken off, the other is issued.
        $this->reprogrammed(['per_referrer_limit' => null]);
        [$one, $two] = [$this->drafted('Tina', $this->code)->json('data.id'), $this->drafted('Tina', $this->code)->json('data.id')];
        $this->postJson(self::INVOICES."/{$one}/issue")->assertOk();
        $this->postJson(self::INVOICES."/{$two}/issue")->assertUnprocessable()
            ->assertJsonValidationErrors(['referral_code' => "Referral code {$this->code} cannot be taken now: referral codes are for new customers: Tina Das has bought from you before. Take it off the invoice to issue it."]);
        $this->putJson(self::INVOICES."/{$two}", [...$this->invoiced('Tina'), 'referral_code' => null])->assertOk();
        $this->postJson(self::INVOICES."/{$two}/issue")->assertOk()->assertJsonPath('data.referral', null);
        $this->assertSame(3, LoyaltyReferral::count());
    }

    public function test_a_deposit_is_no_purchase_yet_and_without_loyalty_no_code_is_taken(): void
    {
        // A deposit's invoice takes no code, and leaves its customer a new one.
        $deposit = $this->drafted('Salma')->assertCreated()->json('data.id');
        SalesDocument::findOrFail($deposit)->forceFill(['is_deposit' => true])->save();
        $this->putJson(self::INVOICES."/{$deposit}", [...$this->invoiced('Salma'), 'referral_code' => $this->code])->assertUnprocessable()
            ->assertJsonValidationErrors(['referral_code' => 'A deposit invoice takes no referral code: give it on the invoice of what is sold.']);
        $this->postJson(self::INVOICES."/{$deposit}/issue")->assertOk();
        $this->asked($this->code, 'Salma')->assertJsonPath('data.referral_offered', true)->assertJsonPath('data.referral.code', $this->code);
        $sale = $this->drafted('Salma', $this->code)->assertCreated()->json('data.id');

        // Loyalty off: not offered, refused saying so - and a draft holding one is not issued with it.
        $this->postJson('/api/v1/apps/loyalty/deactivate')->assertOk();
        $off = 'Referral codes need the Loyalty app: turn it on in the Apps Center first.';
        $this->asked($this->code, 'Rafi')->assertJsonPath('data.referral_offered', false)->assertJsonPath('data.referral_refused', $off);
        $this->asked(null, 'Rafi')->assertJsonPath('data.referral_offered', false)->assertJsonPath('data.referral_refused', null);
        $this->postJson(self::INVOICES."/{$sale}/issue")->assertUnprocessable()
            ->assertJsonValidationErrors(['referral_code' => "Referral code {$this->code} cannot be taken now: ".lcfirst($off).' Take it off the invoice to issue it.']);
        $this->assertSame(0, LoyaltyReferral::count());

        // Held back by izSuite: the same, saying so.
        $this->postJson('/api/v1/apps/loyalty/activate')->assertOk();
        $this->holdBack(FeatureCatalog::REFERRALS);
        $held = 'Referral codes are not being taken just now.';
        $this->asked($this->code, 'Rafi')->assertJsonPath('data.referral_offered', false)->assertJsonPath('data.referral_refused', $held);
        $this->postJson(self::INVOICES."/{$sale}/issue")->assertUnprocessable()
            ->assertJsonValidationErrors(['referral_code' => "Referral code {$this->code} cannot be taken now: ".lcfirst($held).' Take it off the invoice to issue it.']);

        // On again, it is.
        $this->giveBack(FeatureCatalog::REFERRALS);
        $this->postJson(self::INVOICES."/{$sale}/issue")->assertOk();
        $this->assertSame('pending', LoyaltyReferral::sole()->status);
    }

    public function test_the_till_takes_a_code_from_a_new_customer_and_a_held_cart_keeps_it(): void
    {
        $cash = $this->openTill();

        // The walk-in customer is none to it; a named one is, and pays the same.
        $this->quoted(['contact_id' => $this->people['Walk-in']->id, 'referral_code' => ''])->assertJsonPath('data.referral_offered', false)->assertJsonPath('data.referral_refused', null);
        $this->quoted(['contact_id' => $this->people['Walk-in']->id, 'referral_code' => $this->code])->assertJsonPath('data.referral_refused', 'Choose the customer first: a referral code is for a new one.');
        $this->quoted(['contact_id' => $this->people['Salma']->id, 'referral_code' => ''])->assertJsonPath('data.referral_offered', true)->assertJsonPath('data.referral', null);
        $this->quoted(['contact_id' => $this->people['Salma']->id, 'referral_code' => strtolower($this->code)])
            ->assertJsonPath('data.referral.code', $this->code)->assertJsonPath('data.referral.referrer', 'Karim Rahman')->assertJsonPath('data.referral.gives', 'A code for 10% off, lasting 14 days')
            ->assertJsonPath('data.grand_total', '16.00');
        $this->quoted(['contact_id' => $this->people['Salma']->id])->assertJsonMissingPath('data.referral_offered');

        // Refused at its field, nothing is made; taken, the sale records its referral - paid, so its days to wait run from today.
        $sell = fn (string $who, array $more = []) => $this->postJson('/api/v1/pos/orders', ['contact_id' => $this->people[$who]->id, 'lines' => [['item_id' => $this->mug->id, 'quantity' => '2']], 'total' => '16.00', 'payments' => [['method_id' => $cash, 'amount' => '16.00']], 'referral_code' => $this->code, ...$more]);
        $sell('Walk-in')->assertUnprocessable()->assertJsonValidationErrors(['referral_code' => 'Choose the customer first: a referral code is for a new one.']);
        $sell('Karim')->assertUnprocessable()->assertJsonValidationErrors('referral_code');
        $this->assertSame([0, 0], [PosOrder::count(), LoyaltyReferral::count()]);
        $invoice  = PosOrder::findOrFail($sell('Salma')->assertCreated()->json('data.id'))->invoice;
        $referral = LoyaltyReferral::sole();
        $this->assertSame(['pos', $invoice->id, $this->people['Salma']->id, 'pending', '2026-12-22'], [$referral->channel, $referral->sales_document_id, $referral->referred_contact_id, $referral->status, $referral->paid_on->toDateString()]);
        $this->getJson(self::INVOICES."/{$invoice->id}")->assertOk()->assertJsonPath('data.referral.id', $referral->id);
        $this->assertSame(1, ActivityLog::where('description', "Referral {$this->code} recorded on sale {$invoice->number}: Salma Begum, referred by Karim Rahman")->count());
        $sell('Salma')->assertUnprocessable()->assertJsonValidationErrors(['referral_code' => 'Referral codes are for new customers: Salma Begum has bought from you before.']);

        // With no days to wait, both sides are rewarded as the sale is made.
        $this->reprogrammed(['waiting_days' => 0]);
        $sell('Rafi')->assertCreated();
        $this->assertSame('rewarded', LoyaltyReferral::query()->latest('id')->first()->status);

        // A held cart keeps its code, checked again as it is resumed.
        $hold = fn () => $this->postJson(self::HELD, ['contact_id' => $this->people['Tina']->id, 'lines' => [['item_id' => $this->mug->id, 'quantity' => '1']], 'referral_code' => ' '.strtolower($this->code)])->assertCreated()->json('data.id');
        $held = $hold();
        $this->assertSame($this->code, PosHeldOrder::findOrFail($held)->cart['referral_code']);
        $this->postJson(self::HELD."/{$held}/resume")->assertOk()->assertJsonPath('data.referral_code', $this->code)->assertJsonPath('data.changes', []);
        $held     = $hold();
        $referrer = LoyaltyReferralCode::where('code', $this->code)->value('id');
        $this->postJson("/api/v1/loyalty/referrers/{$referrer}/block", ['reason' => 'Refers themself'])->assertOk();
        $this->postJson(self::HELD."/{$held}/resume")->assertOk()
            ->assertJsonPath('data.referral_code', null)
            ->assertJsonPath('data.changes', ["Referral code {$this->code} cannot be taken now: referral code {$this->code} is no longer taken. It is left out."]);
        $this->postJson("/api/v1/loyalty/referrers/{$referrer}/unblock")->assertOk();

        // Blocked between the cart's check and the sale's making: checked again as it is made, refused, and nothing of it kept.
        SalesDocument::created(fn () => LoyaltyReferralCode::whereKey($referrer)->update(['blocked_at' => now()]));
        $sell('Tina')->assertUnprocessable()
            ->assertJsonValidationErrors(['referral_code' => "Referral code {$this->code} cannot be taken now: referral code {$this->code} is no longer taken. Take it off the sale to complete it."]);
        $this->assertSame([2, 2], [PosOrder::count(), LoyaltyReferral::count()]);
    }

    /** What the invoice form asks of $who - no one, when null - with code $code and $more. */
    /** Doc 18 section 18.10: a sale waiting for its payment carries its referral, not paid yet; cancelled, it is ruled out. */
    public function test_a_sale_waiting_for_its_payment_carries_its_referral_until_it_is_cancelled(): void
    {
        $cash = $this->openTill();
        PosPaymentMethod::query()->update(['confirms_later' => true]);
        $sell = fn (string $who) => $this->postJson('/api/v1/pos/orders', [
            'contact_id' => $this->people[$who]->id, 'lines' => [['item_id' => $this->mug->id, 'quantity' => '2']], 'total' => '16.00', 'payments' => [['method_id' => $cash, 'amount' => '16.00']], 'referral_code' => $this->code,
        ])->assertCreated()->assertJsonPath('data.status', 'payment_pending')->json('data.id');

        $first = $sell('Salma');
        $this->assertSame(['pending', null], [LoyaltyReferral::sole()->status, LoyaltyReferral::sole()->paid_on]);
        $this->postJson("/api/v1/pos/orders/{$first}/cancel", ['reason' => 'It never came'])->assertOk();
        $this->assertNotSame('pending', LoyaltyReferral::sole()->status);

        // Completed, its days to wait run from the day it is.
        $second = $sell('Rafi');
        $this->postJson('/api/v1/pos/order-payments/'.PosOrder::findOrFail($second)->payments()->sole()->id.'/confirm')->assertOk();
        $this->assertSame(['pending', '2026-12-22'], [LoyaltyReferral::query()->latest('id')->first()->status, LoyaltyReferral::query()->latest('id')->first()->paid_on->toDateString()]);
    }

    private function asked(?string $code, ?string $who, array $more = []): TestResponse
    {
        return $this->postJson('/api/v1/sales/calculate', ['lines' => $this->mugs(), 'contact_id' => $who ? $this->people[$who]->id : null, 'document_date' => '2026-12-22', 'referral_code' => $code, ...$more])->assertOk();
    }

    private function mugs(): array
    {
        return [['item_id' => $this->mug->id, 'name' => 'Mug', 'quantity' => '2', 'unit_price' => '8.00']];
    }

    private function invoiced(string $who): array
    {
        return $this->invoice(['contact_id' => $this->people[$who]->id, 'document_date' => '2026-12-22', 'lines' => $this->mugs()]);
    }

    /** A draft invoice of two mugs to $who, given code $code. */
    private function drafted(string $who, ?string $code = null): TestResponse
    {
        return $this->postJson(self::INVOICES, [...$this->invoiced($who), 'referral_code' => $code]);
    }

    private function issued(string $who): int
    {
        $id = $this->drafted($who)->assertCreated()->json('data.id');
        $this->postJson(self::INVOICES."/{$id}/issue")->assertOk();

        return $id;
    }

    /** The programme with $fields changed. */
    private function reprogrammed(array $fields): void
    {
        $this->putJson(self::PROGRAMMES."/{$this->programme}", [...$this->getJson(self::PROGRAMMES."/{$this->programme}")->json('data'), ...$fields])->assertOk();
    }

    /** The Front Counter open to the user, the walk-in customer named: its cash method's id. */
    private function openTill(): int
    {
        Application::create(['app_key' => 'pos', 'name' => 'Point of Sale', 'family_key' => 'pos', 'edition' => 'full', 'category_id' => Application::where('app_key', 'loyalty')->value('category_id'), 'sort_order' => 30, 'is_active' => true, 'status' => 'available'])
            ->packages()->attach(Package::pluck('id'));
        $dhaka = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Dhaka', 'code' => 'DHK']);
        $this->business->paymentAccounts()->create(['type' => 'cash', 'name' => 'Shop Till', 'currency' => 'USD']);
        $this->postJson('/api/v1/apps/pos/activate')->assertOk();
        $cash = (int) $this->getJson('/api/v1/pos/registers/options')->assertOk()->json('data.payment_methods.0.id');
        $this->people['Walk-in'] = $this->business->contacts()->create(['contact_type' => 'individual', 'role' => 'customer', 'name' => 'Walk-in Customer']);
        $this->business->posSetting()->firstOrFail()->update(['walk_in_contact_id' => $this->people['Walk-in']->id]);
        $register = $this->postJson('/api/v1/pos/registers', ['name' => 'Front Counter', 'code' => 'R1', 'location_id' => $dhaka->id, 'currency' => 'USD', 'payment_method_ids' => [$cash], 'cashier_ids' => [$this->user->id]])->assertCreated()->json('data.id');
        $this->postJson('/api/v1/pos/sessions', ['pos_register_id' => $register, 'opening_float' => '50'])->assertCreated();

        return $cash;
    }

    /** The cart of two mugs, as the till prices it, with $fields. */
    private function quoted(array $fields): TestResponse
    {
        return $this->getJson('/api/v1/pos/sell/quote?'.http_build_query(['lines' => [['item_id' => $this->mug->id, 'quantity' => '2']], ...$fields]))->assertOk();
    }
}
