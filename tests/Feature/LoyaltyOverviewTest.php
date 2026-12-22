<?php

namespace Tests\Feature;

use App\Models\User\CustomerGroup;
use App\Models\User\LoyaltyMembership;
use App\Models\User\LoyaltyPointEntry;
use App\Models\User\User;
use App\Models\User\Workspace;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\OffersLoyalty;
use Tests\Concerns\SignsInMembers;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 21 Phase I3a: Loyalty's Overview (21.4) and its figures on the
 * Dashboard (21.34) - the active members, and who joined in a period; the
 * points issued, taken back, redeemed and given back in it; the coupons
 * running; and the referrals that qualified - narrowed by programme,
 * customer group and location, and seen under View Loyalty.
 */
class LoyaltyOverviewTest extends TestCase
{
    use OffersLoyalty;
    use RefreshDatabase;
    use SignsInMembers;
    use SignsIntoBusinesses;

    private const OVERVIEW = '/api/v1/loyalty/overview';

    private const PROGRAMMES = '/api/v1/loyalty/programmes';

    private User $user;

    private Workspace $business;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->offerLoyalty();

        // 06:00 in UTC is noon in Dhaka: the business's today is 20 Nov 2026.
        $this->travelTo(Carbon::parse('2026-11-20 06:00:00', 'UTC'));
        $this->user     = $this->signIn();
        $this->business = $this->businessOf($this->user);
        $this->business->businessSetting()->create([
            'user_id' => $this->user->id, 'business_name' => 'Main Business', 'language' => 'en', 'country' => 'BD', 'state' => 'Dhaka', 'email' => 'hello@main.test',
            'city'    => 'Dhaka', 'zip_code' => '1207', 'address_line_1' => 'Road 1', 'timezone' => 'Asia/Dhaka', 'stock_accounting_method' => 'fifo',
        ]);
        $this->postJson('/api/v1/apps/loyalty/activate')->assertOk();
    }

    /** An active programme $name, a point for every 10 spent, with $more: its id. */
    private function programme(string $name, array $more = []): int
    {
        $id = $this->postJson(self::PROGRAMMES, ['name' => $name, 'points_name' => 'Points', 'earn_points' => 1, 'earn_per' => 10, 'starts_on' => '2026-10-01', ...$more])->assertCreated()->json('data.id');
        $this->postJson(self::PROGRAMMES."/{$id}/activate")->assertOk();

        return $id;
    }

    /** Customer $name in $programme since $day, with $status. */
    private function member(int $programme, string $name, string $day, string $status = LoyaltyMembership::ACTIVE): LoyaltyMembership
    {
        static $number = 0;

        return LoyaltyMembership::query()->create([
            'workspace_id' => $this->business->id, 'programme_id' => $programme, 'contact_id' => $this->business->contacts()->create(['name' => $name, 'contact_type' => 'individual'])->id,
            'number'       => 'LM-'.str_pad((string) ++$number, 5, '0', STR_PAD_LEFT), 'status' => $status, 'joined_on' => $day,
        ]);
    }

    /** An entry in $member's ledger on $day: of $type, $points to its available points and $pending to its pending ones. */
    private function moved(LoyaltyMembership $member, string $day, string $type, int $points, int $pending = 0): void
    {
        LoyaltyPointEntry::query()->create([
            'workspace_id' => $this->business->id, 'membership_id' => $member->id, 'programme_id' => $member->programme_id, 'contact_id' => $member->contact_id,
            'type'         => $type, 'points' => $points, 'pending' => $pending, 'balance' => 0, 'pending_balance' => 0, 'occurred_on' => $day, 'source' => 'api',
        ]);
    }

    /** A referral of $member's, with $status, that qualified at $at by an invoice at $location. */
    private function referral(int $programme, LoyaltyMembership $member, string $status, ?string $at, int $location): void
    {
        $invoice = $this->business->salesDocuments()->create(['type' => 'invoice', 'status' => 'issued', 'contact_id' => $member->contact_id, 'location_id' => $location, 'document_date' => '2026-11-10', 'currency' => 'USD']);
        DB::table('loyalty_referrals')->insert([
            'workspace_id' => $this->business->id, 'referral_programme_id' => $programme, 'code' => 'FRIEND', 'referred_contact_id' => $member->contact_id, 'channel' => 'sales',
            'sales_document_id' => $invoice->id, 'status' => $status, 'qualified_at' => $at, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function figures(string $filters = ''): array
    {
        return $this->getJson(self::OVERVIEW.$filters)->assertOk()->json('data.loyalty');
    }

    public function test_it_counts_the_members_points_coupons_and_referrals_now_and_in_a_period(): void
    {
        [$dhaka, $north] = array_map(fn (string $name) => $this->business->locations()->create(['user_id' => $this->user->id, 'name' => $name, 'code' => strtoupper(substr($name, 0, 3))])->id, ['Dhaka', 'North']);
        $club     = $this->programme('Rewards Club');
        $northern = $this->programme('North Club', ['all_locations' => false, 'location_ids' => [$north]]);
        [$amina, $belal, $chitra] = [$this->member($club, 'Amina', '2026-10-05'), $this->member($club, 'Belal', '2026-11-30'), $this->member($northern, 'Chitra', '2026-11-01')];
        $this->member($club, 'Dalia', '2026-11-02', LoyaltyMembership::SUSPENDED);
        $this->member($club, 'Emon', '2026-10-02', LoyaltyMembership::CLOSED);

        // Before November; then a sale's points pending, made usable - not issued again - and taken back in part; a joining and a gift by hand.
        $this->moved($amina, '2026-10-31', LoyaltyPointEntry::EARNED, 1000);
        $this->moved($amina, '2026-11-01', LoyaltyPointEntry::PENDING, 0, 200);
        $this->moved($amina, '2026-11-15', LoyaltyPointEntry::ACTIVATED, 200, -200);
        $this->moved($amina, '2026-11-16', LoyaltyPointEntry::REVERSED, -30, -20);
        $this->moved($belal, '2026-11-30', LoyaltyPointEntry::EARNED, 50);
        $this->moved($belal, '2026-11-12', LoyaltyPointEntry::ADJUSTMENT, 25);
        $this->moved($belal, '2026-11-13', LoyaltyPointEntry::ADJUSTMENT, -5);
        // Spent, some given back as the sale was returned; expired ones are neither.
        $this->moved($amina, '2026-11-17', LoyaltyPointEntry::REDEEMED, -120);
        $this->moved($amina, '2026-11-18', LoyaltyPointEntry::REDEEMED, 40);
        $this->moved($amina, '2026-11-19', LoyaltyPointEntry::EXPIRED, -10);
        $this->moved($chitra, '2026-11-20', LoyaltyPointEntry::PENDING, 0, 7);
        $this->moved($chitra, '2026-12-01', LoyaltyPointEntry::EARNED, 500);

        // Running today: two of these five coupons, one of them for Regulars alone.
        $regulars = CustomerGroup::query()->create(['workspace_id' => $this->business->id, 'name' => 'Regulars'])->id;
        DB::table('customer_group_contacts')->insert(['customer_group_id' => $regulars, 'contact_id' => $chitra->contact_id, 'added_at' => now()]);
        $coupon = fn (string $code, array $more = []) => $this->postJson('/api/v1/loyalty/coupons', [
            'name' => $code, 'code' => $code, 'discount_type' => 'percentage', 'discount_value' => 10, 'channels' => ['sales'], 'all_customers' => true, 'all_items' => true, 'status' => 'active', ...$more,
        ])->assertCreated()->json('data.id');
        $coupon('ALWAYS');
        $coupon('REGULARS', ['all_customers' => false, 'group_ids' => [$regulars]]);
        $coupon('LATER', ['starts_on' => '2026-11-21']);
        $coupon('DRAFT', ['status' => 'draft']);
        DB::table('loyalty_coupons')->where('id', $coupon('PASSED'))->update(['ends_on' => '2026-11-19']);

        // Qualified in November, by the business's own days: two - held for review or rewarded - one of them at North; one was ruled out since.
        $referrals = DB::table('loyalty_referral_programmes')->insertGetId(['workspace_id' => $this->business->id, 'name' => 'Friends', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $this->referral($referrals, $amina, 'rewarded', '2026-10-31 18:00:00', $dhaka);
        $this->referral($referrals, $chitra, 'qualified', '2026-11-30 17:59:59', $north);
        $this->referral($referrals, $belal, 'disqualified', '2026-11-10 00:00:00', $dhaka);
        $this->referral($referrals, $belal, 'pending', null, $dhaka);
        $this->referral($referrals, $belal, 'rewarded', '2026-10-31 17:59:59', $dhaka);

        $overview = $this->getJson(self::OVERVIEW)->assertOk()->json('data');
        $this->assertSame(['2026-11-01', '2026-11-30'], [$overview['from'], $overview['to']]);
        $this->assertSame([
            'members'   => ['active' => 3, 'joined' => 3],
            'points'    => ['issued' => 282, 'taken_back' => 50, 'redeemed' => 120, 'given_back' => 40],
            'coupons'   => 2,
            'referrals' => 2,
        ], $overview['loyalty']);

        // Another period: the members and coupons as they are now.
        $this->assertSame([
            'members' => ['active' => 3, 'joined' => 2], 'points' => ['issued' => 1000, 'taken_back' => 0, 'redeemed' => 0, 'given_back' => 0], 'coupons' => 2, 'referrals' => 1,
        ], $this->figures('?date_from=2026-10-01&date_to=2026-10-31'));

        // One programme's members and points; a customer group's; a location's - its own programme and those for every location.
        $this->assertSame([['active' => 1, 'joined' => 1], 7, 0, 2, 2], [($one = $this->figures("?programme_id={$northern}"))['members'], $one['points']['issued'], $one['points']['redeemed'], $one['coupons'], $one['referrals']]);
        $this->assertSame([['active' => 1, 'joined' => 1], 7, 2, 1], [($group = $this->figures("?group_id={$regulars}"))['members'], $group['points']['issued'], $group['coupons'], $group['referrals']]);
        $this->assertSame([['active' => 3, 'joined' => 3], 282, 1], [($at = $this->figures("?location_id={$north}"))['members'], $at['points']['issued'], $at['referrals']]);
        $this->assertSame([['active' => 2, 'joined' => 2], 275, 1], [($at = $this->figures("?location_id={$dhaka}"))['members'], $at['points']['issued'], $at['referrals']]);

        // What there is to choose from, and the Dashboard's.
        $this->getJson(self::OVERVIEW.'/options')->assertOk()->assertExactJson(['data' => ['groups' => [['id' => $regulars, 'name' => 'Regulars']], 'programmes' => [['id' => $northern, 'name' => 'North Club'], ['id' => $club, 'name' => 'Rewards Club']]]]);
        $dashboard = $this->getJson('/api/v1/dashboard')->assertOk()->json('data');
        $this->assertSame([$overview['loyalty'], null], [$dashboard['loyalty'], $dashboard['marketing']]);

        // A member of Dhaka alone: its own; of North, no more than the programmes for every location.
        $this->asMember(['dashboard.view', 'loyalty.loyalty.view'], [$dhaka]);
        $this->assertSame([['active' => 2, 'joined' => 2], 275, 1], [($theirs = $this->figures())['members'], $theirs['points']['issued'], $theirs['referrals']]);
        $this->assertSame([['active' => 2, 'joined' => 2], 275, 0], [($at = $this->figures("?location_id={$north}"))['members'], $at['points']['issued'], $at['referrals']]);
        $this->assertSame($theirs, $this->getJson('/api/v1/dashboard')->assertOk()->json('data.loyalty'));
        $this->assertSame(['Rewards Club'], array_column($this->getJson(self::OVERVIEW.'/options')->assertOk()->json('data.programmes'), 'name'));

        // Without View Loyalty: neither.
        $this->asMember(['dashboard.view']);
        $this->getJson(self::OVERVIEW)->assertForbidden();
        $this->getJson(self::OVERVIEW.'/options')->assertForbidden();
        $this->assertNull($this->getJson('/api/v1/dashboard')->assertOk()->json('data.loyalty'));
    }
}
