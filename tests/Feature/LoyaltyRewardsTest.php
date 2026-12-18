<?php

namespace Tests\Feature;

use App\Models\User\LoyaltyCoupon;
use App\Models\User\User;
use App\Models\User\Workspace;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\MakesSalesDocuments;
use Tests\Concerns\OffersLoyalty;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 21 Phase G4a: what else a loyalty programme's points buy (21.24) - its
 * rewards, added, listed, changed and kept once redeemed; a reward redeemed
 * for a member spending their points and giving a single-use code of their
 * own, or a benefit given by hand; refused saying why; cancelled while its
 * code is unused, its points given back. And coupons' free item: the
 * cheapest one of those it is for.
 *
 * Uddin Traders is a member of Rewards Club - Stars, redeemed in Sales -
 * with 1,000. Their invoice: two Office Chairs at 150.00 less 10% (270.00)
 * and Delivery (25.00).
 */
class LoyaltyRewardsTest extends TestCase
{
    use MakesSalesDocuments;
    use OffersLoyalty;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const DAY = '2026-11-20';

    private const MEMBERS = '/api/v1/loyalty/members';

    private User $user;

    private Workspace $business;

    private int $programme;

    private int $member;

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

        $this->programme = $this->postJson('/api/v1/loyalty/programmes', [
            'name' => 'Rewards Club', 'points_name' => 'Stars', 'earn_points' => 1, 'earn_per' => 10, 'starts_on' => '2026-11-01', 'channels' => ['sales'],
            'redeem_points' => 100, 'redeem_value' => '5.00', 'redeem_minimum' => 50, 'redeem_max_percent' => 50,
        ])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/loyalty/programmes/{$this->programme}/activate")->assertOk();
        $this->member = $this->postJson(self::MEMBERS, ['programme_id' => $this->programme, 'contact_id' => $this->customer->id])->assertCreated()->json('data.id');
        $this->postJson(self::MEMBERS."/{$this->member}/adjust", ['points' => 1000, 'reason' => 'Welcome gift'])->assertSuccessful();
    }

    public function test_a_programmes_rewards_are_added_listed_changed_and_kept_once_redeemed(): void
    {
        $rewards = "/api/v1/loyalty/programmes/{$this->programme}/rewards";

        $ten = $this->postJson($rewards, $this->reward(['max_discount' => 20, 'valid_days' => 30]))->assertCreated()
            ->assertJsonPath('message', 'Reward added.')
            ->assertJsonPath('data.kind', 'percentage')
            ->assertJsonPath('data.value', '10.00')
            ->assertJsonPath('data.max_discount', '20.00')
            ->assertJsonPath('data.valid_days', 30)
            ->assertJsonPath('data.redeemed', 0)
            ->json('data.id');
        $this->postJson($rewards, $this->reward(['name' => 'Free Chair', 'points' => 2000, 'kind' => 'free_item', 'item_id' => $this->chair->id]))->assertCreated()
            ->assertJsonPath('data.item', ['id' => $this->chair->id, 'name' => 'Office Chair'])
            ->assertJsonPath('data.value', null);
        // A benefit is given by hand: no code, so no days.
        $this->postJson($rewards, $this->reward(['name' => 'Coffee with Us', 'points' => 300, 'kind' => 'benefit', 'description' => 'A coffee at the shop, on us.', 'valid_days' => 30]))->assertCreated()
            ->assertJsonPath('data.description', 'A coffee at the shop, on us.')
            ->assertJsonPath('data.valid_days', null);
        $five = $this->postJson($rewards, $this->reward(['name' => 'Five Off', 'points' => 400, 'kind' => 'amount', 'value' => 5]))->assertCreated()->json('data.id');

        // Refused saying why: free shipping where the programme does not redeem at the Online Store; too much off; a free item not named; a name taken.
        $this->postJson($rewards, $this->reward(['name' => 'Free Delivery', 'kind' => 'free_shipping']))->assertUnprocessable()
            ->assertJsonPath('errors.kind.0', 'Free shipping is taken at the Online Store: the programme redeems points there first.');
        $this->postJson($rewards, $this->reward(['name' => 'Too Much', 'value' => 120]))->assertUnprocessable()->assertJsonPath('errors.value.0', 'Take off 100% at most.');
        $this->postJson($rewards, $this->reward(['name' => 'No Item', 'kind' => 'free_item']))->assertUnprocessable()->assertJsonPath('errors.item_id.0', 'Choose the item it gives.');
        $this->postJson($rewards, $this->reward(['name' => 'Some Item', 'kind' => 'free_item', 'item_id' => 999999]))->assertUnprocessable()->assertJsonPath('errors.item_id.0', 'Choose one of your items.');
        $this->postJson($rewards, $this->reward())->assertUnprocessable()->assertJsonPath('errors.name.0', 'This programme offers a reward of that name already.');

        // Listed by the points they take, the fewest first.
        $this->assertSame(['Coffee with Us', 'Five Off', 'Ten Off', 'Free Chair'], $this->getJson($rewards)->assertOk()->json('data.*.name'));

        $this->putJson("/api/v1/loyalty/rewards/{$ten}", $this->reward(['points' => 600, 'valid_days' => 14]))->assertOk()
            ->assertJsonPath('message', 'Reward saved.')
            ->assertJsonPath('data.points', 600)
            ->assertJsonPath('data.max_discount', null);
        $this->deleteJson("/api/v1/loyalty/rewards/{$five}")->assertOk()->assertJsonPath('message', 'Reward deleted.');

        // Once redeemed, kept: made inactive, not deleted.
        $this->redeem($ten)->assertCreated();
        $this->deleteJson("/api/v1/loyalty/rewards/{$ten}")->assertUnprocessable()
            ->assertJsonPath('errors.reward.0', 'Members redeemed Ten Off: make it inactive instead, and its history is kept.');
        $this->getJson($rewards)->assertJsonPath('data.1.name', 'Ten Off')->assertJsonPath('data.1.redeemed', 1);
    }

    public function test_a_reward_redeemed_spends_the_points_for_a_code_of_the_members_own_used_once(): void
    {
        $ten    = $this->addReward(['max_discount' => 20, 'valid_days' => 30]);
        $coffee = $this->addReward(['name' => 'Coffee with Us', 'points' => 300, 'kind' => 'benefit']);

        $redeemed = $this->redeem($ten)->assertCreated()
            ->assertJsonPath('message', 'Reward redeemed.')
            ->assertJsonPath('data.reward', ['id' => $ten, 'name' => 'Ten Off', 'kind' => 'percentage'])
            ->assertJsonPath('data.points', 500)
            ->assertJsonPath('data.status', 'issued')
            ->assertJsonPath('data.code.ends_on', '2026-12-19')
            ->assertJsonPath('data.code.used', false)
            ->assertJsonPath('data.by', 'Nadia Karim');
        $code = $redeemed->json('data.code.code');
        $this->assertMatchesRegularExpression('/^RW-[A-HJ-NP-Z2-9]{8}$/', $code);

        // Their points spent - a Redeemed entry - for a code of Uddin Traders' own: used once, in Sales, for 30 days.
        $this->assertSame(500, $this->available());
        $entry = $this->getJson(self::MEMBERS."/{$this->member}/entries")->json('data.0');
        $this->assertSame(['redeemed', -500, 'Redeemed for reward Ten Off'], [$entry['type'], $entry['points'], $entry['reason']]);
        $coupon = LoyaltyCoupon::where('code', $code)->sole();
        $this->assertSame(
            [$this->customer->id, false, 1, 1, ['sales'], 'percentage', '10.00', '20.00', true, 'active', '2026-11-20', '2026-12-19'],
            [$coupon->contact_id, $coupon->all_customers, $coupon->usage_limit, $coupon->per_customer_limit, $coupon->channels, $coupon->discount_type, (string) $coupon->discount_value, (string) $coupon->max_discount, $coupon->all_items, $coupon->status, $coupon->starts_on->toDateString(), $coupon->ends_on->toDateString()],
        );
        // Kept off the coupons' list; its page names its customer.
        $this->getJson('/api/v1/loyalty/coupons')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/loyalty/coupons/{$coupon->id}")->assertOk()->assertJsonPath('data.customer', ['id' => $this->customer->id, 'name' => 'Uddin Traders']);

        // Taken on Uddin Traders' sale: 10% of 295.00 is 29.50, 20.00 at most. Another customer's sale cannot take it.
        $this->calculate($code)->assertOk()->assertJsonPath('data.coupon', ['code' => $code, 'amount' => '20.00']);
        $other = $this->business->contacts()->create(['contact_type' => 'business', 'role' => 'customer', 'name' => 'Karim Stores', 'billing_city' => 'Dhaka', 'billing_country' => 'BD', 'customer_payment_terms' => 30]);
        $this->calculate($code, ['contact_id' => $other->id])->assertJsonPath('data.coupon_refused', 'This coupon is not for this customer.');

        // Used once: issued on an invoice, it is taken no more.
        $this->issuedInvoice(['document_date' => self::DAY, 'coupon_code' => $code]);
        $this->calculate($code)->assertJsonPath('data.coupon_refused', 'This coupon has been used as many times as it may be.');
        $this->getJson(self::MEMBERS."/{$this->member}/rewards")->assertOk()
            ->assertJsonPath('data.0.code.used', true)
            ->assertJsonStructure(['data', 'pagination']);

        // A benefit: given by hand, no code.
        $this->redeem($coffee)->assertCreated()->assertJsonPath('data.status', 'given')->assertJsonPath('data.code', null);
        $this->assertSame(200, $this->available());

        // Refused saying why - spending nothing: more than they have; a reward not offered now; a member suspended.
        $chair = $this->addReward(['name' => 'Free Chair', 'points' => 2000, 'kind' => 'free_item', 'item_id' => $this->chair->id]);
        $this->redeem($chair)->assertUnprocessable()->assertJsonPath('errors.reward_id.0', 'Uddin Traders has 200 Stars available: Free Chair takes 2,000.');
        $this->putJson("/api/v1/loyalty/rewards/{$coffee}", $this->reward(['name' => 'Coffee with Us', 'points' => 100, 'kind' => 'benefit', 'status' => 'inactive']))->assertOk();
        $this->redeem($coffee)->assertUnprocessable()->assertJsonPath('errors.reward_id.0', 'Coffee with Us is not offered now: make it active first.');
        $this->postJson(self::MEMBERS."/{$this->member}/suspend", ['reason' => 'Checking their account.'])->assertOk();
        $this->redeem($ten)->assertUnprocessable()->assertJsonPath('errors.reward_id.0', 'This membership is suspended: reactivate it first.');
        $this->assertSame(200, $this->available());
        $this->assertSame(1, LoyaltyCoupon::count());
    }

    public function test_a_free_item_coupon_takes_off_the_cheapest_one_it_is_for(): void
    {
        // Made by hand: the chairs' 270.00 is two at 135.00 - one of them free.
        $this->postJson('/api/v1/loyalty/coupons', [
            'name' => 'Free Chair', 'code' => 'CHAIR-FREE', 'discount_type' => 'free_item', 'channels' => ['sales'],
            'all_customers' => true, 'all_items' => false, 'items' => [['item_id' => $this->chair->id]], 'status' => 'active',
        ])->assertCreated()->assertJsonPath('data.discount_type', 'free_item')->assertJsonPath('data.discount_value', null);
        $this->calculate('chair-free')->assertOk()->assertJsonPath('data.coupon', ['code' => 'CHAIR-FREE', 'amount' => '135.00']);
        // A sale without one: refused.
        $this->calculate('chair-free', ['lines' => [['name' => 'Delivery', 'quantity' => '1', 'unit_price' => '25.00']]])
            ->assertJsonPath('data.coupon_refused', 'This coupon is for items this sale does not have.');
        // A free item is one of those it is for.
        $this->postJson('/api/v1/loyalty/coupons', [
            'name' => 'Free Anything', 'code' => 'ANY-FREE', 'discount_type' => 'free_item', 'channels' => ['sales'], 'all_customers' => true, 'all_items' => true, 'status' => 'active',
        ])->assertUnprocessable()->assertJsonPath('errors.all_items.0', 'A free item is one of those it is for: choose its items, categories or brands.');

        // A reward's free item: its code for the chair alone.
        $this->postJson(self::MEMBERS."/{$this->member}/adjust", ['points' => 1000, 'reason' => 'Top up'])->assertSuccessful();
        $code = $this->redeem($this->addReward(['name' => 'Free Chair', 'points' => 2000, 'kind' => 'free_item', 'item_id' => $this->chair->id]))->assertCreated()->json('data.code.code');
        $this->calculate($code)->assertJsonPath('data.coupon.amount', '135.00');
        $coupon = LoyaltyCoupon::where('code', $code)->sole();
        $this->assertSame(['free_item', null, false, [$this->chair->id]], [$coupon->discount_type, $coupon->discount_value, $coupon->all_items, $coupon->items->pluck('item_id')->all()]);
        $this->assertSame(0, $this->available());
    }

    public function test_a_reward_cancelled_while_its_code_is_unused_gives_its_points_back(): void
    {
        $ten   = $this->addReward(['valid_days' => 30]);
        $first = $this->redeem($ten)->assertCreated()->json('data');
        $this->assertSame(500, $this->available());

        $this->cancel($first['id'])->assertOk()
            ->assertJsonPath('message', 'Reward cancelled: its points are given back.')
            ->assertJsonPath('data.status', 'cancelled');
        $this->assertSame(1000, $this->available());
        $back = $this->getJson(self::MEMBERS."/{$this->member}/entries")->json('data.0');
        $this->assertSame(['redeemed', 500, 'Given back: Ten Off cancelled'], [$back['type'], $back['points'], $back['reason']]);
        // Its code disabled.
        $this->calculate($first['code']['code'])->assertJsonPath('data.coupon_refused', 'This coupon is disabled.');
        $this->cancel($first['id'])->assertUnprocessable()->assertJsonPath('errors.redemption.0', 'It is cancelled already.');

        // Its code used on a sale: kept - until the sale is voided.
        $second  = $this->redeem($ten)->assertCreated()->json('data');
        $invoice = $this->issuedInvoice(['document_date' => self::DAY, 'coupon_code' => $second['code']['code']]);
        $this->cancel($second['id'])->assertUnprocessable()->assertJsonPath('errors.redemption.0', 'Its code was used on a sale: void the sale first, or keep it.');
        $this->assertSame(500, $this->available());
        $this->postJson("/api/v1/sales/invoices/{$invoice}/void", ['reason' => 'Entered twice'])->assertOk();
        $this->cancel($second['id'])->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertSame(1000, $this->available());
        $this->cancel(999999)->assertNotFound();
    }

    private function reward(array $more = []): array
    {
        return ['name' => 'Ten Off', 'points' => 500, 'kind' => 'percentage', 'value' => 10, 'status' => 'active', ...$more];
    }

    private function addReward(array $more = []): int
    {
        return $this->postJson("/api/v1/loyalty/programmes/{$this->programme}/rewards", $this->reward($more))->assertCreated()->json('data.id');
    }

    private function redeem(int $reward): TestResponse
    {
        return $this->postJson(self::MEMBERS."/{$this->member}/rewards", ['reward_id' => $reward]);
    }

    private function cancel(int $id): TestResponse
    {
        return $this->postJson(self::MEMBERS."/{$this->member}/rewards/{$id}/cancel");
    }

    /** Uddin Traders' Stars available. */
    private function available(): int
    {
        return $this->getJson(self::MEMBERS."/{$this->member}")->assertOk()->json('data.available_points');
    }

    private function calculation(array $more = []): array
    {
        $invoice = $this->invoice(['document_date' => self::DAY]);

        return ['lines' => $invoice['lines'], 'contact_id' => $invoice['contact_id'], 'document_date' => $invoice['document_date'], ...$more];
    }

    private function calculate(string $code, array $more = []): TestResponse
    {
        return $this->postJson('/api/v1/sales/calculate', $this->calculation(['coupon_code' => $code, ...$more]));
    }
}
