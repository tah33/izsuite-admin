<?php

namespace Tests\Feature;

use App\Models\Shared\ActivityLog;
use App\Models\User\Contact;
use App\Models\User\LoyaltyMembership;
use App\Models\User\User;
use App\Models\User\Workspace;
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
 * Doc 21 Phase J5b (21.38): two contacts merged, and Loyalty's records. The
 * merged one's memberships, codes, gift cards, referral code and referrals
 * become the kept one's. Both members of one programme, the points move to
 * the kept one's membership by an entry in each ledger - neither written
 * again - and the other is closed; its sales, paid, credited or voided from
 * then on, move their points there. The higher tier stands, and a
 * suspension.
 *
 * The base invoice is LoyaltySalesTest's: 335.50, 29 Stars at one per 10
 * spent.
 */
class LoyaltyContactMergeTest extends TestCase
{
    use MakesSalesDocuments;
    use OffersLoyalty;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const PROGRAMMES = '/api/v1/loyalty/programmes';

    private const MEMBERS = '/api/v1/loyalty/members';

    private User $user;

    private Workspace $business;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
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

    public function test_both_members_of_one_programme_the_points_move_by_an_entry_in_each_ledger_and_the_sales_go_on_with_the_one_kept(): void
    {
        $club   = $this->programme(['return_days' => 7, 'expiry_months' => 12]);
        $kept   = $this->member($club, $this->customer);
        $copy   = $this->copy();
        $merged = $this->member($club, $copy);
        $mug    = $this->postJson(self::PROGRAMMES."/{$club}/rewards", ['name' => 'A Mug', 'points' => 40, 'kind' => 'benefit', 'description' => 'A mug, on us.', 'status' => 'active'])->assertCreated()->json('data.id');
        $cash   = $this->account();

        // The other's: 100 by hand, 40 of them for a mug; a sale paid, its days to return passed; and one that waits.
        $this->adjust($merged, 100);
        $reward = $this->postJson(self::MEMBERS."/{$merged}/rewards", ['reward_id' => $mug])->assertCreated()->json('data.id');
        $first  = $this->sale($copy);
        $this->pay($first, $cash, '335.50', ['payment_date' => '2026-11-20'])->assertCreated();
        $this->travelTo(Carbon::parse('2026-11-27 06:00:00', 'UTC'));
        $this->settle(1);
        $second = $this->sale($copy, ['document_date' => '2026-11-27']);
        $this->adjust($kept, 5);
        $this->assertSame([5, 0, 0], $this->points($kept));
        $this->assertSame([89, 29, 40], $this->points($merged));

        $written = $this->entries($merged);
        $reports = $this->reported();

        $this->getJson("/api/v1/contacts/{$this->customer->id}/merge?merged_id={$copy->id}")->assertOk()
            ->assertJsonPath('data.moving.loyalty_memberships', 1)
            ->assertJsonPath('data.moving.gift_cards', 0);
        $this->merge($this->customer, $copy);

        // An entry in each ledger, what was written before as it was; each point with its own day to expire.
        $this->assertSame([94, 29, 40], $this->points($kept));
        $this->assertSame([0, 0, 0], $this->points($merged));
        $this->assertSame(['moved', 89, 29, 'Moved from LM-00002: its customer was merged into this one', null], $this->last($kept));
        $this->assertSame([...$written, ['moved', -89, -29, 'Moved to LM-00001: its customer was merged into another', null]], $this->entries($merged));
        $this->getJson(self::MEMBERS."/{$kept}")->assertJsonPath('data.next_expiry', ['points' => 60, 'on' => '2027-11-20'])->assertJsonPath('data.status', 'active')->assertJsonPath('data.merged_into', null);
        $this->assertSame(['LM-00001', 'LM-00002'], array_column($this->getJson(self::MEMBERS."?contact_id={$this->customer->id}&status=any")->assertOk()->json('data'), 'number'));
        $this->getJson(self::MEMBERS."/{$merged}")->assertJsonPath('data.status', 'closed')->assertJsonPath('data.status_reason', 'Merged into LM-00001, as its customer was')->assertJsonPath('data.merged_into', ['id' => $kept, 'number' => 'LM-00001'])->assertJsonPath('data.contact.id', $this->customer->id);
        $this->assertSame(1, ActivityLog::where('description', 'Merged loyalty member LM-00002 into LM-00001: 118 Stars moved')->count());

        // Neither issued, spent nor lost: the reports say of the points what they said before - and that one member holds them, not two.
        $this->assertSame([2, 1], [$reports[3]['members'], $this->reported()[3]['members']]);
        $this->assertSame(array_replace_recursive($reports, [3 => ['members' => 1]]), $this->reported());

        // The mug given back, on the kept one's page.
        $this->postJson(self::MEMBERS."/{$kept}/rewards/{$reward}/cancel")->assertOk();
        $this->assertSame([134, 29, 0], $this->points($kept));

        // The sale that waited, paid and due: its points made available to the one kept - once.
        $this->pay($second, $cash, '335.50', ['payment_date' => '2026-11-27'])->assertCreated();
        $this->travelTo(Carbon::parse('2026-12-04 06:00:00', 'UTC'));
        $this->settle(1);
        $this->settle(0);
        $this->assertSame([163, 0, 0], $this->points($kept));
        $this->assertSame(['activated', 29, -29, null, 'INV-00002'], $this->last($kept));

        // A chair of the first credited: its share of the points taken back, from those the sale gave.
        $this->issuedNote($first, [[$this->lineOf($first, 0), '1', '150.00']]);
        $this->assertSame(['reversed', -13, 0, 'Its sale was credited', 'INV-00001'], $this->last($kept));
        $this->assertSame([150, 0, 0], $this->points($kept));
        $this->assertSame([0, 0, 0], $this->points($merged));

        // And its invoice says whose they are.
        $this->getJson("/api/v1/loyalty/sales/{$first}")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.number', 'LM-00001')->assertJsonPath('data.0.earned', 16)->assertJsonPath('data.0.taken_back', 13);
    }

    public function test_a_membership_the_kept_one_has_none_like_becomes_theirs_as_it_is_with_their_codes_cards_and_referrals(): void
    {
        $club   = $this->programme();
        $copy   = $this->copy();
        $member = $this->member($club, $copy);
        $five   = $this->postJson(self::PROGRAMMES."/{$club}/rewards", ['name' => 'Five Off', 'points' => 50, 'kind' => 'amount', 'value' => 5, 'valid_days' => 30, 'status' => 'active'])->assertCreated()->json('data.id');
        $this->adjust($member, 80);
        $code = $this->postJson(self::MEMBERS."/{$member}/rewards", ['reward_id' => $five])->assertCreated()->json('data.code.code');
        $this->postJson('/api/v1/loyalty/gift-cards', ['value' => 25, 'status' => 'active', 'contact_id' => $copy->id])->assertCreated();
        $friend = $this->postJson('/api/v1/loyalty/referrers', ['contact_id' => $copy->id])->assertCreated()->json('data.code');

        $this->getJson("/api/v1/contacts/{$this->customer->id}/merge?merged_id={$copy->id}")->assertOk()
            ->assertJsonPath('data.moving.loyalty_memberships', 1)->assertJsonPath('data.moving.loyalty_coupons', 1)->assertJsonPath('data.moving.gift_cards', 1);
        $this->merge($this->customer, $copy);

        $this->assertSame([30, 0, 50], $this->points($member));
        $this->getJson(self::MEMBERS."/{$member}")->assertJsonPath('data.status', 'active')->assertJsonPath('data.number', 'LM-00001')->assertJsonPath('data.contact.name', 'Uddin Traders');
        $this->assertSame(['adjustment', 'redeemed'], array_column($this->entries($member), 0));

        foreach (['loyalty_memberships', 'loyalty_point_entries', 'loyalty_coupons', 'loyalty_gift_cards', 'loyalty_referral_codes'] as $table) {
            $this->assertSame(0, DB::table($table)->where('contact_id', $copy->id)->count(), $table);
            $this->assertGreaterThan(0, DB::table($table)->where('contact_id', $this->customer->id)->count(), $table);
        }

        // Theirs to use: the code on an invoice of the kept one's.
        $this->postJson('/api/v1/sales/calculate', [...$this->invoice(['document_date' => '2026-11-20']), 'coupon_code' => $code])->assertOk()->assertJsonPath('data.coupon.code', $code);
        $this->getJson('/api/v1/loyalty/referrers?contact_id='.$this->customer->id)->assertOk()->assertJsonPath('data.0.code', $friend);
    }

    public function test_the_higher_tier_and_a_suspension_stand_no_one_is_written_to_and_loyalty_may_be_off(): void
    {
        $club   = $this->programme(['notify_tier_changes' => true]);
        $silver = $this->tier($club, ['level' => 1, 'name' => 'Silver', 'basis' => 'custom']);
        $gold   = $this->tier($club, ['level' => 2, 'name' => 'Gold', 'basis' => 'custom']);
        $kept   = $this->member($club, $this->customer);
        $copy   = $this->copy(['email' => 'copy@uddin.example']);
        $merged = $this->member($club, $copy);
        $this->postJson(self::MEMBERS."/{$kept}/tier", ['tier_id' => $silver, 'reason' => 'Regular'])->assertOk();
        $this->postJson(self::MEMBERS."/{$merged}/tier", ['tier_id' => $gold, 'reason' => 'Key account'])->assertOk();
        $this->postJson(self::MEMBERS."/{$merged}/suspend", ['reason' => 'Codes shared online'])->assertOk();
        $this->travelTo(Carbon::parse('2026-11-25 06:00:00', 'UTC'));
        $this->postJson('/api/v1/apps/loyalty/deactivate')->assertOk();
        Mail::fake();

        $this->merge($this->customer, $copy);

        $this->getJson(self::MEMBERS."/{$kept}")->assertOk()
            ->assertJsonPath('data.status', 'suspended')->assertJsonPath('data.status_reason', 'Codes shared online')
            ->assertJsonPath('data.tier', 'Gold')->assertJsonPath('data.tier_since', '2026-11-20')->assertJsonPath('data.tier_by_hand', true);
        $this->getJson(self::MEMBERS."/{$kept}/tier-changes")->assertOk()->assertJsonPath('data.0.reason', 'Member LM-00002, merged into it, had it');
        // No points to move: neither ledger has an entry of it.
        $this->assertSame([], $this->entries($kept));
        Mail::assertNothingQueued();
        Mail::assertNothingSent();

        // The other way round, the kept one's Gold stays, and so does its suspension.
        $third = $this->copy(['name' => 'Uddin & Sons']);
        $this->postJson('/api/v1/apps/loyalty/activate')->assertOk();
        $this->member($club, $third);
        $this->merge($this->customer, $third);
        $this->getJson(self::MEMBERS."/{$kept}")->assertOk()->assertJsonPath('data.status', 'suspended')->assertJsonPath('data.tier', 'Gold');
    }

    public function test_what_was_given_once_is_not_given_again_and_a_merge_after_a_merge_follows_on(): void
    {
        $club = $this->programme(['rules' => [['kind' => 'birthday', 'points' => 100], ['kind' => 'first_purchase', 'points' => 50]]]);
        $this->customer->update(['birthday_day' => 3, 'birthday_month' => 11]);
        $kept  = $this->member($club, $this->customer);
        $copy  = $this->copy(['birthday_day' => 3, 'birthday_month' => 11]);
        $third = $this->copy(['name' => 'Uddin & Sons']);
        $one   = $this->member($club, $copy);
        $two   = $this->member($club, $third);
        LoyaltyMembership::whereKey($kept)->update(['status' => LoyaltyMembership::SUSPENDED]);
        $this->artisan('loyalty:birthday-points')->expectsOutput('Gave birthday points to 1 loyalty member.')->assertSuccessful();
        LoyaltyMembership::whereKey($kept)->update(['status' => LoyaltyMembership::ACTIVE]);
        $sale = $this->sale($third);
        $this->assertSame([[100, 0, 0], [0, 79, 0]], [$this->points($one), $this->points($two)]);

        // The third into the copy, the copy into the one kept.
        $this->merge($copy, $third);
        $this->assertSame([100, 79, 0], $this->points($one));
        $this->merge($this->customer, $copy);
        $this->assertSame([100, 79, 0], $this->points($kept));
        $this->assertSame([$kept, $kept], LoyaltyMembership::whereKey([$one, $two])->pluck('merged_into_id')->all());

        // Their birthday was marked this year, and their first purchase made.
        $this->artisan('loyalty:birthday-points')->expectsOutput('Gave birthday points to 0 loyalty members.')->assertSuccessful();
        $this->sale($this->customer);
        $this->assertSame([100, 108, 0], $this->points($kept));

        // The third's sale, voided: its points taken back where they are now.
        $this->postJson("/api/v1/sales/invoices/{$sale}/void", ['reason' => 'Made twice'])->assertOk();
        $this->assertSame([100, 29, 0], $this->points($kept));
        $this->assertSame(['reversed', 0, -79, 'Its sale was voided', 'INV-00001'], $this->last($kept));
    }

    public function test_a_merged_ones_referral_code_goes_on_as_the_kept_ones(): void
    {
        $thanks = $this->postJson('/api/v1/loyalty/coupons', [
            'name' => 'Thanks Ten', 'code' => 'THANKS-10', 'discount_type' => 'percentage', 'discount_value' => 10, 'channels' => ['sales'], 'all_customers' => true, 'all_items' => true, 'status' => 'draft',
        ])->assertCreated()->json('data.id');
        $friends = $this->postJson('/api/v1/loyalty/referral-programmes', [
            'name' => 'Friends Bring Friends', 'referrer_reward' => 'coupon', 'referrer_coupon_id' => $thanks, 'referrer_valid_days' => 30,
            'referred_reward' => 'coupon', 'referred_coupon_id' => $thanks, 'referred_valid_days' => 14, 'qualification' => 'first_purchase', 'waiting_days' => 14, 'ends_on' => '2027-03-31',
        ])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/loyalty/referral-programmes/{$friends}/activate")->assertOk();
        $copy = $this->copy();
        $own  = $this->postJson('/api/v1/loyalty/referrers', ['contact_id' => $this->customer->id])->assertCreated()->json('data.code');
        $code = $this->postJson('/api/v1/loyalty/referrers', ['contact_id' => $copy->id])->assertCreated()->json('data.code');
        $this->sale($copy);
        $this->merge($this->customer, $copy);

        // Both codes stand, the kept one's its own.
        $this->assertSame([$own], DB::table('loyalty_referral_codes')->where('contact_id', $this->customer->id)->pluck('code')->all());

        $ask = fn (Contact $customer, string $code) => $this->postJson('/api/v1/sales/calculate', [...$this->invoice(['document_date' => '2026-11-20', 'contact_id' => $customer->id]), 'referral_code' => $code])->assertOk();

        // A friend gives the merged one's: the kept one referred them.
        $salma = $this->business->contacts()->create(['contact_type' => 'individual', 'role' => 'customer', 'name' => 'Salma Begum', 'email' => 'salma@example.test']);
        $ask($salma, $code)->assertJsonPath('data.referral.referrer', 'Uddin Traders');
        $this->sale($salma, ['referral_code' => $code]);
        $this->assertDatabaseHas('loyalty_referrals', ['code' => $code, 'referrer_contact_id' => $this->customer->id, 'referred_contact_id' => $salma->id]);

        // Their own code still - and no new customer, having bought as the one merged.
        $ask($this->customer, $code)->assertJsonPath('data.referral', null)->assertJsonPath('data.referral_refused', "This is Uddin Traders's own referral code: it is for the friends they refer.");
        $theirs = $this->postJson('/api/v1/loyalty/referrers', ['contact_id' => $salma->id])->assertCreated()->json('data.code');
        $ask($this->customer, $theirs)->assertJsonPath('data.referral_refused', 'Referral codes are for new customers: Uddin Traders has bought from you before.');
    }

    /** An active programme of Stars, a point for every 10 spent, from 1 Nov 2026 - with $more. */
    private function programme(array $more = []): int
    {
        $id = $this->postJson(self::PROGRAMMES, ['name' => 'Rewards Club', 'points_name' => 'Stars', 'earn_points' => 1, 'earn_per' => 10, 'starts_on' => '2026-11-01', ...$more])->assertCreated()->json('data.id');
        $this->postJson(self::PROGRAMMES."/{$id}/activate")->assertOk();

        return $id;
    }

    private function tier(int $programme, array $fields): int
    {
        return $this->postJson(self::PROGRAMMES."/{$programme}/tiers", ['multiplier' => 1, 'upgrade' => 'immediate', 'downgrade' => 'review', 'grace_days' => 30, 'status' => 'active', ...$fields])->assertCreated()->json('data.id');
    }

    /** Another copy of Uddin Traders, with $fields of its own. */
    private function copy(array $fields = []): Contact
    {
        return $this->business->contacts()->create(['contact_type' => 'business', 'role' => 'customer', 'name' => 'Uddin Trading', 'customer_payment_terms' => 30, 'billing_country' => 'BD', ...$fields]);
    }

    private function member(int $programme, Contact $contact): int
    {
        return $this->postJson(self::MEMBERS, ['programme_id' => $programme, 'contact_id' => $contact->id])->assertCreated()->json('data.id');
    }

    private function adjust(int $member, int $points): void
    {
        $this->postJson(self::MEMBERS."/{$member}/adjust", ['points' => $points, 'reason' => 'Welcome'])->assertSuccessful();
    }

    /** The base invoice of $contact's, dated 20 Nov 2026 unless told, and issued. */
    private function sale(Contact $contact, array $fields = []): int
    {
        return $this->issuedInvoice(['document_date' => '2026-11-20', 'contact_id' => $contact->id, ...$fields]);
    }

    private function merge(Contact $kept, Contact $merged): void
    {
        $this->postJson("/api/v1/contacts/{$kept->id}/merge", ['merged_id' => $merged->id])->assertOk();
    }

    /** $member's points: [available, pending, redeemed]. */
    private function points(int $member): array
    {
        $data = $this->getJson(self::MEMBERS."/{$member}")->assertOk()->json('data');

        return [$data['available_points'], $data['pending_points'], $data['redeemed_points']];
    }

    /** $member's entries, oldest first: [type, points, pending, reason, the sale's number]. */
    private function entries(int $member): array
    {
        return array_reverse(array_map(fn (array $entry) => [$entry['type'], $entry['points'], $entry['pending'], $entry['reason'], $entry['sale']['number'] ?? null],
            $this->getJson(self::MEMBERS."/{$member}/entries")->assertOk()->json('data')));
    }

    private function last(int $member): array
    {
        $entries = $this->entries($member);

        return end($entries);
    }

    private function settle(int $sales): void
    {
        $this->artisan('loyalty:settle-sale-points')->expectsOutput("Settled the loyalty points of {$sales} ".($sales === 1 ? 'sale' : 'sales').'.')->assertSuccessful();
    }

    /** What the reports on points total for the two months: earned, redeemed, expired and outstanding. */
    private function reported(): array
    {
        $range = 'range=custom&date_from=2026-11-01&date_to=2026-12-31';

        return array_map(fn (string $report) => $this->getJson("/api/v1/reports/{$report}?{$range}")->assertOk()->json('data.totals'),
            ['loyalty-points-earned', 'loyalty-points-redeemed', 'loyalty-points-expired', 'loyalty-outstanding-points']);
    }

    /** A credit note of invoice $id - lines are [invoice line id, quantity, price] - saved and issued. */
    private function issuedNote(int $id, array $lines): void
    {
        $note = $this->postJson("/api/v1/sales/invoices/{$id}/credit-notes", [
            'document_date' => '2026-12-04',
            'reason'        => 'Returned',
            'lines'         => array_map(fn (array $line) => ['source_line_id' => $line[0], 'quantity' => $line[1], 'unit_price' => $line[2]], $lines),
        ])->assertCreated()->json('data.id');

        $this->postJson("/api/v1/sales/credit-notes/{$note}/issue")->assertOk();
    }
}
