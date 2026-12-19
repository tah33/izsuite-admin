<?php

namespace Tests\Feature;

use App\Models\Shared\ActivityLog;
use App\Models\User\LoyaltyCoupon;
use App\Models\User\LoyaltyReferralProgramme;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Models\User\WorkspaceMember;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\OffersLoyalty;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 21 Phase H3a: Loyalty's referral programmes (21.28) - added as drafts
 * with what each side is given, listed and found by where they stand
 * today, changed until they end; refused what does not fit; one active at
 * a time, one made active kept; counted by Loyalty's turn-off dialog; and
 * changed only by those who may.
 */
class LoyaltyReferralProgrammesTest extends TestCase
{
    use OffersLoyalty;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const PROGRAMMES = '/api/v1/loyalty/referral-programmes';

    private User $user;

    private Workspace $business;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->offerLoyalty();

        // 06:00 in UTC is noon in Dhaka: the business's today is 19 Dec 2026.
        $this->travelTo(Carbon::parse('2026-12-19 06:00:00', 'UTC'));
        $this->user     = $this->signIn(User::factory()->create(['first_name' => 'Nadia', 'last_name' => 'Karim']));
        $this->business = $this->businessOf($this->user);
        $this->business->forceFill(['base_currency' => 'USD'])->save();
        $this->business->businessSetting()->create([
            'user_id' => $this->user->id, 'business_name' => 'Main Business', 'language' => 'en', 'country' => 'BD', 'state' => 'Dhaka', 'email' => 'hello@main.test',
            'city'    => 'Dhaka', 'zip_code' => '1207', 'address_line_1' => 'Road 1', 'timezone' => 'Asia/Dhaka', 'stock_accounting_method' => 'fifo',
        ]);

        $this->postJson('/api/v1/apps/loyalty/activate')->assertOk();
    }

    public function test_a_programme_is_added_as_a_draft_then_listed_shown_and_changed(): void
    {
        $thanks = $this->coupon('Thank You Ten', 'THANKS-10');
        $club   = $this->loyaltyProgramme('Rewards Club');

        $id = $this->programme([
            'name' => '  Give Ten, Get Points ', 'referred_reward' => 'points', 'referred_programme_id' => $club, 'referred_points' => 200,
            'minimum_purchase' => 50, 'per_referrer_limit' => 5, 'total_limit' => 100, 'starts_on' => '2026-12-20', 'ends_on' => '2027-03-31',
        ])->assertCreated()->assertJsonPath('message', 'Referral programme added.')
            ->assertJsonPath('data.name', 'Give Ten, Get Points')
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.referrer_reward', 'coupon')
            ->assertJsonPath('data.referrer_coupon_id', $thanks)
            ->assertJsonPath('data.referrer_coupon', ['name' => 'Thank You Ten', 'code' => 'THANKS-10', 'status' => 'draft'])
            ->assertJsonPath('data.referrer_valid_days', 30)
            ->assertJsonPath('data.referrer_programme', null)
            ->assertJsonPath('data.referred_reward', 'points')
            ->assertJsonPath('data.referred_programme', ['name' => 'Rewards Club', 'points_name' => 'Stars', 'status' => 'active'])
            ->assertJsonPath('data.referred_points', 200)
            ->assertJsonPath('data.referred_coupon_id', null)
            ->assertJsonPath('data.qualification', 'first_purchase')
            ->assertJsonPath('data.minimum_purchase', '50.00')
            ->assertJsonPath('data.waiting_days', 14)
            ->assertJsonPath('data.per_referrer_limit', 5)
            ->assertJsonPath('data.total_limit', 100)
            ->assertJsonPath('data.activated', false)
            ->assertJsonPath('data.created_by', 'Nadia Karim')
            ->json('data.id');

        // Listed by name and where it stands.
        $this->getJson(self::PROGRAMMES)->assertOk()->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0', ['id' => $id, 'name' => 'Give Ten, Get Points', 'referrer_reward' => 'coupon', 'referred_reward' => 'points', 'waiting_days' => 14, 'starts_on' => '2026-12-20', 'ends_on' => '2027-03-31', 'status' => 'draft', 'referrals' => 0]);
        $this->getJson(self::PROGRAMMES.'?status=draft&search=give')->assertOk()->assertJsonPath('pagination.total', 1);
        $this->getJson(self::PROGRAMMES.'?status=active')->assertOk()->assertJsonPath('pagination.total', 0);

        // What its form offers: the coupons whose terms a code takes - not one customer's own - and the programmes giving points.
        LoyaltyCoupon::query()->forceCreate(['workspace_id' => $this->business->id, 'name' => 'Rina\'s code', 'code' => 'RW-ABCDEFGH', 'discount_type' => 'amount', 'discount_value' => 5, 'channels' => ['sales'], 'all_customers' => false, 'contact_id' => $this->customer('Rina Akter'), 'all_items' => true, 'status' => 'active']);
        $this->getJson(self::PROGRAMMES.'/options')->assertOk()
            ->assertJsonPath('data.rewards', [['value' => 'none', 'label' => 'Nothing'], ['value' => 'coupon', 'label' => 'A Code of Their Own'], ['value' => 'points', 'label' => 'Bonus Points']])
            ->assertJsonPath('data.qualifications', [['value' => 'first_purchase', 'label' => 'First Purchase, Paid in Full']])
            ->assertJsonPath('data.coupons', [['id' => $thanks, 'name' => 'Thank You Ten', 'code' => 'THANKS-10', 'status' => 'draft']])
            ->assertJsonPath('data.programmes', [['id' => $club, 'name' => 'Rewards Club', 'points_name' => 'Stars', 'status' => 'active']]);

        // Changed: the referrer given points too, no least purchase, a week to wait.
        $this->putJson(self::PROGRAMMES."/{$id}", $this->fields([
            'name' => 'Friends Bring Friends', 'referrer_reward' => 'points', 'referrer_programme_id' => $club, 'referrer_points' => 100, 'waiting_days' => 7,
        ]))->assertOk()->assertJsonPath('message', 'Referral programme saved.')
            ->assertJsonPath('data.name', 'Friends Bring Friends')
            ->assertJsonPath('data.referrer_reward', 'points')
            ->assertJsonPath('data.referrer_coupon_id', null)
            ->assertJsonPath('data.referrer_valid_days', null)
            ->assertJsonPath('data.referrer_points', 100)
            ->assertJsonPath('data.referred_reward', 'none')
            ->assertJsonPath('data.minimum_purchase', null)
            ->assertJsonPath('data.waiting_days', 7);

        $this->assertTrue(ActivityLog::query()->where('description', 'Added referral programme Give Ten, Get Points')->exists());
        $this->assertTrue(ActivityLog::query()->where('description', 'Changed referral programme Friends Bring Friends')->exists());
    }

    public function test_what_does_not_fit_is_refused(): void
    {
        $this->postJson(self::PROGRAMMES, [])->assertUnprocessable()->assertJsonValidationErrors([
            'name' => 'Give it a name.', 'waiting_days' => 'Say how many days to wait after the purchase is paid: 0 for none.',
        ]);
        $this->programme(['referrer_coupon_id' => null, 'referred_reward' => 'points'])->assertUnprocessable()->assertJsonValidationErrors([
            'referrer_coupon_id' => 'Choose the coupon whose terms the code gives.', 'referred_programme_id' => 'Choose the loyalty programme.', 'referred_points' => 'Say how many points it gives.',
        ]);
        $this->programme(['referrer_valid_days' => 0, 'waiting_days' => 400, 'ends_on' => '2026-12-01', 'starts_on' => '2026-12-10'])->assertUnprocessable()->assertJsonValidationErrors([
            'referrer_valid_days' => 'The code lasts at least 1 day.', 'waiting_days' => 'Wait 365 days at most.', 'ends_on' => 'Its last day comes on or after its first.',
        ]);

        // A coupon of one customer's own, or of another business, and a programme that has ended are not given.
        $own   = LoyaltyCoupon::query()->forceCreate(['workspace_id' => $this->business->id, 'name' => 'Rina\'s code', 'code' => 'RW-ABCDEFGH', 'discount_type' => 'amount', 'discount_value' => 5, 'channels' => ['sales'], 'all_customers' => false, 'contact_id' => $this->customer('Rina Akter'), 'all_items' => true, 'status' => 'active'])->id;
        $ended = $this->loyaltyProgramme('Old Club');
        $this->postJson("/api/v1/loyalty/programmes/{$ended}/end")->assertOk();
        $this->programme(['referrer_coupon_id' => $own, 'referred_reward' => 'points', 'referred_programme_id' => $ended, 'referred_points' => 10])->assertUnprocessable()->assertJsonValidationErrors([
            'referrer_coupon_id' => 'Choose one of your coupons that is not disabled.', 'referred_programme_id' => 'Choose one of your loyalty programmes that has not ended.',
        ]);

        // One referrer allowed no more referrals than the programme takes in all.
        $this->programme(['per_referrer_limit' => 10, 'total_limit' => 5])->assertUnprocessable()->assertJsonValidationErrors([
            'per_referrer_limit' => 'Allow one referrer no more referrals than the programme takes in all.',
        ]);

        $this->assertSame(0, LoyaltyReferralProgramme::count());
    }

    public function test_one_programme_is_active_at_a_time_and_one_made_active_is_kept(): void
    {
        // Giving no one anything, it is not made active.
        $quiet = $this->programme(['name' => 'Quiet', 'referrer_reward' => 'none'])->assertCreated()->json('data.id');
        $this->postJson(self::PROGRAMMES."/{$quiet}/activate")->assertUnprocessable()->assertJsonValidationErrors(['referrer_reward' => 'Give the referrer, or the new customer, something first.']);
        $this->deleteJson(self::PROGRAMMES."/{$quiet}")->assertOk()->assertJsonPath('message', 'Referral programme deleted.');

        // Its coupon disabled since, it is not made active either.
        $spring = $this->programme(['name' => 'Spring'])->assertCreated()->json('data.id');
        LoyaltyCoupon::query()->where('code', 'THANKS-10')->update(['status' => LoyaltyCoupon::DISABLED]);
        $this->postJson(self::PROGRAMMES."/{$spring}/activate")->assertUnprocessable()->assertJsonValidationErrors(['referrer_coupon_id' => 'Its coupon, Thank You Ten, is disabled: choose another.']);
        LoyaltyCoupon::query()->where('code', 'THANKS-10')->update(['status' => LoyaltyCoupon::DRAFT]);

        $this->postJson(self::PROGRAMMES."/{$spring}/activate")->assertOk()->assertJsonPath('message', 'Referral programme made active.')
            ->assertJsonPath('data.status', 'active')->assertJsonPath('data.activated', true);

        // Another is not made active while it is; one made active is kept.
        $summer = $this->programme(['name' => 'Summer'])->assertCreated()->json('data.id');
        $this->postJson(self::PROGRAMMES."/{$summer}/activate")->assertUnprocessable()->assertJsonValidationErrors(['status' => 'Referral programme Spring is active: end it first - one takes referrals at a time.']);
        $this->deleteJson(self::PROGRAMMES."/{$spring}")->assertUnprocessable()->assertJsonValidationErrors(['status' => 'It was active: it is kept, with its referrals. End it instead.']);

        // Paused, another may be active - and it is not resumed while that one is.
        $this->postJson(self::PROGRAMMES."/{$spring}/pause")->assertOk()->assertJsonPath('data.status', 'paused');
        $this->postJson(self::PROGRAMMES."/{$summer}/activate")->assertOk();
        $this->postJson(self::PROGRAMMES."/{$spring}/resume")->assertUnprocessable()->assertJsonValidationErrors(['status' => 'Referral programme Summer is active: end it first - one takes referrals at a time.']);
        $this->postJson(self::PROGRAMMES."/{$spring}/end")->assertOk()->assertJsonPath('data.status', 'ended');
        $this->putJson(self::PROGRAMMES."/{$spring}", $this->fields())->assertUnprocessable()->assertJsonValidationErrors(['status' => 'It has ended: it is kept as it was.']);
        $this->postJson(self::PROGRAMMES."/{$spring}/resume")->assertUnprocessable()->assertJsonValidationErrors(['status' => 'Only a paused programme is resumed.']);

        // Active past its last day, it shows as over - and is ended as another is made active.
        LoyaltyReferralProgramme::query()->whereKey($summer)->update(['ends_on' => '2026-12-18']);
        $this->getJson(self::PROGRAMMES."/{$summer}")->assertOk()->assertJsonPath('data.status', 'over')->assertJsonPath('data.saved_status', 'active');
        $this->getJson(self::PROGRAMMES.'?status=over')->assertOk()->assertJsonPath('pagination.total', 1);
        $autumn = $this->programme(['name' => 'Autumn'])->assertCreated()->json('data.id');
        $this->postJson(self::PROGRAMMES."/{$autumn}/activate")->assertOk()->assertJsonPath('data.status', 'active');
        $this->assertSame('ended', LoyaltyReferralProgramme::find($summer)->status);

        // While active, its reward is not taken away from both sides.
        $this->putJson(self::PROGRAMMES."/{$autumn}", $this->fields(['name' => 'Autumn', 'referrer_reward' => 'none']))->assertUnprocessable()
            ->assertJsonValidationErrors(['referrer_reward' => 'Give the referrer, or the new customer, something first.']);

        // A programme to start later shows as scheduled.
        LoyaltyReferralProgramme::query()->whereKey($autumn)->update(['starts_on' => '2026-12-25']);
        $this->getJson(self::PROGRAMMES.'?status=scheduled')->assertOk()->assertJsonPath('pagination.total', 1)->assertJsonPath('data.0.name', 'Autumn');

        $this->assertContains('Ended referral programme Summer, its last day passed, as Autumn was made active', ActivityLog::query()->pluck('description')->all());
    }

    public function test_loyaltys_turn_off_dialog_counts_its_active_referral_programmes(): void
    {
        $id = $this->programme()->assertCreated()->json('data.id');
        $this->postJson(self::PROGRAMMES."/{$id}/activate")->assertOk();

        $this->getJson('/api/v1/apps/loyalty/deactivation')->assertOk()->assertJsonPath('data.stops', [
            'Active referral programmes: 1. They take no referrals until it is on again; those taken wait.',
        ]);
    }

    public function test_programmes_are_seen_with_loyalty_and_changed_only_with_manage_referrals(): void
    {
        $id = $this->programme()->assertCreated()->json('data.id');

        Sanctum::actingAs($this->member(['loyalty.loyalty.view']));
        $this->getJson(self::PROGRAMMES)->assertOk()->assertJsonPath('pagination.total', 1);
        $this->getJson(self::PROGRAMMES."/{$id}")->assertOk();
        $this->getJson(self::PROGRAMMES.'/options')->assertOk();
        $this->getJson('/api/v1/loyalty/referrers')->assertOk();
        $this->getJson('/api/v1/loyalty/referrals')->assertOk();
        $this->programme(['name' => 'Mine'])->assertForbidden();
        $this->putJson(self::PROGRAMMES."/{$id}", $this->fields())->assertForbidden();
        $this->postJson(self::PROGRAMMES."/{$id}/activate")->assertForbidden();
        $this->deleteJson(self::PROGRAMMES."/{$id}")->assertForbidden();
        $this->postJson('/api/v1/loyalty/referrers', ['contact_id' => $this->customer('Karim Rahman')])->assertForbidden();

        Sanctum::actingAs($this->member(['loyalty.loyalty.view', 'loyalty.referrals.manage']));
        $this->programme(['name' => 'Mine'])->assertCreated();

        Sanctum::actingAs($this->member(['sales.invoices.view']));
        $this->getJson(self::PROGRAMMES)->assertForbidden();
    }

    /** A programme's fields: the referrer given a code on Thank You Ten's terms for 30 days, the new customer nothing - with $more. */
    private function fields(array $more = []): array
    {
        $thanks = LoyaltyCoupon::query()->where('code', 'THANKS-10')->value('id') ?? $this->coupon('Thank You Ten', 'THANKS-10');

        return [
            'name' => 'Give Ten', 'referrer_reward' => 'coupon', 'referrer_coupon_id' => $thanks, 'referrer_valid_days' => 30, 'referred_reward' => 'none',
            'qualification' => 'first_purchase', 'waiting_days' => 14, ...$more,
        ];
    }

    private function programme(array $more = []): TestResponse
    {
        return $this->postJson(self::PROGRAMMES, $this->fields($more));
    }

    /** A draft coupon taking 10% off a sale - the terms a code is given on. */
    private function coupon(string $name, string $code): int
    {
        return $this->postJson('/api/v1/loyalty/coupons', [
            'name' => $name, 'code' => $code, 'discount_type' => 'percentage', 'discount_value' => 10, 'channels' => ['sales'], 'all_customers' => true, 'all_items' => true, 'status' => 'draft',
        ])->assertCreated()->json('data.id');
    }

    private function loyaltyProgramme(string $name): int
    {
        $id = $this->postJson('/api/v1/loyalty/programmes', ['name' => $name, 'points_name' => 'Stars', 'earn_points' => 1, 'earn_per' => 10, 'starts_on' => '2026-12-01'])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/loyalty/programmes/{$id}/activate")->assertOk();

        return $id;
    }

    private function customer(string $name): int
    {
        return $this->business->contacts()->create(['name' => $name, 'contact_type' => 'individual'])->id;
    }

    /** A member of the business with a role of $permissions, at every location. */
    private function member(array $permissions): User
    {
        $user = User::factory()->create(['first_name' => 'Rafi', 'last_name' => 'Ahmed']);
        $role = $this->business->roles()->create(['name' => 'Role '.$user->id, 'permissions' => $permissions]);
        $this->business->members()->create(['user_id' => $user->id, 'status' => 'active', 'role_id' => $role->id, 'location_access' => WorkspaceMember::ALL_LOCATIONS]);

        return $user;
    }
}
