<?php

namespace Tests\Feature;

use App\Mail\RecordMail;
use App\Models\Shared\ActivityLog;
use App\Models\Shared\UserNotification;
use App\Models\User\Contact;
use App\Models\User\EcommerceOrder;
use App\Models\User\LoyaltyCoupon;
use App\Models\User\LoyaltyMembership;
use App\Models\User\LoyaltyPointEntry;
use App\Models\User\LoyaltyReferral;
use App\Models\User\LoyaltyReferralCode;
use App\Models\User\SalesDocument;
use App\Models\User\SalesPayment;
use App\Models\User\User;
use App\Models\User\WorkspaceMember;
use App\Support\FeatureCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\ChecksOutAStore;
use Tests\Concerns\HoldsFeaturesBack;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\RefersCustomers;
use Tests\Concerns\RunsAStorefront;
use Tests\Concerns\SignsInStoreCustomers;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 21 Phase H3c: referrals qualified and rewarded (21.28) - from the day
 * the purchase is paid in full, once the programme's days to wait have
 * passed in the business's own today: each side its code or its points,
 * once, told by e-mail; ruled out when the order is cancelled, its invoice
 * voided, or its purchase credited in full or worth too little, or the
 * referrer blocked; held for the business - to approve or rule out - when
 * it looks like one customer referring themself, or a reward cannot be
 * given; settled at once with no days to wait, and not while Loyalty is off.
 */
class LoyaltyReferralRewardsTest extends TestCase
{
    use ChecksOutAStore;
    use HoldsFeaturesBack;
    use OffersSalesLite;
    use RefersCustomers;
    use RefreshDatabase;
    use RunsAStorefront;
    use SignsInStoreCustomers;
    use SignsIntoBusinesses;

    private const REFERRALS = '/api/v1/loyalty/referrals';

    protected function setUp(): void
    {
        parent::setUp();

        $this->openReferrals();
    }

    public function test_both_sides_are_rewarded_once_the_days_to_wait_from_the_day_it_is_paid_in_full_have_passed(): void
    {
        $karim    = $this->verifiedCustomer();
        $code     = $this->codeOf($karim);
        $order    = $this->referredOrder($code, 'Salma Begum', 2);
        $referral = LoyaltyReferral::sole();

        // Placed, confirmed and paid in part: it is not waiting its days yet.
        $this->paid($order, '10.00');
        $this->assertNull($referral->fresh()->paid_on);
        $this->getJson(self::REFERRALS)->assertOk()->assertJsonPath('data.0.status', 'pending')->assertJsonPath('data.0.due_on', null);

        // Paid in full on 21 December, the last payment recorded two days on: its days run from the day it was paid.
        $this->travelTo('2026-12-23 09:00:00');
        $this->paid($order, '11.00', '2026-12-21');
        $this->getJson(self::REFERRALS)->assertOk()->assertJsonPath('data.0.due_on', '2027-01-04');
        $this->getJson(self::REFERRALS."/{$referral->id}")->assertOk()
            ->assertJsonPath('data.referrer_id', LoyaltyReferralCode::sole()->id)
            ->assertJsonPath('data.waiting_days', 14)
            ->assertJsonPath('data.paid_on', '2026-12-21')
            ->assertJsonPath('data.due_on', '2027-01-04')
            ->assertJsonPath('data.review', [])
            ->assertJsonPath('data.sides.referrer', ['promised' => 'A code for 10% off, lasting 30 days', 'obstacle' => null, 'code' => null, 'points' => null, 'note' => null])
            ->assertJsonPath('data.sides.referred.promised', 'A code for 10% off, lasting 14 days');

        $this->travelTo('2027-01-03 23:00:00');
        $this->settles(0);
        $this->assertSame(1, LoyaltyCoupon::count());

        // Its days passed: each side a code of their own on the coupon's terms, from that day, used once.
        $this->travelTo('2027-01-04 01:00:00');
        $this->settles(1);
        $referral = $referral->fresh();
        $theirs   = fn (string $side) => LoyaltyCoupon::findOrFail($referral->{"{$side}_coupon_id"});
        $this->assertSame(['rewarded', true, true, null], [$referral->status, $referral->qualified_at->eq(now()), $referral->rewarded_at->eq(now()), $referral->reason]);
        $this->assertSame(
            [[$referral->referrer_contact_id, '10.00', '2027-01-04', '2027-02-02', 1, 'active'], [$referral->referred_contact_id, '10.00', '2027-01-04', '2027-01-17', 1, 'active']],
            array_map(fn (string $side) => [$theirs($side)->contact_id, (string) $theirs($side)->discount_value, $theirs($side)->starts_on->toDateString(), $theirs($side)->ends_on->toDateString(), $theirs($side)->usage_limit, $theirs($side)->status], ['referrer', 'referred']),
        );
        $this->assertMatchesRegularExpression('/^THANKS-10-[A-HJ-NP-Z2-9]{8}$/', $theirs('referrer')->code);
        $this->assertTrue(ActivityLog::query()->where('description', "Rewarded referral {$code}: Salma Begum, referred by Karim Rahman")->exists());

        // Each told by e-mail, neither who the other is.
        Mail::assertQueued(RecordMail::class, 2);
        Mail::assertQueued(RecordMail::class, fn (RecordMail $mail) => $mail->hasTo('karim@example.test') && str_contains($mail->body, "Dear Karim Rahman,\n\nThank you for referring a friend.")
            && str_contains($mail->body, "10% off\nCode: {$theirs('referrer')->code}\n\nIt is yours alone, to use once, by 02 Feb 2027.") && ! str_contains($mail->body, 'Salma'));
        Mail::assertQueued(RecordMail::class, fn (RecordMail $mail) => $mail->hasTo('salma@example.test') && str_contains($mail->body, "Code: {$theirs('referred')->code}") && ! str_contains($mail->body, 'Karim'));

        // Once: another run gives nothing more.
        $this->settles(0);
        $this->assertSame(3, LoyaltyCoupon::count());

        // On its record, and on Karim's own page - his code ready, then used.
        $this->admin()->getJson(self::REFERRALS."/{$referral->id}")->assertOk()
            ->assertJsonPath('data.due_on', null)
            ->assertJsonPath('data.sides.referrer', ['promised' => null, 'obstacle' => null, 'code' => ['id' => $theirs('referrer')->id, 'code' => $theirs('referrer')->code, 'ends_on' => '2027-02-02', 'used' => false], 'points' => null, 'note' => null]);
        $mine = ['code' => $theirs('referrer')->code, 'gives' => '10% off', 'minimum' => null, 'currency' => 'USD', 'until' => '2027-02-02', 'state' => 'ready'];
        $this->asCustomer($karim)->getJson(self::STORE.'/account/referral')->assertOk()
            ->assertJsonPath('data.referred', 1)->assertJsonPath('data.rewarded', 1)->assertJsonPath('data.rewards', [$mine]);
        $this->place($this->cartWith(['ceramic-mug' => 1]), $this->order('12.20', ['discount_code' => $mine['code']]))->assertCreated();
        $this->getJson(self::STORE.'/account/referral')->assertOk()->assertJsonPath('data.rewards', [[...$mine, 'state' => 'used']]);

        // And on Salma's, once she signs up: hers, expired the day after its last.
        $this->travelTo('2027-01-18 09:00:00');
        $this->asCustomer($this->verifiedCustomer('salma@example.test', 'Salma Begum'))->getJson(self::STORE.'/account/referral')->assertOk()
            ->assertJsonPath('data.rewards.0.code', $theirs('referred')->code)->assertJsonPath('data.rewards.0.state', 'expired');
    }

    public function test_a_purchase_undone_or_too_small_and_a_blocked_referrer_rule_it_out(): void
    {
        $code = $this->codeOf($this->verifiedCustomer());

        // Cancelled before its invoice, and after: ruled out at once - and the friend may come by the code again.
        $order = $this->referredOrder($code, 'Salma Begum');
        $this->admin()->postJson(self::ORDERS."/{$order->id}/cancel", ['reason' => 'Asked to.'])->assertOk();
        $this->assertSame(['disqualified', 'Its order was cancelled.'], $this->standing());
        $order = $this->referredOrder($code, 'Salma Begum');
        $this->admin()->postJson(self::ORDERS."/{$order->id}/confirm")->assertOk();
        $this->postJson(self::ORDERS."/{$order->id}/cancel", ['reason' => 'Asked to.'])->assertOk();
        $this->assertSame(['disqualified', 'Its order was cancelled.'], $this->standing());
        $this->assertSame(2, LoyaltyReferral::count());
        $this->getJson(self::PROGRAMMES."/{$this->programme}")->assertOk();

        // Its payment reversed: it waits no more until it is paid again.
        $order = $this->paid($this->referredOrder($code, 'Rina Akter'));
        $this->assertSame('2026-12-19', LoyaltyReferral::latest('id')->first()->paid_on->toDateString());
        $this->postJson('/api/v1/sales/payments/'.SalesPayment::sole()->id.'/reverse', ['reason' => 'Bounced.'])->assertOk();
        $this->assertNull(LoyaltyReferral::latest('id')->first()->paid_on);
        $this->travelTo('2027-01-10 09:00:00');
        $this->settles(0);
        $this->paid($order);

        // Credited in full before it is due - its delivery kept: nothing is left of what it bought.
        $this->refund($order, 1, '8.00');
        $this->assertSame(['pending', null], $this->standing());
        $this->travelTo('2027-01-24 09:00:00');
        $this->settles(1);
        $this->assertSame(['disqualified', 'Its purchase was credited in full.'], $this->standing());

        // The programme asks for $20 before tax: 3 mugs are $24, and $16 once one is credited - delivery is not counted.
        $this->reprogrammed(['minimum_purchase' => '20.00']);
        $order = $this->paid($this->referredOrder($code, 'Tina Das', 3));
        $this->refund($order, 1, '8.00');
        $this->paid($this->referredOrder($code, 'Rafi Ahmed', 2, '203.0.113.6'));
        $this->travelTo('2027-02-07 09:00:00');
        $this->settles(2);
        $this->assertSame(
            [['disqualified', 'Its items come to USD 16.00 before tax, less than the USD 20.00 its programme asks for.'], ['disqualified', 'Its items come to USD 16.00 before tax, less than the USD 20.00 its programme asks for.']],
            LoyaltyReferral::latest('id')->take(2)->get()->map(fn (LoyaltyReferral $referral) => [$referral->status, $referral->reason])->all(),
        );
        $this->assertTrue(ActivityLog::query()->where('description', "Ruled out referral {$code} of Tina Das: Its items come to USD 16.00 before tax, less than the USD 20.00 its programme asks for.")->exists());

        // The referrer blocked while it waits.
        $this->paid($this->referredOrder($code, 'Mina Khan', 3, '203.0.113.7'));
        $this->admin()->postJson('/api/v1/loyalty/referrers/'.LoyaltyReferralCode::sole()->id.'/block', ['reason' => 'Posted on a coupon site'])->assertOk();
        $this->travelTo('2027-02-21 09:00:00');
        $this->settles(1);
        $this->assertSame(['disqualified', 'Its referrer is blocked.'], $this->standing());

        // No one was given anything, nor told.
        $this->assertSame(1, LoyaltyCoupon::count());
        Mail::assertNotQueued(RecordMail::class);
    }

    public function test_bonus_points_join_a_customer_to_their_programme_and_what_cannot_be_given_holds_it_for_review(): void
    {
        $club = $this->postJson('/api/v1/loyalty/programmes', ['name' => 'Friends Club', 'points_name' => 'Stars', 'earn_points' => 1, 'earn_per' => 10, 'starts_on' => '2026-12-01', 'expiry_months' => 12])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/loyalty/programmes/{$club}/activate")->assertOk();
        $this->reprogrammed([
            'referrer_reward' => 'points', 'referrer_coupon_id' => null, 'referrer_valid_days' => null, 'referrer_programme_id' => $club, 'referrer_points' => 100,
            'referred_reward' => 'points', 'referred_coupon_id' => null, 'referred_valid_days' => null, 'referred_programme_id' => $club, 'referred_points' => 50,
        ]);
        $code  = $this->codeOf($this->verifiedCustomer());
        $karim = Contact::where('email', 'karim@example.test')->sole();
        $this->admin()->postJson('/api/v1/loyalty/members', ['programme_id' => $club, 'contact_id' => $karim->id])->assertCreated();

        // Karim a member already; Salma joins for hers.
        $this->paid($this->referredOrder($code, 'Salma Begum'));
        $this->travelTo('2027-01-02 09:00:00');
        $this->settles(1);
        $salma = Contact::where('email', 'salma@example.test')->sole();
        $this->assertSame(
            [[$karim->id, 100, 'adjustment', 'referral', 'For referring a friend: Friends Bring Friends', '2028-01-02'], [$salma->id, 50, 'adjustment', 'referral', 'For coming by a friend\'s referral: Friends Bring Friends', '2028-01-02']],
            LoyaltyPointEntry::where('source', 'referral')->orderBy('id')->get()->map(fn (LoyaltyPointEntry $entry) => [$entry->contact_id, $entry->points, $entry->type, $entry->source, $entry->reason, $entry->expires_on->toDateString()])->all(),
        );
        $member = LoyaltyMembership::where('contact_id', $salma->id)->sole();
        $this->assertSame([50, 'active', '2027-01-02'], [$member->available_points, $member->status, $member->joined_on->toDateString()]);
        $this->assertTrue(ActivityLog::query()->where('description', "Added Salma Begum to loyalty programme Friends Club, as member {$member->number}")->exists());
        Mail::assertQueued(RecordMail::class, fn (RecordMail $mail) => $mail->hasTo('salma@example.test') && str_contains($mail->body, "50 bonus stars in Friends Club, as member {$member->number}."));
        $this->getJson(self::REFERRALS.'/'.LoyaltyReferral::sole()->id)->assertOk()
            ->assertJsonPath('data.sides.referred.points', ['points' => 50, 'name' => 'Stars', 'member' => ['id' => $member->id, 'number' => $member->number]]);

        // Karim suspended: the next is held, saying why - approved, Rina is given hers and Karim's is left out.
        $this->postJson('/api/v1/loyalty/members/'.LoyaltyMembership::where('contact_id', $karim->id)->value('id').'/suspend', ['reason' => 'Asked to'])->assertOk();
        $this->paid($this->referredOrder($code, 'Rina Akter', 1, '203.0.113.6'));
        $this->travelTo('2027-01-16 09:00:00');
        $this->settles(1);
        $held = LoyaltyReferral::latest('id')->first();
        $why  = "Karim Rahman's membership of Friends Club, ".LoyaltyMembership::where('contact_id', $karim->id)->value('number').', is suspended.';
        $this->assertSame(['qualified', [$why]], [$held->status, $held->review]);
        $this->getJson(self::REFERRALS.'?status=qualified')->assertOk()->assertJsonPath('pagination.total', 1);
        $this->getJson(self::REFERRALS."/{$held->id}")->assertOk()->assertJsonPath('data.review', [$why])
            ->assertJsonPath('data.sides.referrer.obstacle', $why)->assertJsonPath('data.sides.referrer.promised', '100 bonus stars')
            ->assertJsonPath('data.sides.referred.obstacle', null);
        $this->postJson(self::REFERRALS."/{$held->id}/approve")->assertOk()
            ->assertJsonPath('data.status', 'rewarded')->assertJsonPath('data.reviewed_by', trim("{$this->user->first_name} {$this->user->last_name}"))
            ->assertJsonPath('data.sides.referrer.note', $why)->assertJsonPath('data.sides.referrer.points', null)
            ->assertJsonPath('data.sides.referred.points.points', 50);

        // The club paused: neither side can be given theirs, so it cannot be approved until it is resumed.
        $this->paid($this->referredOrder($code, 'Tina Das', 1, '203.0.113.7'));
        $this->postJson("/api/v1/loyalty/programmes/{$club}/pause")->assertOk();
        $this->travelTo('2027-01-30 09:00:00');
        $this->settles(1);
        $held = LoyaltyReferral::latest('id')->first();
        $this->assertSame(['qualified', ['Friends Club gives no points now: it is paused.']], [$held->status, $held->review]);
        $this->postJson(self::REFERRALS."/{$held->id}/approve")->assertUnprocessable()->assertJsonValidationErrors(['status' => 'Friends Club gives no points now: it is paused. Put it right first, or rule the referral out.']);
        $this->postJson("/api/v1/loyalty/programmes/{$club}/resume")->assertOk();
        $this->postJson(self::REFERRALS."/{$held->id}/approve")->assertOk()->assertJsonPath('data.sides.referred.points.points', 50);
    }

    public function test_one_that_looks_like_a_customer_referring_themself_is_held_for_the_business_to_approve_or_rule_out(): void
    {
        $karim   = $this->verifiedCustomer();
        $code    = $this->codeOf($karim);
        $viewer  = $this->member(['loyalty.loyalty.view']);
        $manager = $this->member(['loyalty.loyalty.view', 'loyalty.referrals.manage']);

        // From one address: Salma, then Rina - and Tina from where Karim himself orders; and one whose e-mail is another form of his.
        $first = $this->paid($this->referredOrder($code, 'Salma Begum', 1, '203.0.113.5'));
        $this->paid($this->referredOrder($code, 'Rina Akter', 1, '203.0.113.5'));
        $this->asCustomer($karim)->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']);
        $this->place($this->cartWith(['ceramic-mug' => 1]), $this->order('13.00'))->assertCreated();
        $this->paid($this->referredOrder($code, 'Tina Das', 1, '203.0.113.9'));
        $this->paid($this->referredOrder($code, 'K Rahman', 1, '203.0.113.8', ['email' => 'karim+two@example.test']));

        $this->travelTo('2027-01-02 09:00:00');
        $this->settles(4);
        $this->assertSame([
            'Salma Begum' => ['qualified', ["It was ordered from the same address as another friend of Karim Rahman's, Rina Akter."]],
            'Rina Akter'  => ['qualified', ["It was ordered from the same address as another friend of Karim Rahman's, Salma Begum."]],
            'Tina Das'    => ['qualified', ['It was ordered from an address Karim Rahman orders from.']],
            'K Rahman'    => ['qualified', ["Its customer's e-mail is another form of Karim Rahman's."]],
        ], LoyaltyReferral::with('referred')->orderBy('id')->get()->mapWithKeys(fn (LoyaltyReferral $referral) => [$referral->referred->name => [$referral->status, $referral->review]])->all());
        $this->assertSame(1, LoyaltyCoupon::count());
        Mail::assertNotQueued(RecordMail::class);

        // Told to those who manage referrals, once - not to one who only sees Loyalty, who may look at it but not approve or rule it out.
        $ids  = LoyaltyReferral::orderBy('id')->pluck('id');
        $told = UserNotification::where('trigger', 'loyalty.referral_held')->orderBy('id')->get();
        $this->assertSame([$manager->id, 4], [$told->pluck('user_id')->unique()->sole(), $told->count()]);
        $this->assertSame(
            ['A referral to review: Tina Das, referred by Karim Rahman', 'It was ordered from an address Karim Rahman orders from.', "/loyalty/referrals/{$ids[2]}"],
            [$told[2]->title, $told[2]->body, $told[2]->link],
        );
        $this->settles(0);
        Sanctum::actingAs($viewer);
        $this->getJson(self::REFERRALS."/{$ids[0]}")->assertOk();
        $this->postJson(self::REFERRALS."/{$ids[0]}/approve")->assertForbidden();
        $this->postJson(self::REFERRALS."/{$ids[0]}/rule-out", ['reason' => 'No'])->assertForbidden();

        $this->admin()->postJson(self::REFERRALS."/{$ids[0]}/approve")->assertOk()->assertJsonPath('message', 'The referral is approved and its rewards are given.')
            ->assertJsonPath('data.status', 'rewarded')->assertJsonPath('data.sides.referrer.code.ends_on', '2027-01-31');
        $this->assertTrue(ActivityLog::query()->where('description', "Approved and rewarded referral {$code}: Salma Begum, referred by Karim Rahman")->where('user_id', $this->user->id)->exists());
        $this->postJson(self::REFERRALS."/{$ids[0]}/approve")->assertUnprocessable()->assertJsonValidationErrors(['status' => 'Only a referral held for review is approved.']);
        $this->postJson(self::REFERRALS."/{$ids[0]}/rule-out", ['reason' => 'Late'])->assertUnprocessable()->assertJsonValidationErrors(['status' => 'It is rewarded already.']);

        $this->postJson(self::REFERRALS."/{$ids[3]}/rule-out")->assertUnprocessable()->assertJsonValidationErrors(['reason' => 'Say why: it is kept with the referral.']);
        $this->postJson(self::REFERRALS."/{$ids[3]}/rule-out", ['reason' => ' Karim himself '])->assertOk()->assertJsonPath('message', 'The referral is ruled out.')
            ->assertJsonPath('data.status', 'disqualified')->assertJsonPath('data.reason', 'Karim himself')->assertJsonPath('data.reviewed_by', trim("{$this->user->first_name} {$this->user->last_name}"));
        $this->postJson(self::REFERRALS."/{$ids[3]}/rule-out", ['reason' => 'Again'])->assertUnprocessable()->assertJsonValidationErrors(['status' => 'It is ruled out already.']);

        // Held, its purchase no longer paid for, then credited in full: not approved.
        $this->postJson('/api/v1/sales/payments/'.SalesPayment::where('sales_document_id', LoyaltyReferral::find($ids[1])->sales_document_id)->value('id').'/reverse', ['reason' => 'Bounced.'])->assertOk();
        $this->postJson(self::REFERRALS."/{$ids[1]}/approve")->assertUnprocessable()->assertJsonValidationErrors(['status' => 'Its purchase is no longer paid in full: approve it once it is.']);
        $this->refund(EcommerceOrder::find(LoyaltyReferral::find($ids[2])->ecommerce_order_id), 1, '8.00');
        $this->postJson(self::REFERRALS."/{$ids[2]}/approve")->assertUnprocessable()->assertJsonValidationErrors(['status' => 'Its purchase was credited in full. Rule it out instead.']);

        // Another business's is not found; what was rewarded stays so, credited later.
        $this->getJson(self::REFERRALS.'/999')->assertNotFound();
        $this->refund($first->fresh(), 1, '8.00');
        $this->assertSame('rewarded', LoyaltyReferral::find($ids[0])->status);
    }

    public function test_held_back_by_izsuite_none_is_given_taken_or_rewarded_and_those_waiting_are_once_it_is_back(): void
    {
        $this->reprogrammed(['waiting_days' => 0, 'referred_reward' => 'none', 'referred_coupon_id' => null, 'referred_valid_days' => null]);
        $karim = $this->verifiedCustomer();
        $code  = $this->codeOf($karim);
        $order = $this->referredOrder($code, 'Salma Begum');
        $nadia = $this->verifiedCustomer('nadia@example.test', 'Nadia Islam');

        // Paid while it is off: the sale goes on, its referral waits.
        $this->holdBack(FeatureCatalog::REFERRALS);
        $this->paid($order);
        $this->settles(0);
        $this->assertSame(['pending', null], $this->standing());

        // In the store: no code made or taken, its field gone; the order goes on without one. The business's pages are closed.
        $this->asCustomer($nadia)->postJson(self::STORE.'/account/referral')->assertUnprocessable()->assertJsonValidationErrors(['code' => 'Referral codes are not being given just now.']);
        $this->asCustomer(null);
        $this->quote($this->cartWith(['ceramic-mug' => 1]), ['referral_code' => $code])->assertOk()
            ->assertJsonPath('data.checkout.referrals', false)->assertJsonPath('data.referral.problem', 'Referral codes are not being taken just now.');
        $this->referredOrder($code, 'Rina Akter', 1, '203.0.113.6');
        $this->assertSame(1, LoyaltyReferral::count());
        foreach ([self::REFERRALS, self::PROGRAMMES, '/api/v1/loyalty/referrers'] as $page) {
            $this->admin()->getJson($page)->assertForbidden()->assertJsonPath('message', FeatureCatalog::CLOSED);
        }
        $this->getJson('/api/v1/loyalty/coupons')->assertOk();

        $this->giveBack(FeatureCatalog::REFERRALS);
        $this->settles(1);
        $this->assertSame(['rewarded', null], $this->standing());
        $this->codeOf($nadia);
    }

    public function test_with_no_days_to_wait_it_is_settled_as_it_is_paid_and_not_while_loyalty_is_off(): void
    {
        $this->reprogrammed(['waiting_days' => 0, 'referred_reward' => 'none', 'referred_coupon_id' => null, 'referred_valid_days' => null]);
        $code = $this->codeOf($this->verifiedCustomer());

        $this->paid($this->referredOrder($code, 'Salma Begum'));
        $referral = LoyaltyReferral::sole();
        $this->assertSame(['rewarded', true, null, null], [$referral->status, $referral->referrer_coupon_id !== null, $referral->referred_coupon_id, $referral->referred_note]);
        Mail::assertQueued(RecordMail::class, 1);

        // Loyalty off: it waits - the sale goes on as it was - until Loyalty is on again; the programme ended meanwhile, it is still settled.
        $order = $this->referredOrder($code, 'Rina Akter', 1, '203.0.113.6');
        $this->admin()->postJson(self::PROGRAMMES."/{$this->programme}/end")->assertOk();
        $this->postJson('/api/v1/apps/loyalty/deactivate')->assertOk();
        $this->paid($order);
        $this->settles(0);
        $this->assertSame(['pending', null], $this->standing());
        $this->postJson('/api/v1/apps/loyalty/activate')->assertOk();
        $this->settles(1);
        $this->assertSame(['rewarded', null], $this->standing());

        // One whose invoice Sales voids is ruled out; and in the business's own today, east of UTC, the day comes sooner.
        $this->postJson(self::PROGRAMMES, [...$this->getJson(self::PROGRAMMES."/{$this->programme}")->json('data'), 'name' => 'Bring More', 'waiting_days' => 1])->assertCreated();
        $this->postJson(self::PROGRAMMES.'/'.($this->programme + 1).'/activate')->assertOk();
        $order = $this->referredOrder($code, 'Tina Das', 1, '203.0.113.7');
        $this->admin()->postJson(self::ORDERS."/{$order->id}/confirm")->assertOk();
        $this->postJson('/api/v1/sales/invoices/'.$order->fresh()->sales_document_id.'/void', ['reason' => 'Entered twice.'])->assertOk();
        $this->assertSame(['disqualified', 'Its invoice was voided.'], $this->standing());
        $this->paid($this->referredOrder($code, 'Rafi Ahmed', 1, '203.0.113.8'));
        $this->travelTo('2026-12-19 19:00:00');
        $this->settles(0);
        $this->business->businessSetting()->create([
            'user_id' => $this->user->id, 'business_name' => 'Main Business', 'language' => 'en', 'country' => 'BD', 'state' => 'Dhaka', 'email' => 'hello@main.test',
            'city'    => 'Dhaka', 'zip_code' => '1207', 'address_line_1' => 'Road 1', 'timezone' => 'Asia/Dhaka', 'stock_accounting_method' => 'fifo',
        ]);
        $this->settles(1);
        $this->assertSame(['rewarded', null], $this->standing());
    }

    /** A user of the business with $permissions. */
    private function member(array $permissions): User
    {
        $user = User::factory()->create();
        $role = $this->business->roles()->create(['name' => "Role {$user->id}", 'permissions' => $permissions]);
        $this->business->members()->create(['user_id' => $user->id, 'status' => 'active', 'role_id' => $role->id, 'location_access' => WorkspaceMember::ALL_LOCATIONS]);

        return $user;
    }

    /** The last referral's status, and why. */
    private function standing(): array
    {
        $referral = LoyaltyReferral::latest('id')->first();

        return [$referral->status, $referral->reason];
    }

    /** $quantity of $order's mugs refunded at $price each, by its payment method. */
    private function refund(EcommerceOrder $order, int $quantity, string $price): void
    {
        $line = SalesDocument::query()->findOrFail($order->sales_document_id)->lines->firstWhere('item_id', $this->items['Ceramic Mug']->id);

        $this->admin()->postJson(self::ORDERS."/{$order->id}/refunds", ['lines' => [['line' => $line->id, 'quantity' => $quantity, 'unit_price' => $price]], 'reason' => 'Chipped mug.', 'back' => 'method'])->assertOk();
    }
}
