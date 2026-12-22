<?php

namespace Tests\Feature;

use App\Models\Frontend\Application;
use App\Models\User\LoyaltyMembership;
use App\Models\User\LoyaltyPointEntry;
use App\Models\User\LoyaltyPointLot;
use App\Models\User\LoyaltyTier;
use App\Models\User\LoyaltyTierChange;
use App\Models\User\User;
use App\Models\User\Workspace;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\MakesSalesDocuments;
use Tests\Concerns\OffersLoyalty;
use Tests\Concerns\SignsInMembers;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 21 Phase J3a: Loyalty's reports on its members and points (21.35) -
 * Loyalty Membership, Points Earned, Points Redeemed, Points Expired,
 * Outstanding Loyalty Points and Loyalty Tier Performance.
 *
 * November 2026 in two programmes: Rewards Club, for every location, 100
 * points for 5.00, with the tiers Silver and Gold; and North Club, at North
 * alone, whose points are not redeemed on sales. Today is 20 November.
 */
class LoyaltyReportsTest extends TestCase
{
    use MakesSalesDocuments;
    use OffersLoyalty;
    use RefreshDatabase;
    use SignsInMembers;
    use SignsIntoBusinesses;

    private const NOVEMBER = ['date_from' => '2026-11-01', 'date_to' => '2026-11-30'];

    private const PROGRAMMES = '/api/v1/loyalty/programmes';

    private const MEMBERS = '/api/v1/loyalty/members';

    private User $user;

    private Workspace $business;

    private int $dhaka;

    private int $north;

    private int $club;

    private int $northern;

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
    }

    /** An active programme $name, a point for every 10 spent, with $more: its id. */
    private function programme(string $name, array $more = []): int
    {
        $id = $this->postJson(self::PROGRAMMES, ['name' => $name, 'points_name' => 'Points', 'earn_points' => 1, 'earn_per' => 10, 'starts_on' => '2026-09-01', ...$more])->assertCreated()->json('data.id');
        $this->postJson(self::PROGRAMMES."/{$id}/activate")->assertOk();

        return $id;
    }

    /** Customer $name in $programme since $day, with $more. */
    private function member(int $programme, string $name, string $day, array $more = []): LoyaltyMembership
    {
        static $number = 0;

        return LoyaltyMembership::query()->create([
            'workspace_id' => $this->business->id, 'programme_id' => $programme, 'contact_id' => $this->business->contacts()->create(['name' => $name, 'contact_type' => 'individual'])->id,
            'number'       => 'LM-'.str_pad((string) ++$number, 5, '0', STR_PAD_LEFT), 'joined_on' => $day, ...$more,
        ]);
    }

    /** An entry in $member's ledger on $day: of $type, $points to its available points and $pending to its pending ones, with $more. */
    private function moved(LoyaltyMembership $member, string $day, string $type, int $points, int $pending = 0, array $more = []): LoyaltyPointEntry
    {
        return LoyaltyPointEntry::query()->create([
            'workspace_id' => $this->business->id, 'membership_id' => $member->id, 'programme_id' => $member->programme_id, 'contact_id' => $member->contact_id,
            'type'         => $type, 'points' => $points, 'pending' => $pending, 'balance' => 0, 'pending_balance' => 0, 'occurred_on' => $day, 'source' => 'api', ...$more,
        ]);
    }

    /** $points of $member's left to spend, expiring on $day - never, for none. */
    private function left(LoyaltyMembership $member, int $points, ?string $day): void
    {
        $entry = $this->moved($member, '2026-08-01', LoyaltyPointEntry::EARNED, $points, 0, ['rule' => 'joining']);
        LoyaltyPointLot::query()->create(['membership_id' => $member->id, 'entry_id' => $entry->id, 'points' => $points, 'remaining' => $points, 'expires_on' => $day]);
    }

    /** $member from tier $from to $to on $day - none for no tier. */
    private function moves(LoyaltyMembership $member, ?int $from, ?int $to, string $day, string $direction = 'up'): void
    {
        LoyaltyTierChange::query()->create([
            'workspace_id' => $this->business->id, 'membership_id' => $member->id, 'programme_id' => $member->programme_id, 'contact_id' => $member->contact_id,
            'from_tier_id' => $from, 'to_tier_id' => $to, 'direction' => $direction, 'reason' => 'Reviewed', 'occurred_on' => $day, 'source' => 'scheduler',
        ]);
    }

    /** An invoice app $family made: its id, as an entry takes it. */
    private function sale(string $family): array
    {
        $app = Application::query()->firstWhere('family_key', $family) ?? Application::create([
            'app_key' => $family, 'name' => ucfirst($family), 'family_key' => $family, 'edition' => 'full', 'category_id' => Application::query()->value('category_id'), 'sort_order' => 90, 'is_active' => true, 'status' => 'available',
        ]);

        $invoice = $this->business->salesDocuments()->create(['type' => 'invoice', 'status' => 'issued', 'contact_id' => $this->business->contacts()->value('id'), 'location_id' => $this->dhaka, 'document_date' => '2026-11-10', 'currency' => 'USD']);
        $invoice->forceFill(['source_app_id' => $app->id])->save();

        return ['sales_document_id' => $invoice->id];
    }

    /** An online order not invoiced yet: its id, as an entry takes it. */
    private function order(int $contactId): array
    {
        $shop = $this->business->storefronts()->create(['name' => 'Shop', 'code' => 'main-shop', 'default_language' => 'en', 'languages' => ['en'], 'currency' => 'USD', 'currencies' => ['USD'], 'countries' => ['BD'], 'location_id' => $this->dhaka]);

        return ['ecommerce_order_id' => DB::table('ecommerce_orders')->insertGetId([
            'workspace_id' => $this->business->id, 'storefront_id' => $shop->id, 'number' => 'ORD-00001', 'contact_id' => $contactId, 'currency' => 'USD', 'price_tax_mode' => 'exclusive', 'tax_rounding' => 'line',
            'customer'     => '{}', 'customer_email' => 'amina@example.test', 'billing_address' => '{}', 'delivery' => 'none', 'payment_snapshot' => '{}', 'consents' => '{}', 'access_token_hash' => str_repeat('a', 64), 'placed_at' => now(),
        ])];
    }

    /** The two programmes and all that happened in them - see the class. */
    private function november(): void
    {
        [$this->dhaka, $this->north] = array_map(fn (string $name) => $this->business->locations()->create(['user_id' => $this->user->id, 'name' => $name, 'code' => strtoupper(substr($name, 0, 3))])->id, ['Dhaka', 'North']);
        $this->club     = $this->programme('Rewards Club', ['redeem_points' => 100, 'redeem_value' => 5, 'redeem_minimum' => 50, 'redeem_max_percent' => 50]);
        $this->northern = $this->programme('North Club', ['all_locations' => false, 'location_ids' => [$this->north]]);
        [$silver, $gold] = array_map(fn (string $name, int $level) => LoyaltyTier::query()->create([
            'workspace_id' => $this->business->id, 'programme_id' => $this->club, 'level' => $level, 'name' => $name, 'basis' => 'spending', 'threshold' => 250 * $level, 'period_months' => 12,
        ])->id, ['Silver', 'Gold'], [1, 2]);

        $amina  = $this->member($this->club, 'Amina', '2026-10-05', ['tier_id' => $gold, 'available_points' => 800, 'pending_points' => 90]);
        $belal  = $this->member($this->club, 'Belal', '2026-11-03', ['tier_id' => $silver, 'available_points' => 80, 'pending_points' => 28]);
        $chitra = $this->member($this->northern, 'Chitra', '2026-11-01', ['available_points' => 600]);
        $dalia  = $this->member($this->club, 'Dalia', '2026-11-02', ['status' => LoyaltyMembership::SUSPENDED, 'available_points' => 60, 'pending_points' => 12]);
        // Closed on 10 November in Dhaka, half an hour into the day; another before the month.
        $emon = $this->member($this->club, 'Emon', '2026-10-02', ['status' => LoyaltyMembership::CLOSED, 'closed_at' => '2026-11-09 18:30:00', 'tier_id' => $silver]);
        $this->member($this->club, 'Farid', '2026-09-15', ['status' => LoyaltyMembership::CLOSED, 'closed_at' => '2026-10-20 06:00:00']);

        foreach ([[$amina, 300, '2026-12-20'], [$amina, 400, '2027-01-31'], [$amina, 100, null], [$belal, 80, '2026-12-05'], [$chitra, 600, null], [$dalia, 60, '2026-12-21']] as [$member, $points, $day]) {
            $this->left($member, $points, $day);
        }

        // Amina: a sale of 295.00, its points made available and nine of them taken back; one at the till, corrected, 200 points off it and 50 of
        // those given back; 300 for a reward, 100 on an online order; birthday points; forty past their day.
        $sold = $this->sale('sales');
        $till = $this->sale('pos');
        $this->moved($amina, '2026-11-02', LoyaltyPointEntry::PENDING, 0, 29, [...$sold, 'value' => '295.00']);
        $this->moved($amina, '2026-11-05', LoyaltyPointEntry::ACTIVATED, 29, -29, $sold);
        $this->moved($amina, '2026-11-06', LoyaltyPointEntry::REVERSED, -9, 0, $sold);
        $this->moved($amina, '2026-11-10', LoyaltyPointEntry::PENDING, 0, 100, [...$till, 'value' => '1000.00']);
        $this->moved($amina, '2026-11-12', LoyaltyPointEntry::PENDING, 0, -10, [...$till, 'value' => '-100.00']);
        $this->moved($amina, '2026-11-12', LoyaltyPointEntry::REDEEMED, -200, 0, [...$till, 'value' => '10.00']);
        $this->moved($amina, '2026-11-14', LoyaltyPointEntry::REDEEMED, 50, 0, $till);
        $this->moved($amina, '2026-11-15', LoyaltyPointEntry::REDEEMED, -300);
        $this->moved($amina, '2026-11-16', LoyaltyPointEntry::REDEEMED, -100, 0, [...$this->order($amina->contact_id), 'value' => '5.00', 'source' => 'storefront']);
        $this->moved($amina, '2026-11-17', LoyaltyPointEntry::EARNED, 25, 0, ['rule' => 'birthday', 'source' => 'scheduler']);
        $this->moved($amina, '2026-11-18', LoyaltyPointEntry::EXPIRED, -40, 0, ['source' => 'scheduler']);
        // Belal: joining, an online sale, points by hand - and taken away - and a journey's. Chitra: joining, and a referral's. Dalia: a subscription's.
        $this->moved($belal, '2026-11-03', LoyaltyPointEntry::EARNED, 50, 0, ['rule' => 'joining']);
        $this->moved($belal, '2026-11-07', LoyaltyPointEntry::PENDING, 0, 28, [...$this->sale('ecommerce'), 'value' => '280.00']);
        $this->moved($belal, '2026-11-19', LoyaltyPointEntry::ADJUSTMENT, 25);
        $this->moved($belal, '2026-11-19', LoyaltyPointEntry::ADJUSTMENT, -5);
        $this->moved($belal, '2026-11-20', LoyaltyPointEntry::ADJUSTMENT, 10, 0, ['source' => 'journey']);
        $this->moved($chitra, '2026-11-01', LoyaltyPointEntry::EARNED, 500, 0, ['rule' => 'joining']);
        $this->moved($chitra, '2026-11-20', LoyaltyPointEntry::ADJUSTMENT, 100, 0, ['source' => 'referral']);
        $this->moved($dalia, '2026-11-09', LoyaltyPointEntry::PENDING, 0, 12, [...$this->sale('subscriptions'), 'value' => '120.00']);
        $this->moved($emon, '2026-11-10', LoyaltyPointEntry::EXPIRED, -15, -5);

        $this->moves($amina, null, $silver, '2026-10-10');
        $this->moves($amina, $silver, $gold, '2026-11-12');
        $this->moves($belal, null, $silver, '2026-11-07');
        $this->moves($emon, $gold, $silver, '2026-11-04', 'down');
    }

    private function report(string $key, array $filters = []): TestResponse
    {
        return $this->getJson("/api/v1/reports/loyalty-{$key}?".http_build_query([...self::NOVEMBER, ...$filters]));
    }

    private function table(string $key, array $filters = []): array
    {
        return $this->report($key, $filters)->assertOk()->json('data');
    }

    /** The values of $table's rows, its columns' alone, in their order. */
    private function rows(array $table): array
    {
        return array_map(fn (array $row) => $this->values($table, $row), $table['rows']);
    }

    /** The values of $table's totals. */
    private function totals(array $table): array
    {
        return $this->values($table, $table['totals']);
    }

    private function values(array $table, array $row): array
    {
        $keys = array_column($table['columns'], 'key');

        return array_values(Arr::only([...array_fill_keys($keys, null), ...$row], $keys));
    }

    /** $table's headline: each figure's label and value. */
    private function headline(array $table): array
    {
        return array_column($table['summary'], 'value', 'label');
    }

    public function test_membership_counts_who_joined_who_left_and_who_is_a_member(): void
    {
        $this->november();

        $table = $this->table('membership');
        $this->assertSame([['Rewards Club', 2, 1, 2, 1, 3, '75.0'], ['North Club', 1, 0, 1, 0, 1, '25.0']], $this->rows($table));
        $this->assertSame(['Total', 3, 1, 3, 1, 4, '100.0'], $this->totals($table));
        $this->assertSame(['Members Now' => '4', 'Joined' => '3', 'Closed' => '1', 'Net Growth' => '2'], $this->headline($table));
        $this->assertSame(["/loyalty/programmes/{$this->club}", "/loyalty/programmes/{$this->northern}"], array_column($table['rows'], 'link'));

        // By tier: each programme's by name, the first level first, those of no tier last - Emon as of Silver, held when closed.
        $table = $this->table('membership', ['group_by' => 'tier']);
        $this->assertSame([
            ['No Tier', 'North Club', 1, 0, 1, 0, 1, '25.0'], ['Silver', 'Rewards Club', 1, 1, 1, 0, 1, '25.0'], ['Gold', 'Rewards Club', 0, 0, 1, 0, 1, '25.0'], ['No Tier', 'Rewards Club', 1, 0, 0, 1, 1, '25.0'],
        ], $this->rows($table));
        $this->assertSame(['Total', null, 3, 1, 3, 1, 4, '100.0'], $this->totals($table));

        // By month: those there before it began, and at each one's end - the last as many as now. A month not begun has no members yet.
        $table = $this->table('membership', ['group_by' => 'month', 'date_from' => '2026-10-01', 'date_to' => '2026-12-31']);
        $this->assertSame([['Oct 2026', 2, 1, 1, 2], ['Nov 2026', 3, 1, 2, 4]], $this->rows($table));
        $this->assertSame(['Total', 5, 2, 3, 4], $this->totals($table));

        // By day: Emon left on the tenth, Dhaka's day.
        $days = collect($this->rows($this->table('membership', ['group_by' => 'day'])))->keyBy(fn (array $row) => substr($row[0], 0, 6));
        $this->assertCount(20, $days);
        $this->assertSame([[1, 0, 1, 3], [0, 0, 0, 5], [0, 1, -1, 4]], [array_slice($days['01 Nov'], 1), array_slice($days['09 Nov'], 1), array_slice($days['10 Nov'], 1)]);
        $this->assertSame(4, collect($this->rows($this->table('membership', ['group_by' => 'week'])))->last()[4]);
    }

    public function test_points_earned_say_how_and_agree_with_the_overview(): void
    {
        $this->november();

        $table = $this->table('points-earned');
        $this->assertSame([
            ['For Joining', 550, '63.3', 0, 550], ['For a Referral', 100, '11.5', 0, 100], ['Point of Sale', 90, '10.4', 0, 90], ['Sales Invoices', 29, '3.3', 9, 20], ['Online Store', 28, '3.2', 0, 28],
            ['Added by Your Team', 25, '2.9', 5, 20], ['For Birthdays', 25, '2.9', 0, 25], ['Subscriptions', 12, '1.4', 0, 12], ['Given by a Journey', 10, '1.2', 0, 10],
        ], $this->rows($table));
        $this->assertSame(['Total', 869, '100.0', 14, 855], $this->totals($table));
        $this->assertSame(['Points Earned' => '869', 'Taken Back' => '14', 'Net' => '855'], $this->headline($table));
        $overview = $this->getJson('/api/v1/loyalty/overview?'.http_build_query(self::NOVEMBER))->assertOk()->json('data.loyalty.points');
        $this->assertSame(['issued' => 869, 'taken_back' => 9, 'redeemed' => 600, 'given_back' => 50], $overview);

        $table = $this->table('points-earned', ['group_by' => 'programme']);
        $this->assertSame([['North Club', 0, 500, 100, 600, 0, 600], ['Rewards Club', 159, 75, 35, 269, 14, 255]], $this->rows($table));
        $this->assertSame(['Total', 159, 575, 135, 869, 14, 855], $this->totals($table));

        // By month and by day: the same points, each day of the range there - points made available are earned once.
        $this->assertSame([['Nov 2026', 159, 575, 135, 869, 14, 855]], $this->rows($this->table('points-earned', ['group_by' => 'month'])));
        $table = $this->table('points-earned', ['group_by' => 'day']);
        $this->assertCount(30, $table['rows']);
        $this->assertSame([['02 Nov 2026', 29, 0, 0, 29, 0, 29], ['05 Nov 2026', 0, 0, 0, 0, 0, 0], ['06 Nov 2026', 0, 0, 0, 0, 9, -9], ['12 Nov 2026', -10, 0, 0, -10, 0, -10]], array_values(Arr::only($this->rows($table), [1, 4, 5, 11])));
        $this->assertSame(['Total', 159, 575, 135, 869, 14, 855], $this->totals($table));
    }

    public function test_points_redeemed_say_what_for_and_what_they_took_off_sales(): void
    {
        $this->november();

        $table = $this->table('points-redeemed');
        $this->assertSame([['Rewards', 1, 300, '50.0', 0, 300, '0.00'], ['Point of Sale', 1, 200, '33.3', 50, 150, '10.00'], ['Online Store', 1, 100, '16.7', 0, 100, '5.00']], $this->rows($table));
        $this->assertSame(['Total', 3, 600, '100.0', 50, 550, '15.00'], $this->totals($table));
        $this->assertSame(['Points Redeemed' => '600', 'Given Back' => '50', 'Taken Off Sales' => '15.00'], $this->headline($table));

        $this->assertSame([['Rewards Club', 3, 300, 300, 600, 50, 550, '15.00']], $this->rows($this->table('points-redeemed', ['group_by' => 'programme'])));
        $weeks = $this->table('points-redeemed', ['group_by' => 'week']);
        $this->assertSame([['Week of 09 Nov 2026', 2, 200, 300, 500, 50, 450, '10.00'], ['Week of 16 Nov 2026', 1, 100, 0, 100, 0, 100, '5.00']], array_values(array_filter($this->rows($weeks), fn (array $row) => $row[4] > 0)));
        $this->assertSame('redeemed', $weeks['chart']['value']);

        // Without Sales' values, the points alone.
        $this->asMember(['loyalty.reports.view']);
        $table = $this->table('points-redeemed');
        $this->assertSame([['Rewards', 1, 300, '50.0', 0, 300], ['Point of Sale', 1, 200, '33.3', 50, 150], ['Online Store', 1, 100, '16.7', 0, 100]], $this->rows($table));
        $this->assertStringNotContainsString('worth', json_encode($table));
        $this->assertSame(['Points Redeemed', 'Given Back'], array_column($table['summary'], 'label'));
    }

    public function test_points_expired_and_those_outstanding(): void
    {
        $this->november();

        $table = $this->table('points-expired');
        $this->assertSame([['Nov 2026', 40, 20, 60, '100.0']], $this->rows($table));
        $this->assertSame(['Points Expired' => '60', 'Expiring in the Next 30 Days' => '380'], $this->headline($table));
        $this->assertSame([['Past Their Day', 40, '66.7'], ['Membership Closed', 20, '33.3']], $this->rows($this->table('points-expired', ['group_by' => 'reason'])));
        $this->assertSame([['Rewards Club', 40, 20, 60, '100.0']], $this->rows($this->table('points-expired', ['group_by' => 'programme'])));

        // Outstanding: what members hold today - the same points and worth however they are grouped.
        $table = $this->table('outstanding-points');
        $this->assertSame('As they stand on 20 Nov 2026', $table['period']);
        $this->assertSame([['Rewards Club', 3, 940, 130, 1070, '64.1', '53.50'], ['North Club', 1, 600, 0, 600, '35.9', null]], $this->rows($table));
        $this->assertSame(['Total', 4, 1540, 130, 1670, '100.0', '53.50'], $this->totals($table));
        $this->assertSame(['Outstanding Points' => '1670', 'Worth If Redeemed' => '53.50', 'Members with Points' => '4', 'Expiring in the Next 30 Days' => '380'], $this->headline($table));

        $table = $this->table('outstanding-points', ['group_by' => 'tier']);
        $this->assertSame([
            ['No Tier', 'North Club', 1, 600, 0, 600, '35.9', null], ['Silver', 'Rewards Club', 1, 80, 28, 108, '6.5', '5.40'], ['Gold', 'Rewards Club', 1, 800, 90, 890, '53.3', '44.50'], ['No Tier', 'Rewards Club', 1, 60, 12, 72, '4.3', '3.60'],
        ], $this->rows($table));
        $this->assertSame(['Total', null, 4, 1540, 130, 1670, '100.0', '53.50'], $this->totals($table));

        $table = $this->table('outstanding-points', ['group_by' => 'expiry']);
        $this->assertSame([['Dec 2026', 3, 440, '26.3', '22.00'], ['Jan 2027', 1, 400, '24.0', '20.00'], ['Never', 2, 700, '41.9', '5.00'], ['Not Available Yet', 3, 130, '7.8', '6.50']], $this->rows($table));
        $this->assertSame(['Total', 4, 1670, '100.0', '53.50'], $this->totals($table));

        // Points of a programme that takes nothing off sales are worth nothing to say.
        $table = $this->table('outstanding-points', ['programme_id' => $this->northern]);
        $this->assertSame([['North Club', 1, 600, 0, 600, '100.0', null]], $this->rows($table));
        $this->assertArrayNotHasKey('Worth If Redeemed', $this->headline($table));
        $this->assertSame('As they stand on 20 Nov 2026 · North Club', $table['period']);
    }

    public function test_each_tier_with_what_its_members_bought_and_did(): void
    {
        $this->november();

        $table = $this->table('tier-performance');
        $this->assertSame([
            ['No Tier', 'North Club', 1, '25.0', 0, '0.00', null, 600, 0, 0, 0],
            ['Silver', 'Rewards Club', 1, '25.0', 1, '280.00', '280.00', 113, 0, 2, 1],
            // 203.45 left of the first sale - 20 of its 29 points still held - and the till's 900.00, the points spent on it no part of them.
            ['Gold', 'Rewards Club', 1, '25.0', 2, '1103.45', '551.73', 144, 600, 1, 1],
            ['No Tier', 'Rewards Club', 1, '25.0', 1, '120.00', '120.00', 12, 0, 0, 1],
        ], $this->rows($table));
        $this->assertSame(['Total', null, 4, '100.0', 4, '1503.45', '375.86', 869, 600, 3, 3], $this->totals($table));
        $this->assertSame(['Members Now' => '4', 'In a Tier' => '2', 'Spending' => '1503.45', 'Tier Changes' => '3'], $this->headline($table));

        // Before: a sale counts by the day it was made, a tier shows though nobody holds it or did anything.
        $table = $this->table('tier-performance', ['date_from' => '2026-10-01', 'date_to' => '2026-10-31', 'programme_id' => $this->club]);
        $this->assertSame([['Silver', 0, 0, 1, 0], ['Gold', 0, 0, 0, 0], ['No Tier', 0, 0, 0, 1]], array_map(fn (array $row) => [$row['group'], $row['sales'], $row['earned'], $row['moved_in'], $row['moved_out']], $table['rows']));

        $this->asMember(['loyalty.reports.view']);
        $table = $this->table('tier-performance');
        $this->assertSame(['group', 'programme', 'members', 'share', 'sales', 'earned', 'redeemed', 'moved_in', 'moved_out'], array_column($table['columns'], 'key'));
        $this->assertStringNotContainsString('1103.45', json_encode($table));
        $this->assertStringNotContainsString('spent', json_encode($table));
    }

    public function test_a_programme_or_a_location_narrows_them_and_they_need_view_loyalty_reports(): void
    {
        $this->november();
        $of = fn (array $filters) => [$this->headline($this->table('membership', $filters))['Members Now'], $this->headline($this->table('points-earned', $filters))['Points Earned'], $this->headline($this->table('outstanding-points', $filters))['Outstanding Points']];

        $this->assertSame(['3', '269', '1070'], $of(['programme_id' => $this->club]));
        $this->assertSame(['1', '600', '600'], $of(['programme_id' => $this->northern]));
        // The programmes seen at a location: its own, and those for every one.
        $this->assertSame(['3', '269', '1070'], $of(['location_id' => $this->dhaka]));
        $this->assertSame(['4', '869', '1670'], $of(['location_id' => $this->north]));

        $this->report('membership', ['programme_id' => $this->northern + 100])->assertUnprocessable()->assertJsonPath('errors.programme_id.0', 'Choose one of your loyalty programmes.');
        $this->report('membership', ['group_by' => 'day', 'date_from' => '2025-01-01', 'date_to' => '2026-11-30'])->assertUnprocessable()->assertJsonValidationErrors('group_by');
        $this->getJson('/api/v1/reports/loyalty/choices')->assertOk()->assertExactJson(['data' => ['programmes' => [['id' => $this->northern, 'name' => 'North Club'], ['id' => $this->club, 'name' => 'Rewards Club']]]]);
        $offered = fn () => collect($this->getJson('/api/v1/reports')->assertOk()->json('data'))->where('category', 'Loyalty')->pluck('name')->all();
        $all     = ['Loyalty Membership', 'Points Earned', 'Points Redeemed', 'Points Expired', 'Outstanding Loyalty Points', 'Loyalty Tier Performance', 'Coupon Usage', 'Reward Redemption', 'Gift Card Balances', 'Referral Performance'];
        $this->assertSame($all, $offered());

        // Loyalty turned off: its reports stay.
        $this->postJson('/api/v1/apps/loyalty/deactivate')->assertOk();
        $this->assertSame($all, $offered());
        $this->assertSame(['4', '869', '1670'], $of([]));

        // A member of Dhaka alone: Rewards Club, and no North Club to choose.
        $this->asMember(['loyalty.reports.view'], [$this->dhaka]);
        $this->assertSame(['3', '269', '1070'], $of([]));
        $this->report('membership', ['programme_id' => $this->northern])->assertUnprocessable();
        $this->assertSame(['Rewards Club'], array_column($this->getJson('/api/v1/reports/loyalty/choices')->assertOk()->json('data.programmes'), 'name'));

        // Their data leaves with Export Loyalty Data; printing them needs Reports' Export alone.
        $this->asMember(['loyalty.reports.view', 'reports.export']);
        $this->get('/api/v1/reports/loyalty-points-earned/export?format=csv')->assertForbidden();
        $this->asMember(['loyalty.reports.view', 'loyalty.reports.export']);
        $csv = $this->get('/api/v1/reports/loyalty-points-earned/export?'.http_build_query(['format' => 'csv', ...self::NOVEMBER]))->assertOk()->streamedContent();
        $this->assertStringContainsString('"For Joining",550', $csv);

        // Without View Loyalty Reports: none of them, nor its choices - seeing Loyalty or Reports is not enough.
        $this->asMember(['reports.view', 'loyalty.loyalty.view']);
        $this->assertSame([], $offered());
        $this->report('membership')->assertNotFound();
        $this->getJson('/api/v1/reports/loyalty/choices')->assertForbidden();
    }

    public function test_they_follow_the_ledger_the_app_writes(): void
    {
        $this->setUpSales();
        $club = $this->programme('Rewards Club', ['return_days' => null, 'redeem_points' => 100, 'redeem_value' => 5, 'redeem_minimum' => 50, 'redeem_max_percent' => 50, 'rules' => [['kind' => 'joining', 'points' => 100]]]);
        $id   = $this->postJson(self::MEMBERS, ['programme_id' => $club, 'contact_id' => $this->customer->id])->assertCreated()->json('data.id');
        $this->postJson(self::MEMBERS."/{$id}/adjust", ['points' => 1000, 'reason' => 'A welcome gift'])->assertOk();

        // 200 points off a sale of 295.00, paid; another sale; the first then voided: its points back both ways.
        $first = $this->issuedInvoice(['document_date' => '2026-11-20', 'loyalty_points' => 200]);
        $this->issuedInvoice(['document_date' => '2026-11-20']);
        $earned = fn () => $this->rows($this->table('points-earned'));
        $spent  = fn () => $this->rows($this->table('points-redeemed'));
        $this->assertSame([['Added by Your Team', 1000, 0], ['For Joining', 100, 0], ['Sales Invoices', 57, 0]], array_map(fn (array $row) => [$row[0], $row[1], $row[3]], $earned()));
        $this->assertSame([['Sales Invoices', 1, 200, '100.0', 0, 200, '10.00']], $spent());
        $this->assertSame([1, '580.00'], [$this->table('tier-performance')['totals']['members'], $this->table('tier-performance')['totals']['spent']]);

        $this->postJson("/api/v1/sales/invoices/{$first}/void", ['reason' => 'Ordered twice'])->assertOk();
        $this->assertSame(['Sales Invoices', 57, 28], [($row = $earned()[2])[0], $row[1], $row[3]]);
        $this->assertSame([['Sales Invoices', 1, 200, '100.0', 200, 0, '10.00']], $spent());
        $this->assertSame([1, '295.00'], [$this->table('tier-performance')['totals']['sales'], $this->table('tier-performance')['totals']['spent']]);

        // Outstanding: as the member's page has it.
        $member = $this->getJson(self::MEMBERS."/{$id}")->assertOk()->json('data');
        $this->assertSame([1100, 29], [$member['available_points'], $member['pending_points']]);
        $this->assertSame(['Rewards Club', 1, 1100, 29, 1129, '100.0', '56.45'], $this->rows($this->table('outstanding-points'))[0]);

        // Closed: every point left lost with it, those not available yet too.
        $this->postJson(self::MEMBERS."/{$id}/close", ['reason' => 'Moved away'])->assertOk();
        $this->assertSame([['Membership Closed', 1129, '100.0']], $this->rows($this->table('points-expired', ['group_by' => 'reason'])));
        $this->assertSame([[], []], [$this->table('outstanding-points')['rows'], $this->table('outstanding-points')['totals']]);
        $this->assertSame(['Members Now' => '0', 'Joined' => '1', 'Closed' => '1', 'Net Growth' => '0'], $this->headline($this->table('membership')));
    }
}
