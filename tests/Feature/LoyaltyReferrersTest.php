<?php

namespace Tests\Feature;

use App\Models\Shared\ActivityLog;
use App\Models\User\LoyaltyReferralCode;
use App\Models\User\User;
use App\Models\User\Workspace;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\OffersLoyalty;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 21 Phase H3a: referrers (21.28) - a code of a customer's own, from
 * their first name, made by the business once for each customer; listed by
 * code or name, blocked or not, or one customer's (Phase H3b); blocked, and
 * why, and unblocked.
 */
class LoyaltyReferrersTest extends TestCase
{
    use OffersLoyalty;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const REFERRERS = '/api/v1/loyalty/referrers';

    private User $user;

    private Workspace $business;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->offerLoyalty();
        $this->travelTo(Carbon::parse('2026-12-19 06:00:00', 'UTC'));

        $this->user     = $this->signIn(User::factory()->create(['first_name' => 'Nadia', 'last_name' => 'Karim']));
        $this->business = $this->businessOf($this->user);
        $this->postJson('/api/v1/apps/loyalty/activate')->assertOk();
    }

    public function test_a_customer_is_given_a_code_of_their_own_then_listed_shown_blocked_and_unblocked(): void
    {
        $karim = $this->contact('Karim Rahman', ['email' => 'karim@example.test']);

        $id = $this->postJson(self::REFERRERS, ['contact_id' => $karim])->assertCreated()->assertJsonPath('message', 'Referral code made.')
            ->assertJsonPath('data.customer', ['id' => $karim, 'name' => 'Karim Rahman', 'email' => 'karim@example.test'])
            ->assertJsonPath('data.blocked', false)
            ->assertJsonPath('data.referred', 0)
            ->assertJsonPath('data.rewarded', 0)
            ->assertJsonPath('data.source', 'api')
            // No live store yet: no link.
            ->assertJsonPath('data.links', [])
            ->json('data.id');
        $code = LoyaltyReferralCode::find($id)->code;
        $this->assertMatchesRegularExpression('/^KARIM-[A-HJ-NP-Z2-9]{4}$/', $code);

        // One each; for customers alone.
        $this->postJson(self::REFERRERS, ['contact_id' => $karim])->assertUnprocessable()->assertJsonValidationErrors(['contact_id' => "Karim Rahman has a referral code already: {$code}."]);
        $this->postJson(self::REFERRERS, ['contact_id' => $this->contact('Uddin Traders', ['contact_type' => 'business', 'role' => 'supplier'])])->assertUnprocessable()->assertJsonValidationErrors(['contact_id' => 'Choose one of your customers.']);
        $this->postJson(self::REFERRERS, [])->assertUnprocessable()->assertJsonValidationErrors(['contact_id' => 'Choose the customer.']);

        // A name in other letters is written in plain ones; one with none gives REF.
        $rafiq = $this->postJson(self::REFERRERS, ['contact_id' => $this->contact('রফিক')])->assertCreated()->json('data.id');
        $this->assertMatchesRegularExpression('/^[A-Z]{1,8}-[A-HJ-NP-Z2-9]{4}$/', LoyaltyReferralCode::find($rafiq)->code);
        $rafiq = $this->postJson(self::REFERRERS, ['contact_id' => $this->contact('1971 Shop')])->assertCreated()->json('data.id');
        $this->assertMatchesRegularExpression('/^REF-[A-HJ-NP-Z2-9]{4}$/', LoyaltyReferralCode::find($rafiq)->code);

        // Listed, the newest first: by code or name.
        $this->getJson(self::REFERRERS)->assertOk()->assertJsonPath('pagination.total', 3)->assertJsonPath('data.2.code', $code);
        $this->getJson(self::REFERRERS.'?search=karim')->assertOk()->assertJsonPath('pagination.total', 1);
        $this->getJson(self::REFERRERS.'?search='.substr($code, -4))->assertOk()->assertJsonPath('data.0.id', $id);
        $this->getJson(self::REFERRERS."?contact_id={$karim}")->assertOk()->assertJsonPath('pagination.total', 1)->assertJsonPath('data.0.id', $id);
        $this->getJson(self::REFERRERS.'?contact_id=999999')->assertOk()->assertJsonPath('pagination.total', 0);

        // Blocked, and why: they refer no one more.
        $this->postJson(self::REFERRERS."/{$id}/block", [])->assertUnprocessable()->assertJsonValidationErrors(['reason' => 'Say why: it is kept with the code.']);
        $this->postJson(self::REFERRERS."/{$id}/block", ['reason' => ' Codes posted on a coupon site '])->assertOk()->assertJsonPath('message', 'Referrer blocked.')
            ->assertJsonPath('data.blocked', true)
            ->assertJsonPath('data.blocked_reason', 'Codes posted on a coupon site')
            ->assertJsonPath('data.blocked_by', 'Nadia Karim');
        $this->postJson(self::REFERRERS."/{$id}/block", ['reason' => 'Again'])->assertUnprocessable()->assertJsonValidationErrors(['status' => 'It is blocked already.']);
        $this->getJson(self::REFERRERS.'?blocked=1')->assertOk()->assertJsonPath('pagination.total', 1)->assertJsonPath('data.0.id', $id);
        $this->getJson(self::REFERRERS.'?blocked=0')->assertOk()->assertJsonPath('pagination.total', 2)->assertJsonPath('data.0.id', $rafiq);

        $this->postJson(self::REFERRERS."/{$id}/unblock")->assertOk()->assertJsonPath('message', 'Referrer unblocked.')
            ->assertJsonPath('data.blocked', false)->assertJsonPath('data.blocked_reason', null)->assertJsonPath('data.blocked_by', null);
        $this->postJson(self::REFERRERS."/{$id}/unblock")->assertUnprocessable()->assertJsonValidationErrors(['status' => 'It is not blocked.']);
        $this->getJson(self::REFERRERS.'/999999')->assertNotFound();

        foreach (["Made referral code {$code} for Karim Rahman", "Blocked referral code {$code} of Karim Rahman: Codes posted on a coupon site", "Unblocked referral code {$code} of Karim Rahman"] as $logged) {
            $this->assertTrue(ActivityLog::query()->where('description', $logged)->exists(), $logged);
        }
    }

    private function contact(string $name, array $more = []): int
    {
        return $this->business->contacts()->create(['name' => $name, 'contact_type' => 'individual', ...$more])->id;
    }
}
