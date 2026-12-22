<?php

namespace Tests\Feature;

use App\Models\Shared\ActivityLog;
use App\Models\User\CustomerGroup;
use App\Models\User\Location;
use App\Models\User\LoyaltyMembership;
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
 * Doc 21 Phase F2a: loyalty members (21.21) - customers joining active or
 * paused programmes once at a time, with their joining points; suspended,
 * reactivated and closed, their points lapsing; a programme for some
 * customer groups taking their customers alone; under the permissions and
 * the programmes the user sees; with Loyalty off, their balances kept and
 * said before it goes (21.37).
 */
class LoyaltyMembersTest extends TestCase
{
    use OffersLoyalty;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const PROGRAMMES = '/api/v1/loyalty/programmes';

    private const MEMBERS = '/api/v1/loyalty/members';

    private User $user;

    private Workspace $business;

    private Location $dhaka;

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
        $this->dhaka = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Dhaka Shop', 'code' => 'DHK']);

        $this->postJson('/api/v1/apps/loyalty/activate')->assertOk();
    }

    /** An active programme named $name - Stars, a point for every 10 spent, from 1 Nov 2026 - with $more. */
    private function programme(string $name, array $more = []): int
    {
        $id = $this->postJson(self::PROGRAMMES, ['name' => $name, 'points_name' => 'Stars', 'earn_points' => 1, 'earn_per' => 10, 'starts_on' => '2026-11-01', ...$more])->assertCreated()->json('data.id');
        $this->postJson(self::PROGRAMMES."/{$id}/activate")->assertOk();

        return $id;
    }

    private function customer(string $name, array $more = []): int
    {
        return $this->business->contacts()->create(['name' => $name, 'contact_type' => 'individual', ...$more])->id;
    }

    private function join(int $programme, int $contact): int
    {
        return $this->postJson(self::MEMBERS, ['programme_id' => $programme, 'contact_id' => $contact])->assertCreated()->json('data.id');
    }

    /** A member of the business with a role of $permissions, at $locations - every one for null. */
    private function member(array $permissions, ?array $locations = null): User
    {
        $user   = User::factory()->create();
        $role   = $this->business->roles()->create(['name' => 'Role '.$user->id, 'permissions' => $permissions]);
        $member = $this->business->members()->create([
            'user_id' => $user->id, 'status' => 'active', 'role_id' => $role->id,
            'location_access' => $locations === null ? WorkspaceMember::ALL_LOCATIONS : WorkspaceMember::SELECTED_LOCATIONS,
        ]);
        $member->locations()->sync($locations ?? []);

        return $user;
    }

    public function test_customers_join_once_with_their_joining_points_and_are_suspended_reactivated_and_closed(): void
    {
        $club     = $this->programme('Rewards Club', ['rules' => [['kind' => 'joining', 'points' => 50]], 'expiry_months' => 12]);
        $draft    = $this->postJson(self::PROGRAMMES, ['name' => 'Next Year', 'points_name' => 'Points', 'earn_points' => 1, 'earn_per' => 10])->assertCreated()->json('data.id');
        $amina    = $this->customer('Amina Rahman');
        $supplier = $this->customer('Karim Stores', ['role' => 'supplier']);
        $inactive = $this->customer('Old Customer', ['is_active' => false]);

        // What a member is added to: the programmes taking members.
        $this->getJson(self::MEMBERS.'/options')->assertOk()
            ->assertJsonPath('data.programmes', [['id' => $club, 'name' => 'Rewards Club', 'points_name' => 'Stars', 'status' => 'active']]);

        // Refused: nothing chosen, a draft, a supplier, a deactivated customer, another business's.
        $this->postJson(self::MEMBERS, [])->assertUnprocessable()
            ->assertJsonValidationErrors(['programme_id' => 'Choose a programme.', 'contact_id' => 'Choose a customer.']);
        $this->postJson(self::MEMBERS, ['programme_id' => $draft, 'contact_id' => $amina])->assertUnprocessable()
            ->assertJsonValidationErrors(['programme_id' => 'Members join an active or paused programme: Next Year is a draft.']);
        $this->postJson(self::MEMBERS, ['programme_id' => $club, 'contact_id' => $supplier])->assertUnprocessable()
            ->assertJsonValidationErrors(['contact_id' => 'Karim Stores is a supplier: choose a customer.']);
        $this->postJson(self::MEMBERS, ['programme_id' => $club, 'contact_id' => $inactive])->assertUnprocessable()
            ->assertJsonValidationErrors(['contact_id' => 'Old Customer is deactivated: choose an active customer.']);
        $this->postJson(self::MEMBERS, ['programme_id' => $club, 'contact_id' => 99999])->assertUnprocessable()
            ->assertJsonValidationErrors(['contact_id' => "Choose one of the business's customers."]);

        // Joined: its number, today in Dhaka, its joining points, expiring a year on.
        $member = $this->postJson(self::MEMBERS, ['programme_id' => $club, 'contact_id' => $amina])->assertCreated()
            ->assertJsonPath('message', 'Member added.')
            ->assertJsonPath('data.number', 'LM-00001')
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.joined_on', '2026-11-20')
            ->assertJsonPath('data.available_points', 50)
            ->assertJsonPath('data.pending_points', 0)
            ->assertJsonPath('data.next_expiry', ['points' => 50, 'on' => '2027-11-20'])
            ->assertJsonPath('data.contact', ['id' => $amina, 'name' => 'Amina Rahman', 'email' => null, 'phone' => null])
            ->assertJsonPath('data.programme', ['id' => $club, 'name' => 'Rewards Club', 'points_name' => 'Stars', 'status' => 'active'])
            ->assertJsonPath('data.created_by', 'Nadia Karim')
            ->json('data.id');

        // Once at a time.
        $this->postJson(self::MEMBERS, ['programme_id' => $club, 'contact_id' => $amina])->assertUnprocessable()
            ->assertJsonValidationErrors(['contact_id' => 'Amina Rahman is a member already, as LM-00001.']);

        // Its ledger, and the list - by number or name.
        $this->getJson(self::MEMBERS."/{$member}/entries")->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.type', 'earned')
            ->assertJsonPath('data.0.rule', 'joining')
            ->assertJsonPath('data.0.points', 50)
            ->assertJsonPath('data.0.balance', 50)
            ->assertJsonPath('data.0.occurred_on', '2026-11-20')
            ->assertJsonPath('data.0.expires_on', '2027-11-20')
            ->assertJsonPath('data.0.by', 'Nadia Karim')
            ->assertJsonPath('data.0.sale', null);
        $this->getJson(self::MEMBERS)->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.number', 'LM-00001')
            ->assertJsonPath('data.0.contact', ['id' => $amina, 'name' => 'Amina Rahman'])
            ->assertJsonMissingPath('data.0.next_expiry');
        $this->getJson(self::MEMBERS.'?search=amina')->assertJsonCount(1, 'data');
        $this->getJson(self::MEMBERS.'?search=LM-00001')->assertJsonCount(1, 'data');
        $this->getJson(self::MEMBERS.'?search=nobody')->assertJsonCount(0, 'data');

        // Suspended, then reactivated.
        $this->postJson(self::MEMBERS."/{$member}/reactivate")->assertUnprocessable()->assertJsonValidationErrors(['status' => 'Only a suspended membership is reactivated.']);
        $this->postJson(self::MEMBERS."/{$member}/suspend", ['reason' => 'Card misused'])->assertOk()
            ->assertJsonPath('message', 'Membership suspended: it earns no points until it is reactivated.')
            ->assertJsonPath('data.status', 'suspended')
            ->assertJsonPath('data.status_reason', 'Card misused');
        $this->postJson(self::MEMBERS."/{$member}/suspend")->assertUnprocessable()->assertJsonValidationErrors(['status' => 'Only an active membership is suspended.']);
        $this->getJson(self::MEMBERS.'?status=suspended')->assertJsonCount(1, 'data');
        $this->postJson(self::MEMBERS."/{$member}/reactivate")->assertOk()
            ->assertJsonPath('message', 'Membership reactivated: it earns points again.')
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.status_reason', null);

        // Closed: its points lapse; the list shows it only with any status.
        $this->postJson(self::MEMBERS."/{$member}/close", ['reason' => 'Asked to leave'])->assertOk()
            ->assertJsonPath('message', 'Membership closed: its points have lapsed.')
            ->assertJsonPath('data.status', 'closed')
            ->assertJsonPath('data.available_points', 0)
            ->assertJsonPath('data.expired_points', 50)
            ->assertJsonPath('data.next_expiry', null);
        $this->getJson(self::MEMBERS."/{$member}/entries")->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.type', 'expired')
            ->assertJsonPath('data.0.points', -50)
            ->assertJsonPath('data.0.balance', 0)
            ->assertJsonPath('data.0.reason', 'The membership was closed: Asked to leave');
        $this->postJson(self::MEMBERS."/{$member}/close")->assertUnprocessable()->assertJsonValidationErrors(['status' => 'It is closed already.']);
        $this->getJson(self::MEMBERS)->assertJsonCount(0, 'data');
        $this->getJson(self::MEMBERS."?contact_id={$amina}&status=any")->assertJsonCount(1, 'data');

        // Joining again makes a new member; a paused programme takes members, without joining points.
        $this->postJson(self::MEMBERS, ['programme_id' => $club, 'contact_id' => $amina])->assertCreated()
            ->assertJsonPath('data.number', 'LM-00002')
            ->assertJsonPath('data.available_points', 50);
        $this->postJson(self::PROGRAMMES."/{$club}/pause")->assertOk();
        $this->postJson(self::MEMBERS, ['programme_id' => $club, 'contact_id' => $this->customer('Rahim Uddin')])->assertCreated()
            ->assertJsonPath('data.number', 'LM-00003')
            ->assertJsonPath('data.available_points', 0);

        // Ended, it takes no members, and is still offered to filter the list by.
        $this->postJson(self::PROGRAMMES."/{$club}/end")->assertOk();
        $this->postJson(self::MEMBERS, ['programme_id' => $club, 'contact_id' => $this->customer('Bilal Hossain')])->assertUnprocessable()
            ->assertJsonValidationErrors(['programme_id' => 'Members join an active or paused programme: Rewards Club is ended.']);
        $this->getJson(self::MEMBERS.'/options')->assertOk()->assertJsonPath('data.programmes', [['id' => $club, 'name' => 'Rewards Club', 'points_name' => 'Stars', 'status' => 'ended']]);
        $this->getJson(self::MEMBERS."?programme_id={$club}")->assertOk()->assertJsonCount(2, 'data');

        $this->assertSame([
            'Added Amina Rahman to loyalty programme Rewards Club, as member LM-00001, with 50 Stars for joining',
            'Suspended loyalty member LM-00001: Card misused',
            'Reactivated loyalty member LM-00001',
            'Closed loyalty member LM-00001: Asked to leave; its 50 Stars lapsed',
            'Added Amina Rahman to loyalty programme Rewards Club, as member LM-00002, with 50 Stars for joining',
            'Added Rahim Uddin to loyalty programme Rewards Club, as member LM-00003',
        ], ActivityLog::query()->where('model_type', LoyaltyMembership::class)->orderBy('id')->pluck('description')->all());

        // A member keeps their contact.
        $this->deleteJson("/api/v1/contacts/{$amina}")->assertStatus(409)
            ->assertJsonPath('message', 'This contact is a loyalty member, so it cannot be deleted. Deactivate it instead.');
    }

    public function test_a_programme_for_some_customer_groups_takes_their_customers_alone(): void
    {
        $vip   = CustomerGroup::create(['workspace_id' => $this->business->id, 'name' => 'VIP']);
        $trade = CustomerGroup::create(['workspace_id' => $this->business->id, 'name' => 'Trade']);
        $club  = $this->programme('VIP Club', ['all_customers' => false, 'group_ids' => [$vip->id, $trade->id]]);
        $amina = $this->customer('Amina Rahman');
        $rahim = $this->customer('Rahim Uddin');
        $vip->contacts()->attach($amina, ['added_at' => now()]);

        $this->postJson(self::MEMBERS, ['programme_id' => $club, 'contact_id' => $rahim])->assertUnprocessable()
            ->assertJsonValidationErrors(['contact_id' => 'VIP Club is for Trade and VIP - add Rahim Uddin to one of them first.']);
        $this->postJson(self::MEMBERS, ['programme_id' => $club, 'contact_id' => $amina])->assertCreated()->assertJsonPath('data.number', 'LM-00001');
    }

    public function test_members_follow_the_permissions_and_the_programmes_the_user_sees(): void
    {
        $chittagong = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Chittagong Shop', 'code' => 'CTG']);
        $everywhere = $this->programme('Everywhere Club');
        $ctgOnly    = $this->programme('Chittagong Club', ['all_locations' => false, 'location_ids' => [$chittagong->id]]);
        $amina      = $this->join($everywhere, $this->customer('Amina Rahman'));
        $rahim      = $this->join($ctgOnly, $this->customer('Rahim Uddin'));
        $bilal      = $this->customer('Bilal Hossain');

        // Without View Loyalty, none; with it alone, seen but not changed.
        Sanctum::actingAs($this->member(['sales.documents.view']));
        $this->getJson(self::MEMBERS)->assertForbidden();
        Sanctum::actingAs($this->member(['loyalty.loyalty.view']));
        $this->getJson(self::MEMBERS)->assertOk()->assertJsonCount(2, 'data');
        $this->getJson(self::MEMBERS."/{$rahim}/entries")->assertOk();
        $this->postJson(self::MEMBERS, ['programme_id' => $everywhere, 'contact_id' => $bilal])->assertForbidden();
        $this->postJson(self::MEMBERS."/{$amina}/suspend")->assertForbidden();
        $this->postJson(self::MEMBERS."/{$amina}/adjust", ['points' => 10, 'reason' => 'Gift'])->assertForbidden();

        // Managing members is not adjusting points.
        Sanctum::actingAs($this->member(['loyalty.loyalty.view', 'loyalty.members.manage']));
        $this->postJson(self::MEMBERS."/{$amina}/suspend")->assertOk();
        $this->postJson(self::MEMBERS."/{$amina}/adjust", ['points' => 10, 'reason' => 'Gift'])->assertForbidden();

        // At Dhaka alone: the members of programmes for every location or Dhaka; Chittagong's not seen, nor joined.
        Sanctum::actingAs($this->member(['loyalty.loyalty.view', 'loyalty.members.manage'], [$this->dhaka->id]));
        $this->assertSame(['LM-00001'], array_column($this->getJson(self::MEMBERS)->assertOk()->json('data'), 'number'));
        $this->getJson(self::MEMBERS."/{$rahim}")->assertNotFound();
        $this->getJson(self::MEMBERS.'/options')->assertOk()->assertJsonPath('data.programmes.0.name', 'Everywhere Club')->assertJsonCount(1, 'data.programmes');
        $this->postJson(self::MEMBERS, ['programme_id' => $ctgOnly, 'contact_id' => $bilal])->assertUnprocessable()
            ->assertJsonValidationErrors(['programme_id' => 'Choose one of the programmes listed.']);
        $this->postJson(self::MEMBERS, ['programme_id' => $everywhere, 'contact_id' => $bilal])->assertCreated();
    }

    public function test_turning_loyalty_off_keeps_the_balances_and_says_so_before(): void
    {
        $club   = $this->programme('Rewards Club', ['rules' => [['kind' => 'joining', 'points' => 50]]]);
        $member = $this->join($club, $this->customer('Amina Rahman'));
        $this->join($club, $this->customer('Rahim Uddin'));

        $this->getJson('/api/v1/apps/loyalty/deactivation')->assertOk()->assertJsonPath('data.stops', [
            'Active programmes: 1. They issue no points - for sales, joining or birthdays - until it is on again.',
            'Members: 2, holding 100 points available and 0 pending. Their balances are kept, and can still be seen; no points are earned, adjusted or redeemed, and none expire, until it is on again. Crediting or voiding a sale still takes back the points it gave, and gives back those spent on it.',
        ]);

        // Off: its members and ledgers are read, not changed.
        $this->postJson('/api/v1/apps/loyalty/deactivate')->assertOk();
        $this->getJson(self::MEMBERS."/{$member}")->assertOk()->assertJsonPath('data.available_points', 50);
        $this->getJson(self::MEMBERS."/{$member}/entries")->assertOk()->assertJsonCount(1, 'data');
        $this->postJson(self::MEMBERS."/{$member}/adjust", ['points' => 10, 'reason' => 'Gift'])->assertForbidden()
            ->assertJsonPath('message', 'This app is not turned on for your business.');
    }
}
