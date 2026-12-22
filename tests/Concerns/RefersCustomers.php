<?php

namespace Tests\Concerns;

use App\Models\Billing\Package;
use App\Models\Frontend\AppDependency;
use App\Models\Frontend\Application;
use App\Models\User\EcommerceOrder;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;

/**
 * Referrals at a store (Doc 21 Phase H3), on RunsAStorefront's and
 * ChecksOutAStore's, from 19 Dec 2026: the Ceramic Mug at $8, Loyalty on, the
 * draft coupon Thanks Ten (THANKS-10, 10% off at the store) for the codes'
 * terms, and Friends Bring Friends active - each side a code, the referrer's
 * for 30 days and the friend's for 14, once 14 days have passed.
 */
trait RefersCustomers
{
    protected const ORDERS = '/api/v1/ecommerce/orders';

    protected const PROGRAMMES = '/api/v1/loyalty/referral-programmes';

    protected int $programme;

    /** The coupon whose terms the codes have. */
    protected int $thanks;

    protected function openReferrals(): void
    {
        Mail::fake();
        $this->travelTo('2026-12-19 10:00:00');
        $this->openStorefront(['Ceramic Mug' => ['sale_price' => '8.00']]);
        $this->listed('Ceramic Mug');
        $this->setUpCheckout();

        $loyalty = Application::create(['app_key' => 'loyalty', 'name' => 'Loyalty', 'family_key' => 'loyalty', 'edition' => 'full', 'category_id' => Application::where('app_key', 'ecommerce')->value('category_id'), 'sort_order' => 70, 'is_active' => true, 'status' => 'available']);
        $loyalty->packages()->attach(Package::pluck('id'));
        AppDependency::create(['app_id' => $loyalty->id, 'requires_family' => 'sales', 'min_edition' => 'lite']);
        $this->postJson('/api/v1/apps/loyalty/activate')->assertOk();

        $this->thanks = $this->postJson('/api/v1/loyalty/coupons', [
            'name' => 'Thanks Ten', 'code' => 'THANKS-10', 'discount_type' => 'percentage', 'discount_value' => 10, 'channels' => ['store'], 'all_customers' => true, 'all_items' => true, 'status' => 'draft',
        ])->assertCreated()->json('data.id');
        $this->programme = $this->postJson(self::PROGRAMMES, [
            'name' => 'Friends Bring Friends', 'referrer_reward' => 'coupon', 'referrer_coupon_id' => $this->thanks, 'referrer_valid_days' => 30,
            'referred_reward' => 'coupon', 'referred_coupon_id' => $this->thanks, 'referred_valid_days' => 14, 'qualification' => 'first_purchase', 'waiting_days' => 14,
        ])->assertCreated()->json('data.id');
        $this->postJson(self::PROGRAMMES."/{$this->programme}/activate")->assertOk();
    }

    /** The programme with $fields changed, by the business's owner. */
    protected function reprogrammed(array $fields): void
    {
        $this->admin()->putJson(self::PROGRAMMES."/{$this->programme}", [
            ...$this->getJson(self::PROGRAMMES."/{$this->programme}")->json('data'), ...$fields,
        ])->assertOk();
    }

    /** The code signed-in customer $token makes on their referral page. */
    protected function codeOf(string $token): string
    {
        return $this->asCustomer($token)->postJson(self::STORE.'/account/referral')->assertOk()->json('data.code');
    }

    /** $name's first order of $mugs mugs with referral code $code, placed from address $ip: as a guest, or signed in by $token. */
    protected function referredOrder(string $code, string $name, int $mugs = 1, string $ip = '203.0.113.5', array $customer = [], ?string $token = null): EcommerceOrder
    {
        $handle = strtolower(explode(' ', $name)[0]);

        $this->asCustomer($token)->withServerVariables(['REMOTE_ADDR' => $ip]);
        $this->place($this->cartWith(['ceramic-mug' => $mugs]), $this->order(number_format(8 * $mugs + 5, 2, '.', ''), [
            ...($token ? [] : ['customer' => ['name' => $name, 'email' => "{$handle}@example.test", 'phone' => '+88018'.sprintf('%08d', crc32($name) % 100000000), ...$customer]]),
            'referral_code' => $code,
        ]))->assertCreated();
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);

        return EcommerceOrder::query()->latest('id')->firstOrFail();
    }

    /** $order confirmed, and paid $amount - in full, when not given - on $day, today unless given: by the business's owner. */
    protected function paid(EcommerceOrder $order, ?string $amount = null, ?string $day = null): EcommerceOrder
    {
        $this->admin();

        if ($order->fresh()->sales_document_id === null) {
            $this->postJson(self::ORDERS."/{$order->id}/confirm")->assertOk();
        }

        $this->postJson(self::ORDERS."/{$order->id}/payments", ['amount' => $amount ?? (string) $order->grand_total, 'payment_date' => $day ?? now()->toDateString()])->assertOk();

        return $order->fresh();
    }

    /** The scheduler's hourly run, saying how many referrals it settled. */
    protected function settles(int $referrals): void
    {
        $this->artisan('loyalty:settle-referrals')->expectsOutput('Settled '.$referrals.' '.($referrals === 1 ? 'referral' : 'referrals').'.')->assertSuccessful();
    }

    /** The calls that follow by the business's owner. */
    protected function admin(): static
    {
        $this->asCustomer(null);
        Sanctum::actingAs($this->user);

        return $this;
    }
}
