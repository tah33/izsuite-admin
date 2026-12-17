<?php

namespace Tests\Feature;

use App\Models\Shared\ActivityLog;
use App\Models\User\LoyaltyMembership;
use App\Models\User\LoyaltyPointLot;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Models\User\WorkspaceMember;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\OffersLoyalty;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 21 Phase F2a: a member's points (21.22, 21.23) - adjusted by hand
 * with a reason, never below none, taken from the points that expire
 * soonest; expired on their day in the business's own today, and not while
 * Loyalty is off; given for birthdays once a year in the birthday month,
 * not while suspended or while the programme is paused.
 */
class LoyaltyPointsTest extends TestCase
{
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

        $this->seed(RoleSeeder::class);
        $this->offerLoyalty();

        // 06:00 in UTC is noon in Dhaka: the business's today is 20 Nov 2026.
        $this->travelTo(Carbon::parse('2026-11-20 06:00:00', 'UTC'));
        $this->user     = $this->signIn(User::factory()->create(['first_name' => 'Nadia', 'last_name' => 'Karim']));
        $this->business = $this->businessOf($this->user);
        $this->business->businessSetting()->create([
            'user_id' => $this->user->id, 'business_name' => 'Main Business', 'language' => 'en', 'country' => 'BD', 'state' => 'Dhaka', 'email' => 'hello@main.test',
            'city'    => 'Dhaka', 'zip_code' => '1207', 'address_line_1' => 'Road 1', 'timezone' => 'Asia/Dhaka', 'stock_accounting_method' => 'fifo',
        ]);

        $this->postJson('/api/v1/apps/loyalty/activate')->assertOk();
    }

    /** An active programme of Stars, a point for every 10 spent, from 1 Nov 2026 - with $more. */
    private function programme(array $more = []): int
    {
        $id = $this->postJson(self::PROGRAMMES, ['name' => 'Rewards Club', 'points_name' => 'Stars', 'earn_points' => 1, 'earn_per' => 10, 'starts_on' => '2026-11-01', ...$more])->assertCreated()->json('data.id');
        $this->postJson(self::PROGRAMMES."/{$id}/activate")->assertOk();

        return $id;
    }

    /** Customer $name, a member of $programme. */
    private function member(int $programme, string $name, array $more = []): int
    {
        $contact = $this->business->contacts()->create(['name' => $name, 'contact_type' => 'individual', ...$more])->id;

        return $this->postJson(self::MEMBERS, ['programme_id' => $programme, 'contact_id' => $contact])->assertCreated()->json('data.id');
    }

    private function adjust(int $member, int $points, string $reason): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(self::MEMBERS."/{$member}/adjust", ['points' => $points, 'reason' => $reason]);
    }

    /** What $member's lots have left, in the order they were made: together, its available points. */
    private function lotsLeft(int $member): array
    {
        return LoyaltyPointLot::query()->where('membership_id', $member)->orderBy('id')->pluck('remaining')->all();
    }

    public function test_points_are_adjusted_by_hand_with_a_reason_never_below_none_the_soonest_to_expire_first(): void
    {
        $amina = $this->member($this->programme(['expiry_months' => 6]), 'Amina Rahman');

        $this->postJson(self::MEMBERS."/{$amina}/adjust", [])->assertUnprocessable()
            ->assertJsonValidationErrors(['points' => 'Say how many points to add - or, with a minus, to take away.', 'reason' => 'Say why: it stays in the ledger.']);
        $this->adjust($amina, 0, 'Nothing')->assertUnprocessable()->assertJsonValidationErrors(['points' => 'Say how many points to add - or, with a minus, to take away.']);
        $this->adjust($amina, 2000000, 'Too many')->assertUnprocessable()->assertJsonValidationErrors(['points' => 'Adjust by 1,000,000 points at most.']);
        $this->adjust($amina, -10, 'Too few')->assertUnprocessable()->assertJsonValidationErrors(['points' => 'It has 0 Stars available: take away 0 at most.']);

        // Added: usable at once, expiring six months on.
        $this->adjust($amina, 100, 'Welcome gift')->assertOk()
            ->assertJsonPath('message', 'Points adjusted.')
            ->assertJsonPath('data.available_points', 100)
            ->assertJsonPath('data.next_expiry', ['points' => 100, 'on' => '2027-05-20']);

        $this->travelTo(Carbon::parse('2026-12-20 06:00:00', 'UTC'));
        $this->adjust($amina, 40, 'Sorry for the wait')->assertOk()->assertJsonPath('data.available_points', 140);

        // Taken away: from the points that expire soonest.
        $this->adjust($amina, -141, 'Correction')->assertUnprocessable()->assertJsonValidationErrors(['points' => 'It has 140 Stars available: take away 140 at most.']);
        $this->adjust($amina, -120, 'Correction')->assertOk()
            ->assertJsonPath('data.available_points', 20)
            ->assertJsonPath('data.next_expiry', ['points' => 20, 'on' => '2027-06-20']);
        $this->assertSame([0, 20], $this->lotsLeft($amina));

        $this->getJson(self::MEMBERS."/{$amina}/entries")->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.type', 'adjustment')
            ->assertJsonPath('data.0.points', -120)
            ->assertJsonPath('data.0.balance', 20)
            ->assertJsonPath('data.0.reason', 'Correction')
            ->assertJsonPath('data.0.expires_on', null)
            ->assertJsonPath('data.1.points', 40)
            ->assertJsonPath('data.1.balance', 140)
            ->assertJsonPath('data.1.expires_on', '2027-06-20')
            ->assertJsonPath('data.2.points', 100)
            ->assertJsonPath('data.2.occurred_on', '2026-11-20');

        $this->assertSame([
            "Adjusted loyalty member LM-00001's Stars by +100: Welcome gift",
            "Adjusted loyalty member LM-00001's Stars by +40: Sorry for the wait",
            "Adjusted loyalty member LM-00001's Stars by -120: Correction",
        ], ActivityLog::query()->where('model_type', LoyaltyMembership::class)->where('action', 'updated')->orderBy('id')->pluck('description')->all());

        // Under Adjust Loyalty Points alone; a closed membership's points change no more.
        $role   = $this->business->roles()->create(['name' => 'Points', 'permissions' => ['loyalty.loyalty.view', 'loyalty.points.adjust']]);
        $helper = User::factory()->create();
        $this->business->members()->create(['user_id' => $helper->id, 'status' => 'active', 'role_id' => $role->id, 'location_access' => WorkspaceMember::ALL_LOCATIONS]);
        Sanctum::actingAs($helper);
        $this->adjust($amina, 5, 'Birthday cake')->assertOk()->assertJsonPath('data.available_points', 25);

        Sanctum::actingAs($this->user);
        $this->postJson(self::MEMBERS."/{$amina}/close")->assertOk();
        $this->adjust($amina, 5, 'Late gift')->assertUnprocessable()->assertJsonValidationErrors(['points' => 'It is closed: its points no longer change.']);
    }

    public function test_points_expire_on_their_day_in_the_business_today_and_not_while_loyalty_is_off(): void
    {
        $amina = $this->member($this->programme(['expiry_months' => 1, 'rules' => [['kind' => 'joining', 'points' => 50]]]), 'Amina Rahman');

        $this->travelTo(Carbon::parse('2026-11-25 06:00:00', 'UTC'));
        $this->adjust($amina, 30, 'Gift')->assertOk();
        $this->travelTo(Carbon::parse('2026-11-26 06:00:00', 'UTC'));
        $this->adjust($amina, -20, 'Correction')->assertOk();
        $this->assertSame([30, 30], $this->lotsLeft($amina));

        // 23:00 on 19 Dec in Dhaka: not yet. Midnight: the joining points' day has come.
        $this->travelTo(Carbon::parse('2026-12-19 17:00:00', 'UTC'));
        $this->artisan('loyalty:expire-points')->expectsOutput('Expired 0 lots of loyalty points.')->assertSuccessful();
        $this->travelTo(Carbon::parse('2026-12-19 18:00:00', 'UTC'));
        $this->artisan('loyalty:expire-points')->expectsOutput('Expired 1 lot of loyalty points.')->assertSuccessful();

        $this->getJson(self::MEMBERS."/{$amina}")->assertOk()
            ->assertJsonPath('data.available_points', 30)
            ->assertJsonPath('data.expired_points', 30)
            ->assertJsonPath('data.next_expiry', ['points' => 30, 'on' => '2026-12-25']);
        $this->getJson(self::MEMBERS."/{$amina}/entries")->assertOk()
            ->assertJsonPath('data.0.type', 'expired')
            ->assertJsonPath('data.0.points', -30)
            ->assertJsonPath('data.0.balance', 30)
            ->assertJsonPath('data.0.occurred_on', '2026-12-20')
            ->assertJsonPath('data.0.expires_on', '2026-12-20')
            ->assertJsonPath('data.0.source', 'scheduler')
            ->assertJsonPath('data.0.by', null);
        $this->assertSame([0, 30], $this->lotsLeft($amina));

        // While Loyalty is off, none expire; on again, those whose day came meanwhile do.
        $this->postJson('/api/v1/apps/loyalty/deactivate')->assertOk();
        $this->travelTo(Carbon::parse('2026-12-28 06:00:00', 'UTC'));
        $this->artisan('loyalty:expire-points')->expectsOutput('Expired 0 lots of loyalty points.')->assertSuccessful();
        $this->getJson(self::MEMBERS."/{$amina}")->assertOk()->assertJsonPath('data.available_points', 30);

        $this->postJson('/api/v1/apps/loyalty/activate')->assertOk();
        $this->artisan('loyalty:expire-points')->expectsOutput('Expired 1 lot of loyalty points.')->assertSuccessful();
        $this->getJson(self::MEMBERS."/{$amina}")->assertOk()
            ->assertJsonPath('data.available_points', 0)
            ->assertJsonPath('data.expired_points', 60)
            ->assertJsonPath('data.next_expiry', null);
        $this->artisan('loyalty:expire-points')->expectsOutput('Expired 0 lots of loyalty points.')->assertSuccessful();
    }

    public function test_birthday_points_come_once_a_year_in_the_birthday_month(): void
    {
        $club   = $this->programme(['expiry_months' => 12, 'rules' => [['kind' => 'birthday', 'points' => 100]]]);
        $amina  = $this->member($club, 'Amina Rahman', ['birthday_day' => 3, 'birthday_month' => 11]);
        $rahim  = $this->member($club, 'Rahim Uddin', ['birthday_day' => 14, 'birthday_month' => 12]);
        $sumi   = $this->member($club, 'Sumi Akter', ['birthday_day' => 9, 'birthday_month' => 11]);
        $this->member($club, 'Bilal Hossain');
        $this->postJson(self::MEMBERS."/{$sumi}/suspend")->assertOk();

        // November: Amina's - Sumi is suspended - once.
        $this->artisan('loyalty:birthday-points')->expectsOutput('Gave birthday points to 1 loyalty member.')->assertSuccessful();
        $this->artisan('loyalty:birthday-points')->expectsOutput('Gave birthday points to 0 loyalty members.')->assertSuccessful();
        $this->getJson(self::MEMBERS."/{$amina}/entries")->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.type', 'earned')
            ->assertJsonPath('data.0.rule', 'birthday')
            ->assertJsonPath('data.0.points', 100)
            ->assertJsonPath('data.0.expires_on', '2027-11-20')
            ->assertJsonPath('data.0.source', 'scheduler');

        // December comes at midnight in Dhaka: 18:00 in UTC on 30 Nov.
        $this->travelTo(Carbon::parse('2026-11-30 17:59:00', 'UTC'));
        $this->artisan('loyalty:birthday-points')->expectsOutput('Gave birthday points to 0 loyalty members.')->assertSuccessful();
        $this->travelTo(Carbon::parse('2026-11-30 18:00:00', 'UTC'));
        $this->artisan('loyalty:birthday-points')->expectsOutput('Gave birthday points to 1 loyalty member.')->assertSuccessful();
        $this->getJson(self::MEMBERS."/{$rahim}")->assertOk()->assertJsonPath('data.available_points', 100);

        // The next November, Amina's again - not while the programme is paused.
        $this->travelTo(Carbon::parse('2027-11-02 06:00:00', 'UTC'));
        $this->postJson(self::PROGRAMMES."/{$club}/pause")->assertOk();
        $this->artisan('loyalty:birthday-points')->expectsOutput('Gave birthday points to 0 loyalty members.')->assertSuccessful();
        $this->postJson(self::PROGRAMMES."/{$club}/resume")->assertOk();
        $this->artisan('loyalty:birthday-points')->expectsOutput('Gave birthday points to 1 loyalty member.')->assertSuccessful();
        $this->getJson(self::MEMBERS."/{$amina}")->assertOk()->assertJsonPath('data.available_points', 200);
    }
}
