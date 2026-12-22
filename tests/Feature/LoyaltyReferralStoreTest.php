<?php

namespace Tests\Feature;

use App\Models\Billing\Package;
use App\Models\Frontend\AppDependency;
use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
use App\Models\User\Contact;
use App\Models\User\EcommerceOrder;
use App\Models\User\LoyaltyReferral;
use App\Models\User\LoyaltyReferralCode;
use App\Models\User\SalesDocument;
use App\Models\User\StorefrontCustomer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\ChecksOutAStore;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\RunsAStorefront;
use Tests\Concerns\SignsInStoreCustomers;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 21 Phase H3a: referrals at the online store (21.28) - a signed-in
 * customer's own code and link, made by them while a programme takes
 * referrals, with what it gives them and their friends; a new customer's
 * first order given it - typed, or kept from the link - recorded with it,
 * pending, and linked to its invoice; a code not taken said at checkout,
 * the order going on without it: unknown, the customer's own - their
 * contact, e-mail or phone - for one who bought before, blocked, the
 * programme paused, or its limit reached. Phase H3b: checkout's field
 * offered while a programme takes referrals, but not to one who bought
 * before, with what the code gives; and the account leading to its referral
 * page.
 */
class LoyaltyReferralStoreTest extends TestCase
{
    use ChecksOutAStore;
    use OffersSalesLite;
    use RefreshDatabase;
    use RunsAStorefront;
    use SignsInStoreCustomers;
    use SignsIntoBusinesses;

    private const ORDERS = '/api/v1/ecommerce/orders';

    private const PROGRAMMES = '/api/v1/loyalty/referral-programmes';

    private int $programme;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->travelTo('2026-12-19 10:00:00');
        $this->openStorefront(['Ceramic Mug' => ['sale_price' => '8.00']]);
        $this->listed('Ceramic Mug');
        $this->setUpCheckout();

        $loyalty = Application::create(['app_key' => 'loyalty', 'name' => 'Loyalty', 'family_key' => 'loyalty', 'edition' => 'full', 'category_id' => Application::where('app_key', 'ecommerce')->value('category_id'), 'sort_order' => 70, 'is_active' => true, 'status' => 'available']);
        $loyalty->packages()->attach(Package::pluck('id'));
        AppDependency::create(['app_id' => $loyalty->id, 'requires_family' => 'sales', 'min_edition' => 'lite']);
        $this->postJson('/api/v1/apps/loyalty/activate')->assertOk();

        // Friends Bring Friends: each side a code for 10% off - the referrer's for 30 days, the friend's for 14.
        $thanks = $this->postJson('/api/v1/loyalty/coupons', [
            'name' => 'Thanks Ten', 'code' => 'THANKS-10', 'discount_type' => 'percentage', 'discount_value' => 10, 'channels' => ['store'], 'all_customers' => true, 'all_items' => true, 'status' => 'draft',
        ])->assertCreated()->json('data.id');
        $this->programme = $this->postJson(self::PROGRAMMES, [
            'name' => 'Friends Bring Friends', 'referrer_reward' => 'coupon', 'referrer_coupon_id' => $thanks, 'referrer_valid_days' => 30,
            'referred_reward' => 'coupon', 'referred_coupon_id' => $thanks, 'referred_valid_days' => 14, 'qualification' => 'first_purchase', 'waiting_days' => 14,
        ])->assertCreated()->json('data.id');
        $this->postJson(self::PROGRAMMES."/{$this->programme}/activate")->assertOk();
    }

    public function test_a_customer_makes_their_code_and_a_new_customer_ordering_with_it_is_referred(): void
    {
        // Karim's referral page: what the programme gives - and his code, once he makes it.
        $karim = $this->verifiedCustomer();
        $this->asCustomer($karim)->getJson(self::STORE.'/account')->assertOk()->assertJsonPath('data.referrals', true);
        $this->getJson(self::STORE.'/account/referral')->assertOk()
            ->assertJsonPath('data.programme', [
                'name' => 'Friends Bring Friends', 'you_get' => 'A code for 10% off, lasting 30 days', 'they_get' => 'A code for 10% off, lasting 14 days',
                'minimum' => null, 'currency' => 'USD', 'waiting_days' => 14, 'ends_on' => null,
            ])
            ->assertJsonPath('data.code', null)
            ->assertJsonPath('data.can_make', true);
        $code = $this->postJson(self::STORE.'/account/referral')->assertOk()->assertJsonPath('message', 'Your referral code is ready.')
            ->assertJsonPath('data.can_make', false)->assertJsonPath('data.referred', 0)->json('data.code');
        $this->assertMatchesRegularExpression('/^KARIM-[A-HJ-NP-Z2-9]{4}$/', $code);
        $link = rtrim((string) config('app.frontend_url'), '/')."/store/rahman-shop?ref={$code}";
        $this->postJson(self::STORE.'/account/referral')->assertOk()->assertJsonPath('data.code', $code)->assertJsonPath('data.link', $link);

        // Salma, new here, gives it at checkout - in small letters, from his link - and is referred.
        $this->asCustomer(null);
        $cart = $this->cartWith(['ceramic-mug' => 2]);
        $this->quote($cart, ['referral_code' => ' '.strtolower($code).' '])->assertOk()
            ->assertJsonPath('data.referral', ['code' => $code, 'gives' => 'A code for 10% off, lasting 14 days', 'waiting_days' => 14, 'minimum' => null, 'currency' => 'USD', 'problem' => null])
            ->assertJsonPath('data.checkout.referrals', true);
        $this->place($cart, $this->order('21.00', ['customer' => ['name' => 'Salma Begum', 'email' => 'salma@example.test', 'phone' => '+8801800000002'], 'referral_code' => strtolower($code)]))->assertCreated();

        $order    = EcommerceOrder::sole();
        $referral = LoyaltyReferral::sole();
        $referrer = Contact::where('email', 'karim@example.test')->sole();
        $this->assertSame(
            [$this->programme, LoyaltyReferralCode::sole()->id, $code, $referrer->id, $order->contact_id, 'store', $order->id, null, 'pending', '127.0.0.1'],
            [$referral->referral_programme_id, $referral->referral_code_id, $referral->code, $referral->referrer_contact_id, $referral->referred_contact_id, $referral->channel, $referral->ecommerce_order_id, $referral->sales_document_id, $referral->status, $referral->ip_address],
        );

        // Its order confirmed, the referral is linked to its invoice.
        $this->admin()->postJson(self::ORDERS."/{$order->id}/confirm")->assertOk();
        $invoice = SalesDocument::sole();
        $this->assertSame($invoice->id, $referral->fresh()->sales_document_id);

        // The business's referrals, referrer and programme.
        $this->getJson('/api/v1/loyalty/referrals')->assertOk()->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.code', $code)
            ->assertJsonPath('data.0.programme', ['id' => $this->programme, 'name' => 'Friends Bring Friends'])
            ->assertJsonPath('data.0.referrer', ['id' => $referrer->id, 'name' => 'Karim Rahman'])
            ->assertJsonPath('data.0.referred', ['id' => $order->contact_id, 'name' => 'Salma Begum'])
            ->assertJsonPath('data.0.channel', 'store')
            ->assertJsonPath('data.0.order', ['id' => $order->id, 'number' => $order->number])
            ->assertJsonPath('data.0.invoice', ['id' => $invoice->id, 'number' => $invoice->number])
            ->assertJsonPath('data.0.status', 'pending');
        $this->getJson('/api/v1/loyalty/referrals?search=salma&status=pending')->assertOk()->assertJsonPath('pagination.total', 1);
        $this->getJson('/api/v1/loyalty/referrals?status=rewarded')->assertOk()->assertJsonPath('pagination.total', 0);
        $this->getJson('/api/v1/loyalty/referrers/'.LoyaltyReferralCode::sole()->id)->assertOk()
            ->assertJsonPath('data.source', 'storefront')
            ->assertJsonPath('data.referred', 1)
            ->assertJsonPath('data.links', [['store' => 'Rahman Shop', 'link' => $link]]);
        $this->getJson(self::PROGRAMMES)->assertOk()->assertJsonPath('data.0.referrals', 1);
        $this->asCustomer($karim)->getJson(self::STORE.'/account/referral')->assertOk()->assertJsonPath('data.referred', 1)->assertJsonPath('data.rewarded', 0);

        $this->assertTrue(ActivityLog::query()->where('description', "Referral code {$code} made by Karim Rahman in their account at Rahman Shop")->exists());
        $this->assertTrue(ActivityLog::query()->where('description', "Referral {$code} recorded on online order {$order->number}: Salma Begum, referred by Karim Rahman")->exists());
    }

    /** Doc 21 Phase K1: the account goes with its contact as two are merged - and its page still has the code. */
    public function test_an_account_keeps_its_code_as_its_contact_is_merged(): void
    {
        $token = $this->verifiedCustomer();
        $code  = $this->asCustomer($token)->postJson(self::STORE.'/account/referral')->assertOk()->json('data.code');
        $copy  = Contact::where('email', 'karim@example.test')->sole();
        $kept  = Contact::query()->forceCreate(['workspace_id' => $this->business->id, 'contact_type' => 'individual', 'role' => 'customer', 'name' => 'Karim Rahman', 'contact_number' => 'C-900', 'is_active' => true]);

        $this->admin()->getJson("/api/v1/contacts/{$kept->id}/merge?merged_id={$copy->id}")->assertOk()->assertJsonPath('data.moving.store_accounts', 1);
        $this->postJson("/api/v1/contacts/{$kept->id}/merge", ['merged_id' => $copy->id])->assertOk();

        $this->assertSame($kept->id, StorefrontCustomer::sole()->contact_id);
        $this->asCustomer($token)->getJson(self::STORE.'/account/referral')->assertOk()->assertJsonPath('data.code', $code)->assertJsonPath('data.can_make', false);
        $this->postJson(self::STORE.'/account/referral')->assertOk()->assertJsonPath('data.code', $code);
        $this->assertSame(1, LoyaltyReferralCode::count());
    }

    public function test_a_code_not_taken_is_said_at_checkout_and_the_order_goes_on_without_it(): void
    {
        $karim = $this->verifiedCustomer();
        $code  = $this->asCustomer($karim)->postJson(self::STORE.'/account/referral')->assertOk()->json('data.code');

        // A code there is not.
        $this->asCustomer(null);
        $cart = $this->cartWith(['ceramic-mug' => 1]);
        $this->quote($cart, ['referral_code' => 'nope-1234'])->assertOk()->assertJsonPath('data.referral', ['code' => 'NOPE-1234', 'gives' => null, 'waiting_days' => null, 'minimum' => null, 'currency' => 'USD', 'problem' => 'There is no referral code NOPE-1234: check it, or leave it out.']);
        $this->place($cart, $this->order('13.00', ['customer' => ['name' => 'Rina Akter', 'email' => 'rina@example.test', 'phone' => '+8801900000003'], 'referral_code' => 'nope-1234']))->assertCreated();

        // Karim's own, signed in: said - and as a guest giving his e-mail, or sharing his phone, not taken, though checkout says nothing of who they are.
        $this->asCustomer($karim);
        $cart = $this->cartWith(['ceramic-mug' => 1]);
        $this->quote($cart, ['referral_code' => $code])->assertOk()->assertJsonPath('data.referral.problem', 'This is your own referral code: it is for the friends you refer.');
        $this->place($cart, $this->order('13.00', ['referral_code' => $code]))->assertCreated();
        $this->asCustomer(null);
        $cart = $this->cartWith(['ceramic-mug' => 1]);
        $this->quote($cart, ['referral_code' => $code, 'email' => 'KARIM@example.test'])->assertOk()->assertJsonPath('data.referral.problem', null);
        $this->place($cart, $this->order('13.00', ['referral_code' => $code]))->assertCreated();
        Contact::where('email', 'karim@example.test')->update(['phone' => '+880 1711-000000']);
        $cart = $this->cartWith(['ceramic-mug' => 1]);
        $this->place($cart, $this->order('13.00', ['customer' => ['name' => 'Rafi Ahmed', 'email' => 'rafi@example.test', 'phone' => '01711000000'], 'referral_code' => $code]))->assertCreated();
        $this->assertSame(0, LoyaltyReferral::count());

        // One who bought before is no new customer: said once they are signed in.
        // - before that, checkout offers its field; after, no more.
        $salma = $this->verifiedCustomer('salma@example.test', 'Salma Begum');
        $this->asCustomer($salma);
        $cart = $this->cartWith(['ceramic-mug' => 1]);
        $this->quote($cart)->assertOk()->assertJsonPath('data.checkout.referrals', true);
        $this->place($cart, $this->order('13.00'))->assertCreated();
        $cart = $this->cartWith(['ceramic-mug' => 1]);
        $this->quote($cart, ['referral_code' => $code])->assertOk()->assertJsonPath('data.checkout.referrals', false)
            ->assertJsonPath('data.referral.problem', 'Referral codes are for new customers: you have shopped with us before.');
        $this->place($cart, $this->order('13.00', ['referral_code' => $code]))->assertCreated();
        $this->assertSame(0, LoyaltyReferral::count());

        // Blocked: no longer taken, nor linked on Karim's page.
        $referrer = LoyaltyReferralCode::sole()->id;
        $this->admin()->postJson("/api/v1/loyalty/referrers/{$referrer}/block", ['reason' => 'Posted on a coupon site'])->assertOk();
        $this->asCustomer(null);
        $this->quote($this->cartWith(['ceramic-mug' => 1]), ['referral_code' => $code])->assertOk()->assertJsonPath('data.referral.problem', "Referral code {$code} is no longer taken.");
        $this->asCustomer($karim)->getJson(self::STORE.'/account/referral')->assertOk()->assertJsonPath('data.code', $code)->assertJsonPath('data.blocked', true)->assertJsonPath('data.link', null);
        $this->admin()->postJson("/api/v1/loyalty/referrers/{$referrer}/unblock")->assertOk();

        // The programme paused: no code taken, and none made.
        $this->postJson(self::PROGRAMMES."/{$this->programme}/pause")->assertOk();
        $this->asCustomer(null);
        $this->quote($this->cartWith(['ceramic-mug' => 1]), ['referral_code' => $code])->assertOk()->assertJsonPath('data.referral.problem', 'Referral codes are not being taken just now.')
            ->assertJsonPath('data.checkout.referrals', false);
        // - Karim's account still leads to the page with his; Tina's, with none, does not.
        $this->asCustomer($karim)->getJson(self::STORE.'/account')->assertOk()->assertJsonPath('data.referrals', true);
        $this->asCustomer($this->verifiedCustomer('tina@example.test', 'Tina Das'));
        $this->getJson(self::STORE.'/account')->assertOk()->assertJsonPath('data.referrals', false);
        $this->getJson(self::STORE.'/account/referral')->assertOk()->assertJsonPath('data.programme', null)->assertJsonPath('data.can_make', false);
        $this->postJson(self::STORE.'/account/referral')->assertUnprocessable()->assertJsonValidationErrors(['code' => 'Referral codes are not being given just now.']);

        // No code given: nothing said.
        $this->quote($this->cartWith(['ceramic-mug' => 1]))->assertOk()->assertJsonPath('data.referral', null);
        $this->assertSame(0, LoyaltyReferral::count());
    }

    public function test_a_referrers_limit_counts_the_referrals_made(): void
    {
        $this->putJson(self::PROGRAMMES."/{$this->programme}", [
            ...$this->getJson(self::PROGRAMMES."/{$this->programme}")->json('data'), 'per_referrer_limit' => 1,
        ])->assertOk()->assertJsonPath('data.per_referrer_limit', 1);
        $code = $this->asCustomer($this->verifiedCustomer())->postJson(self::STORE.'/account/referral')->assertOk()->json('data.code');

        $this->asCustomer(null);
        $this->place($this->cartWith(['ceramic-mug' => 1]), $this->order('13.00', ['customer' => ['name' => 'Salma Begum', 'email' => 'salma@example.test', 'phone' => '+8801800000002'], 'referral_code' => $code]))->assertCreated();
        $cart = $this->cartWith(['ceramic-mug' => 1]);
        $this->quote($cart, ['referral_code' => $code])->assertOk()->assertJsonPath('data.referral.problem', "Referral code {$code} has been used as often as it may be.");
        $this->place($cart, $this->order('13.00', ['customer' => ['name' => 'Rina Akter', 'email' => 'rina@example.test', 'phone' => '+8801900000003'], 'referral_code' => $code]))->assertCreated();

        $this->assertSame(['Salma Begum'], LoyaltyReferral::with('referred')->get()->pluck('referred.name')->all());
    }

    /** The calls that follow by the business's owner. */
    private function admin(): static
    {
        $this->asCustomer(null);
        Sanctum::actingAs($this->user);

        return $this;
    }
}
