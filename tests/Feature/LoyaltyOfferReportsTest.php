<?php

namespace Tests\Feature;

use App\Models\User\Contact;
use App\Models\User\LoyaltyCoupon;
use App\Models\User\LoyaltyCouponRedemption;
use App\Models\User\LoyaltyGiftCard;
use App\Models\User\LoyaltyGiftCardEntry;
use App\Models\User\LoyaltyMembership;
use App\Models\User\LoyaltyPointEntry;
use App\Models\User\LoyaltyReferral;
use App\Models\User\LoyaltyReferralCode;
use App\Models\User\LoyaltyReferralProgramme;
use App\Models\User\LoyaltyReward;
use App\Models\User\LoyaltyRewardRedemption;
use App\Models\User\User;
use App\Models\User\Workspace;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\OffersLoyalty;
use Tests\Concerns\SignsInMembers;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 21 Phase J3b: Loyalty's reports on its coupons, rewards, gift cards and
 * referrals (21.35) - Coupon Usage, Reward Redemption, Gift Card Balances and
 * Referral Performance - in November 2026, at Dhaka and at North. Today is
 * 20 November.
 */
class LoyaltyOfferReportsTest extends TestCase
{
    use OffersLoyalty;
    use RefreshDatabase;
    use SignsInMembers;
    use SignsIntoBusinesses;

    private const NOVEMBER = ['date_from' => '2026-11-01', 'date_to' => '2026-11-30'];

    private User $user;

    private Workspace $business;

    private int $dhaka;

    private int $north;

    private int $club;

    private int $northern;

    /** @var array<string, Contact> */
    private array $people;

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
        $this->postJson('/api/v1/apps/loyalty/activate')->assertOk();

        [$this->dhaka, $this->north]  = array_map(fn (string $name) => $this->business->locations()->create(['user_id' => $this->user->id, 'name' => $name, 'code' => strtoupper(substr($name, 0, 3))])->id, ['Dhaka', 'North']);
        [$this->club, $this->northern] = [$this->programme('Rewards Club'), $this->programme('North Club', ['all_locations' => false, 'location_ids' => [$this->north]])];
        $this->people                 = collect(['Amina', 'Belal', 'Chitra', 'Dalia'])->mapWithKeys(fn (string $name) => [$name => $this->business->contacts()->create(['name' => $name, 'contact_type' => 'individual'])])->all();
    }

    private function programme(string $name, array $more = []): int
    {
        $id = $this->postJson('/api/v1/loyalty/programmes', ['name' => $name, 'points_name' => 'Points', 'earn_points' => 1, 'earn_per' => 10, 'starts_on' => '2026-09-01', ...$more])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/loyalty/programmes/{$id}/activate")->assertOk();

        return $id;
    }

    /** An invoice of $net before tax at $location, $credited of it credited since: its id. */
    private function invoice(string $who, int $location, string $net, ?string $credited = null, string $status = 'issued'): int
    {
        $make = fn (array $fields) => $this->business->salesDocuments()->create([
            'contact_id' => $this->people[$who]->id, 'location_id' => $location, 'document_date' => '2026-11-10', 'currency' => 'USD', 'status' => 'issued', ...$fields,
        ]);
        $invoice = $make(['type' => 'invoice']);
        $invoice->forceFill(['base_net_total' => $net, 'status' => $status])->save();

        if ($credited !== null) {
            $make(['type' => 'credit_note'])->forceFill(['source_id' => $invoice->id, 'base_net_total' => $credited])->save();
        }

        return $invoice->id;
    }

    /** An online order at $location, not invoiced yet: its id. */
    private function order(string $who, int $location): int
    {
        $shop = $this->business->storefronts()->firstOrCreate(['code' => 'main-shop'], ['name' => 'Shop', 'default_language' => 'en', 'languages' => ['en'], 'currency' => 'USD', 'currencies' => ['USD'], 'countries' => ['BD'], 'location_id' => $location]);

        $number = 'ORD-0000'.(DB::table('ecommerce_orders')->count() + 1);

        return DB::table('ecommerce_orders')->insertGetId([
            'workspace_id' => $this->business->id, 'storefront_id' => $shop->id, 'location_id' => $location, 'number' => $number, 'contact_id' => $this->people[$who]->id,
            'currency'     => 'USD', 'price_tax_mode' => 'exclusive', 'tax_rounding' => 'line', 'customer' => '{}', 'customer_email' => 'amina@example.test', 'billing_address' => '{}', 'delivery' => 'none',
            'payment_snapshot' => '{}', 'consents' => '{}', 'access_token_hash' => hash('sha256', $number), 'placed_at' => now(),
        ]);
    }

    /** A coupon $name with $code - $who's own, when told. */
    private function coupon(string $name, string $code, ?string $who = null): LoyaltyCoupon
    {
        return LoyaltyCoupon::query()->create([
            'workspace_id' => $this->business->id, 'name' => $name, 'code' => $code, 'discount_type' => 'amount', 'discount_value' => '5.00', 'channels' => ['sales', 'pos', 'store'],
            'status'       => 'active', 'contact_id' => $who ? $this->people[$who]->id : null, 'all_customers' => $who === null,
        ]);
    }

    /** $coupon taken by $who at $moment (UTC) in $channel, $off taken off a sale - none for a draft's - released since, when told. */
    private function takes(LoyaltyCoupon $coupon, string $who, ?string $moment, string $channel, string $off, array $sale, bool $released = false): void
    {
        LoyaltyCouponRedemption::query()->create([
            'workspace_id' => $this->business->id, 'coupon_id' => $coupon->id, 'code' => $coupon->code, 'channel' => $channel, 'contact_id' => $this->people[$who]->id, 'amount' => $off, 'currency' => 'USD',
            'base_amount'  => $moment ? $off : null, 'redeemed_at' => $moment, 'released_at' => $released ? now() : null, ...$sale,
        ]);
    }

    private function member(string $who, int $programme): LoyaltyMembership
    {
        static $number = 0;

        return LoyaltyMembership::query()->create([
            'workspace_id' => $this->business->id, 'programme_id' => $programme, 'contact_id' => $this->people[$who]->id, 'number' => 'LM-'.str_pad((string) ++$number, 5, '0', STR_PAD_LEFT), 'joined_on' => '2026-10-01',
        ]);
    }

    /** $member's reward $reward redeemed at $moment (UTC), as $status, with $coupon its code. */
    private function redeems(LoyaltyMembership $member, LoyaltyReward $reward, string $moment, string $status, ?LoyaltyCoupon $coupon = null): void
    {
        LoyaltyRewardRedemption::query()->forceCreate([
            'workspace_id' => $this->business->id, 'reward_id' => $reward->id, 'membership_id' => $member->id, 'coupon_id' => $coupon?->id, 'points' => $reward->points, 'status' => $status, 'created_at' => $moment,
        ]);
    }

    /** Autumn Sale and North Five, Amina's code for a reward, and the rewards redeemed. */
    private function offers(): void
    {
        [$autumn, $five] = [$this->coupon('Autumn Sale', 'SAVE10'), $this->coupon('North Five', 'NORTH5')];
        [$hers, $spare, $his] = [$this->coupon('Ten Off', 'RW-1', 'Amina'), $this->coupon('Five Off', 'RW-2', 'Amina'), $this->coupon('Five Off', 'RW-3', 'Belal')];

        $this->takes($autumn, 'Amina', '2026-11-02 06:00:00', 'sales', '10.00', ['sales_document_id' => $this->invoice('Amina', $this->dhaka, '100.00', '20.00')]);
        $this->takes($autumn, 'Belal', '2026-11-03 06:00:00', 'pos', '5.00', ['sales_document_id' => $this->invoice('Belal', $this->north, '50.00')]);
        // Half past midnight on the tenth in Dhaka: an online order not invoiced yet.
        $this->takes($autumn, 'Belal', '2026-11-09 18:30:00', 'store', '4.00', ['ecommerce_order_id' => $this->order('Belal', $this->dhaka)]);
        $this->takes($autumn, 'Dalia', '2026-11-05 06:00:00', 'sales', '9.99', ['sales_document_id' => $this->invoice('Dalia', $this->dhaka, '99.99', null, 'void')], true);
        $this->takes($five, 'Chitra', '2026-11-12 06:00:00', 'sales', '5.00', ['sales_document_id' => $this->invoice('Chitra', $this->north, '30.00')]);
        $this->takes($hers, 'Amina', '2026-11-15 06:00:00', 'sales', '8.00', ['sales_document_id' => $this->invoice('Amina', $this->dhaka, '80.00')]);
        // Neither a draft's nor October's.
        $this->takes($autumn, 'Dalia', null, 'sales', '3.00', ['sales_document_id' => $this->invoice('Dalia', $this->dhaka, '33.00', null, 'draft')]);
        $this->takes($autumn, 'Dalia', '2026-10-31 17:59:00', 'sales', '7.00', ['sales_document_id' => $this->invoice('Dalia', $this->dhaka, '70.00')]);

        $reward = fn (int $programme, string $name, int $points, string $kind) => LoyaltyReward::query()->create(['workspace_id' => $this->business->id, 'programme_id' => $programme, 'name' => $name, 'points' => $points, 'kind' => $kind, 'status' => 'active']);
        [$ten, $off, $coffee] = [$reward($this->club, 'Ten Off', 100, 'percentage'), $reward($this->club, 'Five Off', 50, 'amount'), $reward($this->northern, 'Free Coffee', 30, 'benefit')];
        [$amina, $belal, $chitra] = [$this->member('Amina', $this->club), $this->member('Belal', $this->club), $this->member('Chitra', $this->northern)];

        $this->redeems($amina, $ten, '2026-11-14 06:00:00', 'issued', $hers);
        $this->redeems($amina, $off, '2026-11-09 18:30:00', 'issued', $spare);
        $this->redeems($belal, $off, '2026-11-16 06:00:00', 'cancelled', $his);
        $this->redeems($chitra, $coffee, '2026-11-17 06:00:00', 'given');
        $this->redeems($chitra, $coffee, '2026-10-17 06:00:00', 'given');
    }

    /** A gift card $number of $value, issued on $day, with $more and its $entries after the first: [type, amount, day]. */
    private function card(string $number, string $value, string $day, array $more = [], array $entries = []): int
    {
        $card = LoyaltyGiftCard::query()->create([
            'workspace_id' => $this->business->id, 'number' => $number, 'code' => $number, 'code_hash' => hash('sha256', $number), 'last4' => substr($number, -4), 'currency' => 'USD', 'initial_value' => $value,
            'balance'      => $value, 'status' => 'active', 'issued_on' => $day, 'source' => 'api', ...$more,
        ]);

        foreach ([['issued', $value, $day], ...$entries] as [$type, $amount, $on]) {
            LoyaltyGiftCardEntry::query()->create(['workspace_id' => $this->business->id, 'gift_card_id' => $card->id, 'type' => $type, 'amount' => $amount, 'balance_after' => '0.00', 'source' => 'api', 'occurred_on' => $on]);
        }

        return $card->id;
    }

    /** Five gift cards, one of each standing: their ids. */
    private function cards(): array
    {
        return [
            $this->card('GC-0001', '100.00', '2026-10-01', ['expires_on' => '2027-01-31', 'contact_id' => $this->people['Amina']->id], [['redeemed', '-30.10', '2026-11-05'], ['restored', '10.10', '2026-11-06'], ['adjusted', '5.00', '2026-11-07']]),
            $this->card('GC-0002', '50.00', '2026-11-02', [], [['redeemed', '-20.10', '2026-11-03'], ['redeemed', '-29.90', '2026-11-20']]),
            $this->card('GC-0003', '20.00', '2026-09-01', ['expires_on' => '2026-10-31']),
            $this->card('GC-0004', '40.00', '2026-11-10', ['status' => 'disabled'], [['credited', '-40.00', '2026-11-12']]),
            $this->card('GC-0005', '25.00', '2026-11-18', ['status' => 'inactive']),
        ];
    }

    /** Four referrals of November, in two programmes, by two referrers, and one of October that qualified in November: the ids of the programmes and of the referrers' codes. */
    private function referrals(): array
    {
        [$friends, $family] = array_map(fn (string $name) => LoyaltyReferralProgramme::query()->create(['workspace_id' => $this->business->id, 'name' => $name, 'status' => 'active'])->id, ['Friends', 'Family']);
        [$amina, $belal]    = array_map(fn (string $who) => LoyaltyReferralCode::query()->create(['workspace_id' => $this->business->id, 'contact_id' => $this->people[$who]->id, 'code' => strtoupper($who).'1'])->id, ['Amina', 'Belal']);
        $refers             = fn (int $programme, int $code, string $moment, string $channel, string $status, array $more) => LoyaltyReferral::query()->forceCreate([
            'workspace_id'  => $this->business->id, 'referral_programme_id' => $programme, 'referral_code_id' => $code, 'code' => 'AS-GIVEN', 'referrer_contact_id' => $this->people[$code === $amina ? 'Amina' : 'Belal']->id,
            'channel'       => $channel, 'status' => $status, 'created_at' => $moment, ...$more,
        ]);
        $dalia  = $this->member('Dalia', $this->club);
        $points = LoyaltyPointEntry::query()->create([
            'workspace_id' => $this->business->id, 'membership_id' => $dalia->id, 'programme_id' => $this->club, 'contact_id' => $dalia->contact_id, 'type' => 'adjustment', 'points' => 50, 'pending' => 0,
            'balance'      => 50, 'pending_balance' => 0, 'occurred_on' => '2026-11-16', 'source' => 'referral',
        ]);

        $refers($friends, $amina, '2026-11-02 06:00:00', 'sales', 'rewarded', [
            'sales_document_id'  => $this->invoice('Dalia', $this->dhaka, '100.00', '20.00'), 'qualified_at' => '2026-11-16 06:00:00', 'rewarded_at' => '2026-11-16 06:00:00',
            'referrer_coupon_id' => $this->coupon('Friend Reward', 'FR-1', 'Amina')->id, 'referred_entry_id' => $points->id,
        ]);
        $refers($friends, $amina, '2026-11-12 06:00:00', 'pos', 'pending', ['sales_document_id' => $this->invoice('Chitra', $this->north, '50.00')]);
        $refers($friends, $belal, '2026-11-05 06:00:00', 'sales', 'disqualified', ['sales_document_id' => $this->invoice('Chitra', $this->dhaka, '70.00')]);
        $refers($family, $belal, '2026-11-09 18:30:00', 'store', 'qualified', [
            'sales_document_id' => $this->invoice('Chitra', $this->dhaka, '40.00'), 'ecommerce_order_id' => $this->order('Chitra', $this->dhaka), 'qualified_at' => '2026-11-19 06:00:00',
        ]);
        $refers($family, $belal, '2026-10-20 06:00:00', 'sales', 'rewarded', ['sales_document_id' => $this->invoice('Chitra', $this->dhaka, '10.00'), 'qualified_at' => '2026-11-03 06:00:00']);

        return [$friends, $family, $amina, $belal];
    }

    private function report(string $key, array $filters = []): TestResponse
    {
        return $this->getJson("/api/v1/reports/loyalty-{$key}?".http_build_query([...self::NOVEMBER, ...$filters]));
    }

    private function table(string $key, array $filters = []): array
    {
        return $this->report($key, $filters)->assertOk()->json('data');
    }

    /** $table's rows, each its cells in the columns' order. */
    private function rows(array $table): array
    {
        return array_map(fn (array $row) => $this->values($table, $row), $table['rows']);
    }

    private function totals(array $table): array
    {
        return $this->values($table, $table['totals']);
    }

    private function values(array $table, array $row): array
    {
        $keys = array_column($table['columns'], 'key');

        return array_values(Arr::only([...array_fill_keys($keys, null), ...$row], $keys));
    }

    private function headline(array $table): array
    {
        return array_column($table['summary'], 'value', 'label');
    }

    /** The row of $table, by day, that $day begins. */
    private function onDay(array $table, string $day): array
    {
        return array_slice(collect($this->rows($table))->first(fn (array $row) => str_starts_with($row[0], $day)), 1);
    }

    public function test_coupon_usage_counts_the_sales_that_took_each_coupon(): void
    {
        $this->offers();

        $table = $this->table('coupon-usage');
        $this->assertSame([
            // Two of its three sales are invoiced: 80.00 left of one, 50.00 of the other.
            ['Autumn Sale', 'SAVE10', 3, '60.0', 2, 1, '19.00', '130.00', '65.00'],
            ['Codes Given for Rewards', '', 1, '20.0', 1, 0, '8.00', '80.00', '80.00'],
            ['North Five', 'NORTH5', 1, '20.0', 1, 0, '5.00', '30.00', '30.00'],
        ], $this->rows($table));
        // Belal and Amina used two each: three customers.
        $this->assertSame(['Total', null, 5, '100.0', 3, 1, '32.00', '240.00', '60.00'], $this->totals($table));
        $this->assertSame(['Uses' => '5', 'Customers' => '3', 'Discount Given' => '32.00', 'Sales' => '240.00'], $this->headline($table));
        $this->assertSame('/loyalty/coupons/'.LoyaltyCoupon::query()->where('code', 'SAVE10')->value('id'), $table['rows'][0]['link']);
        $this->assertNull($table['rows'][1]['link']);

        $this->assertSame([
            ['Sales Invoices', 3, '60.0', 2, 1, '23.00', '190.00', '63.33'], ['Online Store', 1, '20.0', 1, 0, '4.00', '0.00', null], ['Point of Sale', 1, '20.0', 1, 0, '5.00', '50.00', '50.00'],
        ], $this->rows($this->table('coupon-usage', ['group_by' => 'channel'])));

        $table = $this->table('coupon-usage', ['group_by' => 'day']);
        $this->assertCount(30, $table['rows']);
        $this->assertSame([[1, 0, '10.00', '80.00', '80.00'], [0, 1, '0.00', '0.00', null], [0, 0, '0.00', '0.00', null], [1, 0, '4.00', '0.00', null]], array_map(fn (string $day) => $this->onDay($table, $day), ['02 Nov', '05 Nov', '09 Nov', '10 Nov']));
        $this->assertSame(['Total', 5, 1, '32.00', '240.00', '60.00'], $this->totals($table));
        $this->assertSame(['label' => 'group', 'value' => 'uses'], $table['chart']);

        // At North: the till's and Chitra's. An online order is at its own location until it is invoiced.
        $this->assertSame([['Autumn Sale', 1], ['North Five', 1]], array_map(fn (array $row) => [$row['group'], $row['uses']], $this->table('coupon-usage', ['location_id' => $this->north])['rows']));
        $this->assertSame([2, 1], array_column($this->table('coupon-usage', ['location_id' => $this->dhaka])['rows'], 'uses'));

        // None in December.
        $table = $this->table('coupon-usage', ['date_from' => '2026-12-01', 'date_to' => '2026-12-31']);
        $this->assertSame([[], [], '0'], [$table['rows'], $table['totals'], $this->headline($table)['Customers']]);
    }

    public function test_reward_redemption_tells_what_became_of_each_reward(): void
    {
        $this->offers();

        $table = $this->table('reward-redemption');
        $this->assertSame([
            ['Five Off', 'Rewards Club', 'Amount Off', 2, '50.0', 2, 100, 1, 0, 1, '0.00'],
            ['Free Coffee', 'North Club', 'Another Benefit', 1, '25.0', 1, 30, 0, 0, 0, '0.00'],
            ['Ten Off', 'Rewards Club', 'Percentage Off', 1, '25.0', 1, 100, 0, 1, 0, '8.00'],
        ], $this->rows($table));
        // Amina redeemed two: three members.
        $this->assertSame(['Total', null, null, 4, '100.0', 3, 230, 1, 1, 1, '8.00'], $this->totals($table));
        $this->assertSame(['Rewards Redeemed' => '4', 'Points' => '230', 'Codes Not Used' => '1', 'Taken Off Sales' => '8.00'], $this->headline($table));
        $this->assertSame("/loyalty/programmes/{$this->club}", $table['rows'][0]['link']);

        $this->assertSame([['Rewards Club', 3, '75.0', 2, 200, 1, 1, 1, '8.00'], ['North Club', 1, '25.0', 1, 30, 0, 0, 0, '0.00']], $this->rows($this->table('reward-redemption', ['group_by' => 'programme'])));
        $this->assertSame([1, 50, 0, 0, 1, '0.00'], $this->onDay($this->table('reward-redemption', ['group_by' => 'day']), '10 Nov'));

        // At North: its own club's, and the club's for every location. Of one programme alone.
        $this->assertCount(3, $this->table('reward-redemption', ['location_id' => $this->north])['rows']);
        $this->assertCount(2, $this->table('reward-redemption', ['location_id' => $this->dhaka])['rows']);
        $table = $this->table('reward-redemption', ['programme_id' => $this->northern]);
        $this->assertSame([['Free Coffee', 1]], array_map(fn (array $row) => [$row['group'], $row['redeemed']], $table['rows']));
        $this->assertStringEndsWith(' · North Club', $table['period']);
    }

    public function test_gift_card_balances_as_they_stood_on_a_day(): void
    {
        [$first, , $past, , $new] = $this->cards();

        $table = $this->table('gift-card-balances');
        $this->assertSame([
            ['Active', 1, '100.00', '5.00', '0.00', '20.00', '85.00'],
            ['Inactive', 1, '25.00', '0.00', '0.00', '0.00', '25.00'],
            ['Used', 1, '50.00', '0.00', '0.00', '50.00', '0.00'],
            ['Expired', 1, '20.00', '0.00', '0.00', '0.00', '20.00'],
            ['Disabled', 1, '40.00', '0.00', '40.00', '0.00', '0.00'],
        ], $this->rows($table));
        $this->assertSame(['Total', 5, '235.00', '5.00', '40.00', '70.00', '130.00'], $this->totals($table));
        $this->assertSame(['Balance' => '130.00', 'Can Be Spent' => '85.00', 'Cards with a Balance' => '3'], $this->headline($table));
        $this->assertSame(['As of 20 Nov 2026', 'USD'], [$table['period'], $table['columns'][2]['currency']]);

        $table = $this->table('gift-card-balances', ['group_by' => 'card']);
        $this->assertSame([
            ['GC-0001', 'Amina', 'Active', '2026-10-01', '2027-01-31', '100.00', '20.00', '85.00'],
            ['GC-0005', null, 'Inactive', '2026-11-18', null, '25.00', '0.00', '25.00'],
            ['GC-0003', null, 'Expired', '2026-09-01', '2026-10-31', '20.00', '0.00', '20.00'],
        ], $this->rows($table));
        $this->assertSame(["/loyalty/gift-cards/{$first}", "/loyalty/gift-cards/{$new}", "/loyalty/gift-cards/{$past}"], array_column($table['rows'], 'link'));
        $this->assertSame(['Total', null, null, null, null, '145.00', '20.00', '130.00'], $this->totals($table));

        $this->assertSame([['Oct 2026', 1, '20.00'], ['Jan 2027', 1, '85.00'], ['Never', 1, '25.00']], $this->rows($this->table('gift-card-balances', ['group_by' => 'expiry'])));

        // On its last day a card still stands; nothing was spent by then, and three were not issued.
        $table = $this->table('gift-card-balances', ['as_of' => '2026-10-31']);
        $this->assertSame([['Active', 2, '120.00', '0.00', '0.00', '0.00', '120.00']], $this->rows($table));
        // On 5 November two are partly spent.
        $this->assertSame(['119.80', '99.80'], array_slice(array_values($this->headline($this->table('gift-card-balances', ['as_of' => '2026-11-05']))), 0, 2));

        // Of two currencies: each row in its own, told, and no total of the two.
        $this->card('GC-0006', '60.00', '2026-11-19', ['currency' => 'EUR']);
        $table = $this->table('gift-card-balances');
        $this->assertSame([['Active', 'EUR', 1, '60.00', '0.00', '0.00', '0.00', '60.00'], ['Active', 'USD', 1, '100.00', '5.00', '0.00', '20.00', '85.00']], array_slice($this->rows($table), 0, 2));
        $this->assertSame([[], null, ['EUR', 'USD']], [$table['totals'], $table['columns'][3]['currency'], array_values(array_unique(array_column($table['rows'], 'currency')))]);
        $this->assertSame(['Balance in EUR' => '60.00', 'Can Be Spent in EUR' => '60.00', 'Balance in USD' => '130.00', 'Can Be Spent in USD' => '85.00', 'Cards with a Balance' => '4'], $this->headline($table));
    }

    public function test_referral_performance_follows_the_referrals_made_in_a_period(): void
    {
        [$friends, $family, $amina, $belal] = $this->referrals();

        $table = $this->table('referral-performance');
        $this->assertSame([['Friends', 3, 1, 0, 1, 1, '33.3', '130.00', 1, 50], ['Family', 1, 0, 1, 0, 0, '100.0', '40.00', 0, 0]], $this->rows($table));
        $this->assertSame(['Total', 4, 1, 1, 1, 1, '50.0', '170.00', 1, 50], $this->totals($table));
        // October's qualified in November too, as the Overview counts it.
        $this->assertSame(['Referrals' => '4', 'Conversion Rate' => '50.0', 'Qualified in the Period' => '3', 'Sales' => '170.00'], $this->headline($table));
        $this->assertSame(3, $this->getJson('/api/v1/loyalty/overview?range=custom&date_from=2026-11-01&date_to=2026-11-30')->assertOk()->json('data.loyalty.referrals'));
        $this->assertSame(["/loyalty/referrals/programmes/{$friends}", "/loyalty/referrals/programmes/{$family}"], array_column($table['rows'], 'link'));

        $table = $this->table('referral-performance', ['group_by' => 'referrer']);
        $this->assertSame([['Amina', 'AMINA1', 2, '130.00'], ['Belal', 'BELAL1', 2, '40.00']], array_map(fn (array $row) => [$row['group'], $row['code'], $row['referrals'], $row['worth']], $table['rows']));
        $this->assertSame(["/loyalty/referrals/referrers/{$amina}", "/loyalty/referrals/referrers/{$belal}"], array_column($table['rows'], 'link'));

        $this->assertSame([['Sales Invoices', 2], ['Online Store', 1], ['Point of Sale', 1]], array_map(fn (array $row) => [$row['group'], $row['referrals']], $this->table('referral-performance', ['group_by' => 'channel'])['rows']));
        $this->assertSame([1, 0, 1, 0, 0, '100.0', '40.00', 0, 0], $this->onDay($this->table('referral-performance', ['group_by' => 'day']), '10 Nov'));

        $table = $this->table('referral-performance', ['location_id' => $this->north]);
        $this->assertSame([[['Friends', 1]], '0'], [array_map(fn (array $row) => [$row['group'], $row['referrals']], $table['rows']), $this->headline($table)['Qualified in the Period']]);

        // Without a referral there is no rate.
        $this->assertSame(['Referrals', 'Qualified in the Period', 'Sales'], array_keys($this->headline($this->table('referral-performance', ['date_from' => '2026-09-01', 'date_to' => '2026-09-30']))));
    }

    public function test_who_sees_them_and_what_they_leave_out(): void
    {
        $this->offers();
        $this->cards();
        $this->referrals();

        $this->report('coupon-usage', ['group_by' => 'day', 'date_from' => '2025-01-01'])->assertUnprocessable()->assertJsonValidationErrors('group_by');

        // At North alone, without Sales' values: no amounts but what is on the gift cards, which their own page tells too.
        $this->asMember(['loyalty.reports.view'], [$this->north]);
        $columns = fn (string $key) => array_column($this->table($key)['columns'], 'key');
        $this->assertSame(['group', 'code', 'uses', 'share', 'customers', 'voided'], $columns('coupon-usage'));
        $this->assertSame(['group', 'programme', 'kind', 'redeemed', 'share', 'members', 'points', 'cancelled', 'used', 'unused'], $columns('reward-redemption'));
        $this->assertSame(['group', 'referrals', 'pending', 'qualified', 'rewarded', 'disqualified', 'rate', 'codes', 'points'], $columns('referral-performance'));
        $this->assertStringNotContainsString('130.00', $this->report('referral-performance')->getContent());
        $this->assertSame([2, 1, '130.00'], [
            array_sum(array_column($this->table('coupon-usage')['rows'], 'uses')), $this->table('referral-performance')['totals']['referrals'], $this->table('gift-card-balances')['totals']['balance'],
        ]);

        $this->asMember(['reports.view', 'loyalty.loyalty.view']);
        $this->report('coupon-usage')->assertNotFound();
        $this->report('gift-card-balances')->assertNotFound();
    }
}
