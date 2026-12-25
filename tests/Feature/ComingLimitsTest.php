<?php

namespace Tests\Feature;

use App\Models\Admin\Role;
use App\Models\Billing\Package;
use App\Models\Billing\SubscriptionInvoice;
use App\Models\Shared\ActivityLog;
use App\Models\User\Location;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Models\User\WorkspaceMember;
use App\Services\User\Workspaces\SetUpNewWorkspace;
use App\Support\Permissions;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\PricesPlans;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Who and what stays active, chosen before a move to a lower plan (Doc 12
 * section 25): from the day a move down or a cancellation is set, its owner
 * says which users and locations stay; the others are switched off as the
 * plan moves, and not a day before. The choice goes with the move. Premium
 * from 9 November 2026, with four users and two locations; Standard holds two
 * and one, Billing Starter one and one.
 */
class ComingLimitsTest extends TestCase
{
    use PricesPlans;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const LIMITS = '/api/v1/subscription/coming-limits';

    private User $owner;

    private Workspace $business;

    /** @var array<string, WorkspaceMember> two active users and an invitation */
    private array $members;

    private Location $port;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        Mail::fake();
        Http::fake(['*/forms/chromium/convert/html' => Http::response('%PDF-1.7 fake', 200, ['Content-Type' => 'application/pdf'])]);
        $this->travelTo(Carbon::parse('2026-11-09 10:00:00', 'UTC'));

        Package::where('key', 'standard')->update(['user_limit' => 2, 'location_limit' => 1]);
        $this->priced('standard', '19.50', '195.00');
        $this->priced('premium', '49.00', '490.00');

        $this->owner    = $this->signIn();
        $this->business = $this->businessOf($this->owner);
        app(SetUpNewWorkspace::class)->handle($this->business, $this->owner, 'api');
        $this->putJson('/api/v1/subscription/billing-details', ['name' => 'Uddin Traders Ltd', 'email' => 'accounts@uddin.example', 'address' => 'Dhaka', 'country' => 'BD'])->assertOk();
        $this->paid($this->postJson('/api/v1/subscription', ['package' => 'premium', 'cycle' => 'monthly'])->assertCreated()->json('data.open_invoice.id'));

        $this->members = ['rahim' => $this->joins('Rahim'), 'karim' => $this->joins('Karim'), 'nadia' => $this->business->members()->create([
            'role_id' => $this->business->roles()->where('template', 'sales_user')->value('id'), 'name' => 'Nadia Invited', 'email' => 'nadia@example.com', 'status' => 'pending',
        ])];
        $this->port    = $this->business->locations()->create(['user_id' => $this->owner->id, 'name' => 'Port Depot', 'code' => 'PORT']);
    }

    private function joins(string $first, string $template = 'sales_user'): WorkspaceMember
    {
        $user = User::factory()->create(['first_name' => $first, 'last_name' => 'Staff']);

        return $this->business->members()->create(['user_id' => $user->id, 'role_id' => $this->business->roles()->where('template', $template)->value('id'), 'name' => $user->name, 'email' => $user->email, 'status' => 'active']);
    }

    private function paid(int $invoice): void
    {
        $this->actingAs(User::factory()->create(['role_id' => Role::SUPER_ADMIN_ID]))->post(route('admin.subscription-invoices.confirm', $invoice))->assertRedirect();
        Sanctum::actingAs($this->owner);
    }

    /** The daily run, with nobody signed in. */
    private function on(string $day): void
    {
        $this->app['auth']->forgetGuards();
        $this->travelTo(Carbon::parse("{$day} 10:00:00", 'UTC'));
        $this->artisan('subscriptions:advance')->assertSuccessful();
        Sanctum::actingAs($this->owner);
    }

    /** The move to Standard, set for the end of the paid period. */
    private function movesToStandard(): void
    {
        $this->postJson('/api/v1/subscription/change', ['package' => 'standard', 'cycle' => 'monthly'])->assertOk();
    }

    private function overview(): array
    {
        return $this->getJson('/api/v1/subscription')->assertOk()->json('data');
    }

    /** @return list<string> how the two users and the invitation stand; "gone" for one withdrawn */
    private function standings(): array
    {
        return array_map(fn (WorkspaceMember $member) => $member->fresh()?->status ?? 'gone', array_values($this->members));
    }

    public function test_the_owner_chooses_before_the_move_and_it_happens_with_it(): void
    {
        // Nothing waits: nothing to choose.
        $this->assertNull($this->overview()['coming']);
        $this->getJson(self::LIMITS)->assertConflict()->assertJsonPath('message', 'Your business is not moving to another plan, so there is nothing to choose.');

        // The move says what it goes over before it is made; up, there is none.
        $over = ['users' => ['used' => 4, 'limit' => 2], 'locations' => ['used' => 2, 'limit' => 1], 'storage' => null];
        $this->getJson('/api/v1/subscription/change?package=standard&cycle=monthly')->assertOk()->assertJsonPath('data.over', $over);

        $this->movesToStandard();
        $this->assertSame([
            'package' => 'Standard', 'on' => '2026-12-09', 'users' => ['used' => 4, 'limit' => 2], 'locations' => ['used' => 2, 'limit' => 1], 'going' => null, 'can_choose' => true, 'settled' => false,
        ], $this->overview()['coming']);

        $choices = $this->getJson(self::LIMITS)->assertOk()->json('data');
        $this->assertSame(['Standard', 2, 1, null], [$choices['package'], $choices['users']['limit'], $choices['locations']['limit'], $choices['chosen']]);
        $this->assertSame([$this->owner->name, 'Karim Staff', 'Rahim Staff', 'Nadia Invited'], array_column($choices['users']['members'], 'name'));

        // Held to the plan it moves to, by its name.
        $this->putJson(self::LIMITS, ['member_ids' => [$this->members['rahim']->id, $this->members['karim']->id]])->assertJsonValidationErrors(['member_ids' => 'Standard includes 2 users, you among them: choose one other.']);
        $this->putJson(self::LIMITS, ['location_ids' => [$this->port->id]])->assertJsonValidationErrors(['location_ids' => 'Standard includes one location: only the Primary Location stays active.']);

        $this->putJson(self::LIMITS, ['member_ids' => [$this->members['rahim']->id], 'location_ids' => []])->assertOk()
            ->assertJsonPath('message', 'Your choice is saved. When your plan moves to Standard on 9 Dec 2026, 1 user is suspended, 1 invitation is withdrawn and 1 location becomes inactive. You can change this until then.')
            ->assertJsonPath('data.coming.going', '1 user is suspended, 1 invitation is withdrawn and 1 location becomes inactive')->assertJsonPath('data.coming.settled', true);
        $this->getJson(self::LIMITS)->assertJsonPath('data.chosen', ['member_ids' => [$this->members['rahim']->id], 'location_ids' => []]);
        $this->assertDatabaseHas('activity_logs', ['description' => 'Chose what stays active when the plan moves to Standard on 9 Dec 2026: 1 user is suspended, 1 invitation is withdrawn and 1 location becomes inactive']);

        // Not a day before.
        $this->on('2026-12-01');
        $this->paid(SubscriptionInvoice::where('kind', 'renewal')->sole()->id);
        $this->assertSame(['active', 'active', 'pending'], $this->standings());
        $this->assertTrue($this->port->fresh()->is_active);

        $this->on('2026-12-09');
        $this->assertSame('standard', $this->business->fresh()->package->key);
        $this->assertSame(['active', 'suspended', 'gone'], $this->standings());
        $this->assertFalse($this->port->fresh()->is_active);
        $this->assertSame([null, null], [$this->overview()['coming'], $this->overview()['excess']]);
        $this->assertSame(1, ActivityLog::where('description', 'Kept the business within Standard, as its owner chose before the move: suspended 1 user, withdrew 1 invitation, made 1 location inactive')->count());

        // Done once: the next month asks nothing and changes nothing.
        $this->assertNull($this->business->subscription()->sole()->off_at_move);
        $this->postJson("/api/v1/members/{$this->members['rahim']->id}/suspend")->assertOk();
        $this->postJson("/api/v1/members/{$this->members['karim']->id}/reactivate")->assertOk();
        $this->on('2026-12-10');
        $this->assertSame('active', $this->members['karim']->fresh()->status);
    }

    public function test_a_cancellation_is_chosen_for_too_and_resuming_forgets_it(): void
    {
        $this->getJson('/api/v1/subscription/cancellation')->assertOk()->assertJsonPath('data.over', ['users' => ['used' => 4, 'limit' => 1], 'locations' => ['used' => 2, 'limit' => 1], 'storage' => null]);

        $this->postJson('/api/v1/subscription/cancel')->assertOk()->assertJsonPath('data.coming.package', 'Billing Starter');
        $this->putJson(self::LIMITS, ['member_ids' => [], 'location_ids' => []])->assertOk()->assertJsonPath('data.coming.settled', true);

        $this->postJson('/api/v1/subscription/resume')->assertOk()->assertJsonPath('data.coming', null);
        $this->postJson('/api/v1/subscription/cancel')->assertOk()->assertJsonPath('data.coming.settled', false);
        $this->getJson(self::LIMITS)->assertJsonPath('data.chosen', null);

        $this->putJson(self::LIMITS, ['member_ids' => [], 'location_ids' => []])->assertOk();
        $this->on('2026-12-09');

        $this->assertSame('starter', $this->business->fresh()->package->key);
        $this->assertSame(['suspended', 'suspended', 'gone'], $this->standings());
        $this->assertNull($this->overview()['excess']);
        $this->assertSame('active', WorkspaceMember::where('user_id', $this->owner->id)->sole()->status);
    }

    public function test_a_move_undone_or_changed_forgets_the_choice(): void
    {
        $choose = fn () => $this->putJson(self::LIMITS, ['member_ids' => [$this->members['rahim']->id], 'location_ids' => []])->assertOk();

        $this->movesToStandard();
        $choose();
        $this->deleteJson('/api/v1/subscription/change')->assertOk()->assertJsonPath('data.coming', null);
        $this->movesToStandard();
        $this->getJson(self::LIMITS)->assertJsonPath('data.chosen', null);

        // Cancelled instead, it moves to Billing Starter, which holds the owner alone.
        $choose();
        $this->postJson('/api/v1/subscription/cancel')->assertOk()->assertJsonPath('data.coming.users', ['used' => 4, 'limit' => 1])->assertJsonPath('data.coming.going', null);
    }

    /** What was chosen is done as far as it goes; those who came since stay, and the owner chooses the rest as before. */
    public function test_who_came_after_the_choice_stays_until_the_owner_chooses_again(): void
    {
        $this->movesToStandard();
        $this->putJson(self::LIMITS, ['member_ids' => [$this->members['rahim']->id], 'location_ids' => []])->assertOk();
        $salma = $this->joins('Salma');

        $coming = $this->overview()['coming'];
        $this->assertSame([['used' => 5, 'limit' => 2], '1 user is suspended, 1 invitation is withdrawn and 1 location becomes inactive', false], [$coming['users'], $coming['going'], $coming['settled']]);
        $this->assertEqualsCanonicalizing([$this->members['rahim']->id, $salma->id], $this->getJson(self::LIMITS)->json('data.chosen.member_ids'));

        $this->on('2026-12-01');
        $this->paid(SubscriptionInvoice::where('kind', 'renewal')->sole()->id);
        $this->on('2026-12-09');

        $this->assertSame(['active', 'suspended', 'gone'], $this->standings());
        $this->assertSame('active', $salma->fresh()->status);
        $this->assertSame(['users' => ['used' => 3, 'limit' => 2], 'locations' => null, 'can_choose' => true], $this->overview()['excess']);
    }

    public function test_the_primary_and_the_owner_by_then_stay_whoever_was_chosen_to_go(): void
    {
        $this->movesToStandard();
        $this->putJson(self::LIMITS, ['member_ids' => [$this->members['rahim']->id], 'location_ids' => []])->assertOk();

        // Karim, chosen to go, is the owner by then; the Port the Primary.
        $main = $this->business->locations()->where('is_primary', true)->sole();
        $this->postJson("/api/v1/locations/{$this->port->id}/primary")->assertOk();
        $this->business->forceFill(['user_id' => $this->members['karim']->user_id])->save();

        $this->on('2026-12-01');
        $this->paid(SubscriptionInvoice::where('kind', 'renewal')->sole()->id);
        $this->on('2026-12-09');

        $this->assertSame(['active', 'active', 'gone'], $this->standings());
        $this->assertSame([true, true], [$this->port->fresh()->is_active, $main->fresh()->is_active]);
    }

    public function test_only_the_owner_chooses_and_within_the_limits_nobody_is_asked(): void
    {
        $this->movesToStandard();

        $role    = $this->business->roles()->create(['name' => 'Billing Manager', 'permissions' => Permissions::expand(['settings.view', 'settings.subscription'])]);
        $manager = User::factory()->create();
        $this->business->members()->create(['user_id' => $manager->id, 'role_id' => $role->id, 'name' => $manager->name, 'email' => $manager->email, 'status' => 'active']);

        Sanctum::actingAs($manager);
        $pick = $this->pick($this->business);
        $this->getJson('/api/v1/subscription', $pick)->assertOk()->assertJsonPath('data.coming.can_choose', false);
        $this->getJson(self::LIMITS, $pick)->assertForbidden();
        $this->putJson(self::LIMITS, ['member_ids' => []], $pick)->assertForbidden();

        Sanctum::actingAs($this->owner);
        $this->business->members()->where('user_id', '!=', $this->owner->id)->orWhere(fn ($query) => $query->where('workspace_id', $this->business->id)->whereNull('user_id'))->delete();
        $this->port->update(['is_active' => false]);

        $this->assertNull($this->overview()['coming']);
        $this->getJson('/api/v1/subscription/change?package=standard&cycle=yearly')->assertJsonPath('data.over', null);
        $this->putJson(self::LIMITS, [])->assertConflict()->assertJsonPath('message', "Your business is within Standard's limits, so there is nothing to choose.");
    }
}
