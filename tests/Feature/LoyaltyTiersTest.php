<?php

namespace Tests\Feature;

use App\Models\Shared\ActivityLog;
use App\Models\User\LoyaltyMembership;
use App\Models\User\LoyaltyProgramme;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Models\User\WorkspaceMember;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\MakesSalesDocuments;
use Tests\Concerns\OffersLoyalty;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 21 Phase F3a: loyalty tiers (21.25) - a programme's, ten at most,
 * each at a level and of a name of its own, qualified for by spending,
 * points, purchases, subscriptions or a user's approval; read under View
 * Loyalty, changed under Manage Loyalty Programmes by those who may change
 * the programme, until it ends; deleted only if no member ever held them.
 * A member's tier on their page and in the list, set by hand with a reason
 * under Manage Loyalty Members, and its changes kept.
 */
class LoyaltyTiersTest extends TestCase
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

    /** An active programme of Stars, a point for every 10 spent, from 1 Nov 2026 - with $more. */
    private function programme(array $more = []): int
    {
        $id = $this->postJson(self::PROGRAMMES, ['name' => 'Rewards Club', 'points_name' => 'Stars', 'earn_points' => 1, 'earn_per' => 10, 'starts_on' => '2026-11-01', ...$more])->assertCreated()->json('data.id');
        $this->postJson(self::PROGRAMMES."/{$id}/activate")->assertOk();

        return $id;
    }

    /** Silver - 500 spent in 12 months, half as many points again, reached at once, lost after 30 days - added to $programme, with $fields. */
    private function tier(int $programme, array $fields = []): TestResponse
    {
        return $this->postJson(self::PROGRAMMES."/{$programme}/tiers", $this->fields($fields));
    }

    private function fields(array $fields = []): array
    {
        return [
            'level'      => 1, 'name' => 'Silver', 'basis' => 'spending', 'threshold' => 500, 'period_months' => 12, 'multiplier' => 1.5,
            'upgrade'    => 'immediate', 'downgrade' => 'review', 'grace_days' => 30, 'benefits' => 'Free delivery', 'status' => 'active', ...$fields,
        ];
    }

    private function tiers(int $programme): array
    {
        return $this->getJson(self::PROGRAMMES."/{$programme}/tiers")->assertOk()->json('data');
    }

    /** $member's tier changes, the latest first: [from, to, direction, reason, day, by, source]. */
    private function changes(int $member): array
    {
        return array_map(fn (array $change) => [$change['from'], $change['to'], $change['direction'], $change['reason'], $change['occurred_on'], $change['by'], $change['source']],
            $this->getJson(self::MEMBERS."/{$member}/tier-changes")->assertOk()->json('data'));
    }

    public function test_a_programmes_tiers_are_added_listed_changed_and_deleted_each_at_a_level_and_of_a_name_of_its_own(): void
    {
        $club = $this->programme();
        $gold = $this->tier($club, ['level' => 2, 'name' => 'Gold', 'threshold' => 1500, 'period_months' => null, 'multiplier' => 2, 'upgrade' => 'monthly', 'downgrade' => 'never', 'grace_days' => null, 'benefits' => null])
            ->assertCreated()->assertJsonPath('message', 'Tier added.')->json('data.id');
        $silver = $this->tier($club)->assertCreated()->json('data.id');

        // Listed by level, each with what qualifies for it and how many hold it.
        $this->assertSame([
            ['id' => $silver, 'level' => 1, 'name' => 'Silver', 'basis' => 'spending', 'threshold' => '500.00', 'period_months' => 12, 'multiplier' => '1.50', 'upgrade' => 'immediate', 'downgrade' => 'review', 'grace_days' => 30, 'benefits' => 'Free delivery', 'status' => 'active', 'members' => 0],
            ['id' => $gold, 'level' => 2, 'name' => 'Gold', 'basis' => 'spending', 'threshold' => '1500.00', 'period_months' => null, 'multiplier' => '2.00', 'upgrade' => 'monthly', 'downgrade' => 'never', 'grace_days' => 0, 'benefits' => null, 'status' => 'active', 'members' => 0],
        ], $this->tiers($club));

        // A level and a name of its own - the name, case aside.
        $this->tier($club, ['name' => 'Platinum'])->assertUnprocessable()->assertJsonValidationErrors(['level' => "Level 1 is Silver's: choose another."]);
        $this->tier($club, ['level' => 3, 'name' => 'GOLD'])->assertUnprocessable()->assertJsonValidationErrors(['name' => 'This programme has a tier of that name already.']);

        // What qualifies for it, by its basis: a count is whole, a subscription one at least; a user's approval needs neither an amount nor a period.
        $this->tier($club, ['level' => 3, 'name' => 'Frequent', 'basis' => 'purchases', 'threshold' => 2.5])->assertUnprocessable()->assertJsonValidationErrors(['threshold' => 'Use a whole number.']);
        $this->tier($club, ['level' => 3, 'name' => 'Subscriber', 'basis' => 'subscription', 'threshold' => 0])->assertUnprocessable()->assertJsonValidationErrors(['threshold' => 'Say how many subscriptions they keep running - one at least.']);
        $this->tier($club, ['level' => 3, 'name' => 'Big Spender', 'threshold' => null])->assertUnprocessable()->assertJsonValidationErrors(['threshold' => 'Say how much qualifies a member for it.']);
        $this->tier($club, ['level' => 11, 'name' => 'Diamond', 'basis' => 'visits', 'multiplier' => 0.5, 'upgrade' => 'weekly', 'status' => 'gone'])->assertUnprocessable()
            ->assertJsonValidationErrors(['level', 'basis', 'multiplier', 'upgrade', 'status']);
        $vip = $this->tier($club, ['level' => 3, 'name' => 'VIP', 'basis' => 'custom', 'threshold' => 999, 'period_months' => 6])->assertCreated()->json('data');
        $this->assertSame(['0.00', null], [$vip['threshold'], $vip['period_months']]);

        $subscriber = $this->tier($club, ['level' => 4, 'name' => 'Subscriber', 'basis' => 'subscription', 'threshold' => 1])->assertCreated()->json('data');
        $this->assertSame(['1.00', null], [$subscriber['threshold'], $subscriber['period_months']]);

        // Changed - every field each time - and deleted while no member holds it, nor did.
        $this->putJson(self::TIERS."/{$gold}", $this->fields(['level' => 2, 'name' => 'Gold', 'threshold' => 2000, 'status' => 'inactive']))->assertOk()
            ->assertJsonPath('message', 'Tier saved.')->assertJsonPath('data.threshold', '2000.00')->assertJsonPath('data.status', 'inactive');
        $this->putJson(self::TIERS."/{$gold}", $this->fields(['level' => 2]))->assertUnprocessable()->assertJsonValidationErrors(['name' => 'This programme has a tier of that name already.']);
        $this->deleteJson(self::TIERS."/{$vip['id']}")->assertOk()->assertJsonPath('message', 'Tier deleted.');
        $this->deleteJson(self::TIERS."/{$subscriber['id']}")->assertOk();
        $this->assertSame(['Silver', 'Gold'], array_column($this->tiers($club), 'name'));

        // Ten at most.
        foreach (range(3, 10) as $level) {
            $this->tier($club, ['level' => $level, 'name' => "Tier {$level}"])->assertCreated();
        }

        $this->tier($club, ['level' => 10, 'name' => 'Eleventh'])->assertUnprocessable()->assertJsonValidationErrors(['level' => 'A programme has 10 tiers at most.']);

        // Once it ends, they are kept as they were.
        $this->postJson(self::PROGRAMMES."/{$club}/end")->assertOk();
        $this->putJson(self::TIERS."/{$silver}", $this->fields(['threshold' => 600]))->assertUnprocessable()->assertJsonValidationErrors(['status' => 'It is ended: it is kept as it was.']);
        $this->deleteJson(self::TIERS."/{$silver}")->assertUnprocessable();

        $this->assertSame([
            'Added tier Gold to loyalty programme Rewards Club',
            'Added tier Silver to loyalty programme Rewards Club',
            'Added tier VIP to loyalty programme Rewards Club',
            'Added tier Subscriber to loyalty programme Rewards Club',
            'Changed tier Gold of loyalty programme Rewards Club',
            'Deleted tier VIP of loyalty programme Rewards Club',
            'Deleted tier Subscriber of loyalty programme Rewards Club',
        ], ActivityLog::query()->where('model_type', LoyaltyProgramme::class)->where('description', 'like', '%tier%')->orderBy('id')->limit(7)->pluck('description')->all());
    }

    public function test_tiers_are_read_under_view_loyalty_and_changed_under_manage_programmes_by_those_who_may_change_the_programme(): void
    {
        $dhaka      = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Dhaka Shop', 'code' => 'DHK']);
        $chittagong = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Chittagong Shop', 'code' => 'CTG']);
        $everywhere = $this->programme();
        $local      = $this->programme(['name' => 'Dhaka Club', 'all_locations' => false, 'location_ids' => [$dhaka->id]]);
        $silver     = $this->tier($everywhere)->assertCreated()->json('data.id');

        Sanctum::actingAs($this->member(['loyalty.loyalty.view']));
        $this->assertCount(1, $this->tiers($everywhere));
        $this->tier($everywhere, ['level' => 2, 'name' => 'Gold'])->assertForbidden();
        $this->putJson(self::TIERS."/{$silver}", $this->fields())->assertForbidden();
        $this->deleteJson(self::TIERS."/{$silver}")->assertForbidden();

        // Managing programmes at Dhaka alone: Dhaka Club's tiers, not those of a programme for every location.
        Sanctum::actingAs($this->member(['loyalty.loyalty.view', 'loyalty.programmes.manage'], [$dhaka->id]));
        $dhakaSilver = $this->tier($local)->assertCreated()->json('data.id');
        $this->tier($everywhere, ['level' => 2, 'name' => 'Gold'])->assertUnprocessable()->assertJsonValidationErrors(['status' => 'It is for every location: it is changed by those who may use every one.']);
        $this->deleteJson(self::TIERS."/{$silver}")->assertUnprocessable();

        // At Chittagong, Dhaka Club is not seen: nor its tiers.
        Sanctum::actingAs($this->member(['loyalty.loyalty.view', 'loyalty.programmes.manage'], [$chittagong->id]));
        $this->getJson(self::PROGRAMMES."/{$local}/tiers")->assertNotFound();
        $this->putJson(self::TIERS."/{$dhakaSilver}", $this->fields())->assertNotFound();
        $this->deleteJson(self::TIERS."/{$dhakaSilver}")->assertNotFound();
    }

    public function test_a_members_tier_is_set_by_hand_with_a_reason_and_shown_on_their_page_in_the_list_and_in_their_history(): void
    {
        $club    = $this->programme();
        $silver  = $this->tier($club)->json('data.id');
        $retired = $this->tier($club, ['level' => 2, 'name' => 'Retired', 'status' => 'inactive'])->json('data.id');
        $vip     = $this->tier($club, ['level' => 3, 'name' => 'VIP', 'basis' => 'custom', 'multiplier' => 2])->json('data.id');
        $other   = $this->tier($this->programme(['name' => 'Other Club']), ['name' => 'Elsewhere'])->json('data.id');
        $member  = $this->postJson(self::MEMBERS, ['programme_id' => $club, 'contact_id' => $this->customer->id])->assertCreated()->json('data.id');

        // Joined with nothing spent: no tier.
        $this->getJson(self::MEMBERS."/{$member}")->assertOk()->assertJsonPath('data.tier', null)->assertJsonPath('data.tier_id', null)->assertJsonPath('data.tier_by_hand', false);

        // One of its programme's active tiers, with a reason.
        $this->postJson(self::MEMBERS."/{$member}/tier", ['tier_id' => $other, 'reason' => 'Moved over'])->assertUnprocessable()->assertJsonValidationErrors(['tier_id' => "Choose one of its programme's active tiers."]);
        $this->postJson(self::MEMBERS."/{$member}/tier", ['tier_id' => $retired, 'reason' => 'Moved over'])->assertUnprocessable()->assertJsonValidationErrors(['tier_id' => "Choose one of its programme's active tiers."]);
        $this->postJson(self::MEMBERS."/{$member}/tier", ['tier_id' => $vip])->assertUnprocessable()->assertJsonValidationErrors(['reason' => 'Say why: it stays in their tier history.']);

        $this->postJson(self::MEMBERS."/{$member}/tier", ['tier_id' => $vip, 'reason' => 'Approved as a key account'])->assertOk()
            ->assertJsonPath('message', 'Tier set.')
            ->assertJsonPath('data.tier', 'VIP')
            ->assertJsonPath('data.tier_id', $vip)
            ->assertJsonPath('data.tier_since', '2026-11-20')
            ->assertJsonPath('data.tier_grace_until', null)
            ->assertJsonPath('data.tier_by_hand', true);
        $this->postJson(self::MEMBERS."/{$member}/tier", ['tier_id' => $vip, 'reason' => 'Again'])->assertUnprocessable()->assertJsonValidationErrors(['tier_id' => 'They are VIP already, as set by hand.']);

        // Down by hand: to Silver, kept though nothing is spent.
        $this->travelTo(Carbon::parse('2026-11-22 06:00:00', 'UTC'));
        $this->postJson(self::MEMBERS."/{$member}/tier", ['tier_id' => $silver, 'reason' => 'Account reviewed'])->assertOk()->assertJsonPath('data.tier', 'Silver')->assertJsonPath('data.tier_since', '2026-11-22');
        $this->assertSame([
            ['VIP', 'Silver', 'down', 'Account reviewed', '2026-11-22', 'Nadia Karim', 'api'],
            [null, 'VIP', 'up', 'Approved as a key account', '2026-11-20', 'Nadia Karim', 'api'],
        ], $this->changes($member));

        // The list: their tier, and filtered by it.
        $this->getJson(self::MEMBERS)->assertOk()->assertJsonPath('data.0.tier', 'Silver');
        $this->assertCount(1, $this->getJson(self::MEMBERS."?tier_id={$silver}")->assertOk()->json('data'));
        $this->assertCount(0, $this->getJson(self::MEMBERS."?tier_id={$vip}")->assertOk()->json('data'));

        // Held: counted, and not deleted - VIP neither, held before; a tier never held is.
        $this->assertSame([1, 0, 0], array_column($this->tiers($club), 'members'));
        $this->deleteJson(self::TIERS."/{$silver}")->assertUnprocessable()->assertJsonValidationErrors(['tier' => 'Members hold Silver, or did: make it inactive instead, and its history is kept.']);
        $this->deleteJson(self::TIERS."/{$vip}")->assertUnprocessable();
        $this->deleteJson(self::TIERS."/{$retired}")->assertOk();

        $this->assertSame([
            'Moved Uddin Traders up to tier VIP of loyalty programme Rewards Club: Approved as a key account',
            'Moved Uddin Traders down to tier Silver of loyalty programme Rewards Club: Account reviewed',
        ], ActivityLog::query()->where('model_type', LoyaltyMembership::class)->where('description', 'like', 'Moved%')->orderBy('id')->pluck('description')->all());

        // Read under View Loyalty, set under Manage Loyalty Members; once closed, no more.
        Sanctum::actingAs($this->member(['loyalty.loyalty.view']));
        $this->assertCount(2, $this->changes($member));
        $this->postJson(self::MEMBERS."/{$member}/tier", ['tier_id' => $vip, 'reason' => 'Key account'])->assertForbidden();

        Sanctum::actingAs($this->user);
        $this->postJson(self::MEMBERS."/{$member}/close", ['reason' => 'Asked to leave'])->assertOk();
        $this->postJson(self::MEMBERS."/{$member}/tier", ['tier_id' => $vip, 'reason' => 'Key account'])->assertUnprocessable()->assertJsonValidationErrors(['tier_id' => 'The membership is closed: it is kept as it was.']);
        $this->assertSame([0, 0], array_column($this->tiers($club), 'members'));
    }

    /** A member of the business with a role of $permissions, at $locations - every one for null. */
    private function member(array $permissions, ?array $locations = null): User
    {
        $user   = User::factory()->create(['first_name' => 'Rafi', 'last_name' => 'Ahmed']);
        $role   = $this->business->roles()->create(['name' => 'Role '.$user->id, 'permissions' => $permissions]);
        $member = $this->business->members()->create([
            'user_id' => $user->id, 'status' => 'active', 'role_id' => $role->id,
            'location_access' => $locations === null ? WorkspaceMember::ALL_LOCATIONS : WorkspaceMember::SELECTED_LOCATIONS,
        ]);
        $member->locations()->sync($locations ?? []);

        return $user;
    }
}
