<?php

namespace Tests\Feature;

use App\Mail\RecordMail;
use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\User\LoyaltyPointEntry;
use App\Models\User\LoyaltyTierChange;
use App\Models\User\MarketingJourney;
use App\Models\User\SalesDocument;
use App\Models\User\SalesDocumentLine;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\MarketingJourneyEnrolmentRepository;
use App\Services\Api\Loyalty\LoyaltySales;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\MakesSalesDocuments;
use Tests\Concerns\OffersLoyalty;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 21 Phase F3a: loyalty members' tiers reviewed (21.25). A member
 * reaches a tier they qualify for at once - as a sale's points are made
 * available, on joining - or, reached monthly, at the month's first daily
 * review; they lose it at the review once they no longer qualify, after its
 * grace - never, kept for good. A user's choice holds; an inactive tier is
 * left. An active tier multiplies a sale's points. Each move is kept, told
 * to the customer where the programme says so, and enters journeys on
 * Loyalty Tier Change; while Loyalty is off, no one moves.
 *
 * The base invoice: 2 chairs at 150.00 less 10%, 270.00 + VAT 40.50, and
 * delivery 25.00 - worth 295.00 before tax, 29 Stars at one per 10 spent.
 */
class LoyaltyTierReviewTest extends TestCase
{
    use MakesSalesDocuments;
    use OffersLoyalty;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const PROGRAMMES = '/api/v1/loyalty/programmes';

    private const MEMBERS = '/api/v1/loyalty/members';

    private const TIERS = '/api/v1/loyalty/tiers';

    private User $user;

    private Workspace $business;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->seed(RoleSeeder::class);
        $this->offerLoyalty();

        // 06:00 in UTC is noon in Dhaka: the business's today is 20 Nov 2026.
        $this->at('2026-11-20');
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

    /** Noon in Dhaka on $day. */
    private function at(string $day): void
    {
        $this->travelTo(Carbon::parse("{$day} 06:00:00", 'UTC'));
    }

    /** An active programme of Stars, a point for every 10 spent, from 1 Nov 2026, its sales' points made available once paid - with $more. */
    private function programme(array $more = []): int
    {
        $id = $this->postJson(self::PROGRAMMES, ['name' => 'Rewards Club', 'points_name' => 'Stars', 'earn_points' => 1, 'earn_per' => 10, 'starts_on' => '2026-11-01', 'return_days' => null, ...$more])->assertCreated()->json('data.id');
        $this->postJson(self::PROGRAMMES."/{$id}/activate")->assertOk();

        return $id;
    }

    /** A tier of $programme - by default Silver, 250 spent in 12 months, reached at once, lost at the review with no grace. */
    private function tier(int $programme, array $fields = []): int
    {
        return $this->postJson(self::PROGRAMMES."/{$programme}/tiers", $this->fields($fields))->assertCreated()->json('data.id');
    }

    private function fields(array $fields = []): array
    {
        return [
            'level'      => 1, 'name' => 'Silver', 'basis' => 'spending', 'threshold' => 250, 'period_months' => 12, 'multiplier' => 1,
            'upgrade'    => 'immediate', 'downgrade' => 'review', 'grace_days' => 0, 'benefits' => null, 'status' => 'active', ...$fields,
        ];
    }

    /** Uddin Traders - the invoices' customer - a member of $programme. */
    private function join(int $programme): int
    {
        return $this->postJson(self::MEMBERS, ['programme_id' => $programme, 'contact_id' => $this->customer->id])->assertCreated()->json('data.id');
    }

    /** The base invoice, dated $day and issued. */
    private function sale(string $day): int
    {
        return $this->issuedInvoice(['document_date' => $day]);
    }

    /** The base invoice, dated today and paid in full: its points available at once. */
    private function paidSale(string $day): int
    {
        $id = $this->sale($day);
        $this->pay($id, $this->account(), '335.50', ['payment_date' => $day])->assertCreated();

        return $id;
    }

    private function member(int $member): array
    {
        return $this->getJson(self::MEMBERS."/{$member}")->assertOk()->json('data');
    }

    /** $member's points: [available, pending]. */
    private function points(int $member): array
    {
        $data = $this->member($member);

        return [$data['available_points'], $data['pending_points']];
    }

    /** $member's tier changes, the latest first: [from, to, direction, reason, day, source]. */
    private function changes(int $member): array
    {
        return array_map(fn (array $change) => [$change['from'], $change['to'], $change['direction'], $change['reason'], $change['occurred_on'], $change['source']],
            $this->getJson(self::MEMBERS."/{$member}/tier-changes")->assertOk()->json('data'));
    }

    private function review(int $moved): void
    {
        $this->artisan('loyalty:review-tiers')->expectsOutput("Moved {$moved} loyalty ".($moved === 1 ? 'member' : 'members').' to another tier.')->assertSuccessful();
    }

    public function test_spending_reaches_a_tier_once_a_sales_points_are_made_available_and_an_active_tiers_multiplier_grows_later_sales_points(): void
    {
        $club   = $this->programme();
        $silver = $this->tier($club, ['multiplier' => 1.5]);
        $member = $this->join($club);
        $worth  = fn () => LoyaltyPointEntry::query()->where('type', 'pending')->orderBy('id')->get()->map(fn (LoyaltyPointEntry $entry) => [$entry->pending, $entry->value])->all();

        // Issued: its points wait, keeping what it was worth - no tier until they are made available.
        $first = $this->sale('2026-11-20');
        $this->assertSame([[29, '295.00']], $worth());

        // Its order rewritten - its delivery gone: what waits, and what it was worth, changed by the difference.
        SalesDocumentLine::query()->where('sales_document_id', $first)->whereNull('item_id')->delete();
        app(LoyaltySales::class)->rewritten(SalesDocument::query()->findOrFail($first));
        $this->assertSame([[29, '295.00'], [-2, '-25.00']], $worth());
        $this->assertNull($this->member($member)['tier']);

        // Paid in full: made available at once - and Silver reached, by what it is worth now.
        $this->pay($first, $this->account(), '335.50', ['payment_date' => '2026-11-20'])->assertCreated();
        $data = $this->member($member);
        $this->assertSame(['Silver', $silver, '2026-11-20', false], [$data['tier'], $data['tier_id'], $data['tier_since'], $data['tier_by_hand']]);
        $this->assertSame([[null, 'Silver', 'up', 'Spent USD 270.00 in the last 12 months', '2026-11-20', 'system']], $this->changes($member));

        // The next sale earns half as many points again, rounded down: 29 and 14.
        $this->sale('2026-11-20');
        $this->assertSame([27, 43], $this->points($member));

        // Silver made inactive: the next earns its own alone, and the member leaves it at the review.
        $this->putJson(self::TIERS."/{$silver}", $this->fields(['multiplier' => 1.5, 'status' => 'inactive']))->assertOk();
        $this->sale('2026-11-20');
        $this->assertSame([27, 72], $this->points($member));
        $this->review(1);
        $this->assertSame(['Silver', null, 'down', 'Silver was made inactive', '2026-11-20', 'scheduler'], $this->changes($member)[0]);

        // Uddin Traders has no e-mail address: told nothing.
        Mail::assertNothingQueued();
    }

    public function test_a_sale_paid_partly_with_points_counts_in_full_towards_a_tier(): void
    {
        $club = $this->programme(['redeem_points' => 100, 'redeem_value' => 5, 'redeem_minimum' => 50, 'redeem_max_percent' => 50]);
        $this->tier($club);
        $this->tier($club, ['level' => 2, 'name' => 'Gold', 'basis' => 'purchases', 'threshold' => 2]);
        $member = $this->join($club);
        $this->postJson(self::MEMBERS."/{$member}/adjust", ['points' => 1000, 'reason' => 'A welcome gift'])->assertOk();

        // 200 Stars take 10.00 off, more of them than the sale earns: 285.00 spent and 28 Stars earned - and Silver, once the rest is paid.
        $paid = function (): void {
            $id = $this->issuedInvoice(['document_date' => '2026-11-20', 'loyalty_points' => 200]);
            $this->pay($id, $this->account(), SalesDocument::query()->findOrFail($id)->grand_total, ['payment_date' => '2026-11-20'])->assertCreated();
        };
        $paid();
        $this->assertSame([828, 0], $this->points($member));
        $this->assertSame([[null, 'Silver', 'up', 'Spent USD 285.00 in the last 12 months', '2026-11-20', 'system']], $this->changes($member));

        // Another, a purchase too: Gold's two - and the review keeps it.
        $paid();
        $this->assertSame(['Silver', 'Gold', 'up', 'Made 2 purchases in the last 12 months', '2026-11-20', 'system'], $this->changes($member)[0]);
        $this->review(0);
        $this->assertSame('Gold', $this->member($member)['tier']);
    }

    public function test_the_daily_review_moves_members_down_once_their_grace_has_passed_and_up_to_a_monthly_tier_at_the_months_first_review(): void
    {
        $club = $this->programme();
        $this->tier($club, ['period_months' => 1, 'grace_days' => 5]);
        $this->tier($club, ['level' => 2, 'name' => 'Gold', 'basis' => 'purchases', 'threshold' => 2, 'period_months' => 1, 'upgrade' => 'monthly']);
        $member = $this->join($club);

        // 20 Nov: a sale paid - Silver at once; reviewed that day, kept.
        $this->paidSale('2026-11-20');
        $this->review(0);

        // 21 Nov: another - Gold's two purchases, but Gold is reached at a month's first review.
        $this->at('2026-11-21');
        $this->paidSale('2026-11-21');
        $this->review(0);
        $this->assertSame('Silver', $this->member($member)['tier']);

        // 1 Dec: the month's first review - Gold; reviewed once a day.
        $this->at('2026-12-01');
        $this->review(1);
        $this->review(0);

        // 20 Dec: the first sale a month old - one purchase in the month: Gold lost at once, with no grace; the 295.00 of the other keeps Silver.
        $this->at('2026-12-20');
        $this->review(1);

        // 21 Dec: nothing in the month - Silver kept five days more, then lost.
        $this->at('2026-12-21');
        $this->review(0);
        $data = $this->member($member);
        $this->assertSame(['Silver', '2026-12-20', '2026-12-26'], [$data['tier'], $data['tier_since'], $data['tier_grace_until']]);

        $this->at('2026-12-26');
        $this->review(0);
        $this->at('2026-12-27');
        $this->review(1);
        $data = $this->member($member);
        $this->assertSame([null, null, null, null], [$data['tier'], $data['tier_id'], $data['tier_since'], $data['tier_grace_until']]);

        $this->assertSame([
            ['Silver', null, 'down', 'No longer qualifies for Silver', '2026-12-27', 'scheduler'],
            ['Gold', 'Silver', 'down', 'No longer qualifies for Gold; spent USD 295.00 in the last month', '2026-12-20', 'scheduler'],
            ['Silver', 'Gold', 'up', 'Made 2 purchases in the last month', '2026-12-01', 'scheduler'],
            [null, 'Silver', 'up', 'Spent USD 295.00 in the last month', '2026-11-20', 'system'],
        ], $this->changes($member));
    }

    public function test_a_tier_kept_for_good_or_set_by_hand_holds_an_inactive_one_is_left_and_each_move_is_told_and_enters_journeys(): void
    {
        $this->customer->update(['email' => 'orders@uddin.test']);
        $club = $this->programme(['rules' => [['kind' => 'joining', 'points' => 50]]]);
        $this->tier($club, ['name' => 'Bronze', 'basis' => 'points', 'threshold' => 50, 'period_months' => 1, 'downgrade' => 'never']);
        $silver = $this->tier($club, ['level' => 2, 'name' => 'Silver', 'basis' => 'points', 'threshold' => 100, 'period_months' => null]);
        $vip    = $this->tier($club, ['level' => 3, 'name' => 'VIP', 'basis' => 'custom', 'multiplier' => 2, 'benefits' => 'A personal shopper.']);

        // Joined with 50 Stars: Bronze at once - and told so.
        $member = $this->join($club);
        $this->assertSame('Bronze', $this->member($member)['tier']);
        Mail::assertQueued(RecordMail::class, fn (RecordMail $mail) => $mail->hasTo('orders@uddin.test') && $mail->mailSubject === 'You are now Bronze in Rewards Club'
            && str_starts_with($mail->body, "Dear Uddin Traders,\n\nYou have reached Bronze in Rewards Club, as member LM-00001."));

        // VIP by hand: told, with what it gives.
        $this->postJson(self::MEMBERS."/{$member}/tier", ['tier_id' => $vip, 'reason' => 'Key account'])->assertOk();
        Mail::assertQueued(RecordMail::class, fn (RecordMail $mail) => $mail->mailSubject === 'You are now VIP in Rewards Club'
            && str_contains($mail->body, 'Your purchases now earn 2 times the Stars.') && str_contains($mail->body, 'A personal shopper.'));

        // A user's choice holds at the review; points added by hand count toward no tier.
        $this->postJson(self::MEMBERS."/{$member}/adjust", ['points' => 100, 'reason' => 'Goodwill'])->assertOk();
        $this->review(0);
        $this->assertSame(['VIP', true], [$this->member($member)['tier'], $this->member($member)['tier_by_hand']]);

        // VIP made inactive: left at the review - reviewed again that day - for the highest tier below it they qualify for.
        $this->putJson(self::TIERS."/{$vip}", $this->fields(['level' => 3, 'name' => 'VIP', 'basis' => 'custom', 'multiplier' => 2, 'status' => 'inactive']))->assertOk();
        $this->review(1);
        $this->assertSame(['VIP', 'Bronze', 'down', 'VIP was made inactive; earned 50 Stars in the last month', '2026-11-20', 'scheduler'], $this->changes($member)[0]);
        Mail::assertQueued(RecordMail::class, fn (RecordMail $mail) => $mail->mailSubject === 'Your tier in Rewards Club is now Bronze');

        // A month on, its 50 Stars out of the month: Bronze kept for good.
        $this->at('2026-12-21');
        $this->review(0);
        $this->assertSame('Bronze', $this->member($member)['tier']);

        // The programme told to say no more: Silver by hand, unannounced.
        $this->putJson(self::PROGRAMMES."/{$club}", ['starts_on' => '2026-11-01', 'notify_tier_changes' => false])->assertOk()->assertJsonPath('data.notify_tier_changes', false);
        $this->postJson(self::MEMBERS."/{$member}/tier", ['tier_id' => $silver, 'reason' => 'Promoted'])->assertOk();
        Mail::assertQueued(RecordMail::class, 3);

        // Journeys on Loyalty Tier Change: each move to a tier, once, its customer entering.
        $journey = (new MarketingJourney)->forceFill(['workspace_id' => $this->business->id]);
        $events  = app(MarketingJourneyEnrolmentRepository::class)->tierChanges($journey, Carbon::parse('2026-11-01'), now());
        $this->assertSame(LoyaltyTierChange::query()->orderBy('id')->pluck('id')->map(fn (int $id) => "tier_change:{$id}")->all(), array_column($events, 'key'));
        $this->assertSame([$this->customer->id], array_values(array_unique(array_column($events, 'contact_id'))));
        $this->assertCount(4, $events);
    }

    public function test_running_subscriptions_qualify_and_no_one_moves_while_suspended_or_while_loyalty_is_off(): void
    {
        $this->offerMarketing();
        $club = $this->programme();
        $this->tier($club, ['name' => 'Subscriber', 'basis' => 'subscription', 'threshold' => 1]);
        $subscription = $this->subscription();

        // Joined with a subscription running: Subscriber at once.
        $member = $this->join($club);
        $this->assertSame([[null, 'Subscriber', 'up', 'Keeps 1 subscription running', '2026-11-20', 'system']], $this->changes($member));

        // Cancelled: lost at the review.
        DB::table('customer_subscriptions')->where('id', $subscription)->update(['status' => 'cancelled']);
        $this->review(1);

        // Running again - to its term's end - while the member is suspended: not reviewed until reactivated.
        DB::table('customer_subscriptions')->where('id', $subscription)->update(['status' => 'cancellation_scheduled']);
        $this->at('2026-11-21');
        $this->postJson(self::MEMBERS."/{$member}/suspend", ['reason' => 'Card misused'])->assertOk();
        $this->review(0);
        $this->postJson(self::MEMBERS."/{$member}/reactivate")->assertOk();
        $this->review(1);
        $this->assertSame('Subscriber', $this->member($member)['tier']);

        // Loyalty off: no one moves, and journeys are not offered its trigger; back on, the review goes on.
        DB::table('customer_subscriptions')->where('id', $subscription)->update(['status' => 'expired']);
        $this->assertContains('loyalty_tier_change', $this->getJson('/api/v1/marketing/journeys/options')->assertOk()->json('data.triggers'));
        $this->postJson('/api/v1/apps/loyalty/deactivate')->assertOk();
        $this->at('2026-11-22');
        $this->review(0);
        $this->assertNotContains('loyalty_tier_change', $this->getJson('/api/v1/marketing/journeys/options')->assertOk()->json('data.triggers'));

        $this->postJson('/api/v1/apps/loyalty/activate')->assertOk();
        $this->review(1);
        $this->assertSame(['Subscriber', null, 'down', 'No longer qualifies for Subscriber', '2026-11-22', 'scheduler'], $this->changes($member)[0]);
    }

    /** Marketing, offered and turned on. */
    private function offerMarketing(): void
    {
        Application::create([
            'app_key' => 'marketing', 'name' => 'Marketing', 'family_key' => 'marketing', 'edition' => 'full', 'category_id' => Application::where('app_key', 'loyalty')->value('category_id'),
            'sort_order' => 60, 'is_active' => true, 'status' => 'available',
        ])->packages()->attach(Package::pluck('id'));

        $this->postJson('/api/v1/apps/marketing/activate')->assertOk();
    }

    /** An active monthly subscription of Uddin Traders' - only its status counts toward a tier. */
    private function subscription(): int
    {
        $location = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Dhaka Shop', 'code' => 'DHK']);
        $plan     = DB::table('customer_plans')->insertGetId(['workspace_id' => $this->business->id, 'code' => 'BOX', 'name' => 'Monthly Box', 'currency' => 'USD', 'created_at' => now(), 'updated_at' => now()]);

        return DB::table('customer_subscriptions')->insertGetId([
            'workspace_id'  => $this->business->id, 'number' => 'SUB-00001', 'contact_id' => $this->customer->id, 'customer_plan_id' => $plan, 'plan_version' => 1,
            'location_id'   => $location->id, 'currency' => 'USD', 'status' => 'active', 'start_date' => '2026-11-01', 'anchor_date' => '2026-11-01',
            'interval_count' => 1, 'interval_unit' => 'month', 'timing' => 'advance', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
