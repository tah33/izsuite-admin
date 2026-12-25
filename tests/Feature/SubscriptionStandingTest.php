<?php

namespace Tests\Feature;

use App\Mail\SubscriptionNoticeMail;
use App\Models\Admin\Role;
use App\Models\Billing\Package;
use App\Models\Billing\WorkspaceSubscription;
use App\Models\Shared\UserNotification;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Services\User\Workspaces\SetUpNewWorkspace;
use Database\Seeders\AppCatalogSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\PricesPlans;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Where a business stands with its plan (Doc 13 section 12) - Downgraded,
 * Suspended and Cancelled among them - what it is told as its plan changes
 * (section 19), and what the admin's list shows of it (Doc 15 section 15.13).
 */
class SubscriptionStandingTest extends TestCase
{
    use PricesPlans;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private User $owner;

    private User $partner;

    private Workspace $business;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->seed(AppCatalogSeeder::class);
        Mail::fake();
        Http::fake(['*/forms/chromium/convert/html' => Http::response('%PDF-1.7 fake', 200, ['Content-Type' => 'application/pdf'])]);
        $this->travelTo(Carbon::parse('2026-11-09 10:00:00', 'UTC'));

        Package::where('key', 'standard')->update(['grace_days' => 5]);
        $this->priced('standard', '19.50', '195.00');
        $this->priced('premium', '49.00', '490.00');

        $this->admin    = User::factory()->create(['role_id' => Role::SUPER_ADMIN_ID]);
        $this->owner    = $this->signIn(User::factory()->create(['email' => 'nadia@karim.example']));
        $this->business = $this->businessOf($this->owner);
        $this->business->update(['name' => 'Karim Stores']);
        app(SetUpNewWorkspace::class)->addRoles($this->business, $this->owner, 'api');
        $this->putJson('/api/v1/subscription/billing-details', ['name' => 'Karim Stores Ltd', 'email' => 'accounts@karim.example', 'address' => 'Dhaka', 'country' => 'BD'])->assertOk();

        // Someone else who manages the subscription: told in the app of what the owner does.
        $this->partner = User::factory()->create();
        $role          = $this->business->roles()->create(['name' => 'Partner', 'permissions' => ['settings.view', 'settings.subscription']]);
        $this->business->members()->create(['user_id' => $this->partner->id, 'role_id' => $role->id, 'name' => $this->partner->name, 'email' => $this->partner->email, 'status' => 'active']);
    }

    private function asOwner(): static
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($this->owner);

        return $this;
    }

    private function asAdmin(): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($this->admin);
    }

    private function confirm(int $invoiceId): void
    {
        $this->asAdmin()->post(route('admin.subscription-invoices.confirm', $invoiceId))->assertRedirect();
        $this->asOwner();
    }

    /** $plan, monthly, paid today. */
    private function active(string $plan): void
    {
        $this->confirm($this->asOwner()->postJson('/api/v1/subscription', ['package' => $plan, 'cycle' => 'monthly'])->assertCreated()->json('data.open_invoice.id'));
    }

    private function on(string $day): void
    {
        $this->travelTo(Carbon::parse("{$day} 10:00:00", 'UTC'));
        $this->artisan('subscriptions:advance')->assertSuccessful();
        $this->asOwner();
    }

    private function subscription(): WorkspaceSubscription
    {
        return $this->business->subscription()->firstOrFail();
    }

    /** The last e-mail about the subscription: its kind, subject and lines. */
    private function lastMail(): array
    {
        /** @var SubscriptionNoticeMail $mail */
        $mail = Mail::queued(SubscriptionNoticeMail::class)->last();
        $this->assertTrue($mail->hasTo('accounts@karim.example') && $mail->hasTo('nadia@karim.example'));

        foreach ($mail->details['lines'] ?? [] as $line) {
            $mail->assertSeeInHtml($line);
        }

        return [$mail->kind, $mail->envelope()->subject, $mail->details['lines'] ?? null];
    }

    /** @return list<string> the titles of $user's notices of one kind, oldest first */
    private function told(User $user, string $kind): array
    {
        return UserNotification::where('user_id', $user->id)->where('trigger', "subscription.{$kind}")->orderBy('id')->pluck('title')->all();
    }

    /** @return list<string> the statuses the admin's list finds the business under */
    private function foundUnder(): array
    {
        $found = [];

        foreach (['trialing', 'active', 'past_due', 'cancellation_scheduled', 'downgrade_scheduled', 'downgraded', 'grace', 'suspended', 'cancelled'] as $status) {
            if (str_contains($this->asAdmin()->get(route('admin.subscriptions.index', ['status' => $status]))->assertOk()->getContent(), 'Karim Stores')) {
                $found[] = $status;
            }
        }

        $this->asOwner();

        return $found;
    }

    public function test_moving_up_is_told_with_the_apps_ready_to_turn_on(): void
    {
        $this->active('standard');
        $this->travelTo(Carbon::parse('2026-11-24 10:00:00', 'UTC'));
        $this->confirm($this->postJson('/api/v1/subscription/change', ['package' => 'premium', 'cycle' => 'monthly'])->assertOk()->json('data.open_invoice.id'));

        $this->assertSame([SubscriptionNoticeMail::UPGRADED, 'Your plan is now Premium', [
            'Karim Stores has moved from Standard to Premium, paid until 23 Dec 2026.',
            'Ready to turn on now, in the Apps Center: eCommerce, Subscriptions, Marketing and Loyalty. None of them turns on by itself.',
        ]], $this->lastMail());
        // izSuite confirmed it, so the owner is told in the app too.
        $this->assertSame(['Your plan is now Premium'], $this->told($this->owner, 'upgraded'));
        $this->assertSame(['Your plan is now Premium'], $this->told($this->partner, 'upgraded'));

        // Monthly to yearly on the same plan says which.
        $this->travelTo(Carbon::parse('2026-12-01 10:00:00', 'UTC'));
        $this->confirm($this->postJson('/api/v1/subscription/change', ['package' => 'premium', 'cycle' => 'yearly'])->assertOk()->json('data.open_invoice.id'));
        $this->assertSame(['Karim Stores has moved from Premium, monthly to Premium, yearly, paid until 30 Nov 2027.'], $this->lastMail()[2]);
    }

    public function test_a_move_down_is_told_as_it_is_planned_undone_and_made_and_shown_for_its_first_period(): void
    {
        $this->active('premium');
        $this->postJson('/api/v1/apps/ecommerce/activate')->assertOk();
        $this->postJson('/api/v1/subscription/change', ['package' => 'standard', 'cycle' => 'monthly', 'reviewed' => true])->assertOk();

        $this->assertSame([SubscriptionNoticeMail::DOWNGRADE_SCHEDULED, 'Your plan moves to Standard on 9 Dec 2026', [
            'As asked, Karim Stores moves from Premium to Standard on 9 Dec 2026, when its paid period ends. Until then nothing changes, and you can undo it on your Subscription page.',
            'Turned off with the move: eCommerce. Everything you recorded in them is kept.',
        ]], $this->lastMail());
        // The one who did it is not told in the app; the other is.
        $this->assertSame([[], ['Your plan moves to Standard on 9 Dec 2026']], [$this->told($this->owner, 'downgrade_scheduled'), $this->told($this->partner, 'downgrade_scheduled')]);
        $this->assertSame(['downgrade_scheduled'], $this->foundUnder());

        $sent = Mail::queued(SubscriptionNoticeMail::class)->count();
        $this->deleteJson('/api/v1/subscription/change')->assertOk();
        $this->assertSame(['Premium carries on'], $this->told($this->partner, 'change_undone'));
        $this->assertSame($sent, Mail::queued(SubscriptionNoticeMail::class)->count());

        // Asked again the same day, told again.
        $this->travel(1)->minutes();
        $this->postJson('/api/v1/subscription/change', ['package' => 'standard', 'cycle' => 'monthly', 'reviewed' => true])->assertOk();
        $this->assertCount(2, $this->told($this->partner, 'downgrade_scheduled'));

        $this->on('2026-12-02');
        $this->confirm($this->getJson('/api/v1/subscription')->json('data.open_invoice.id'));
        $this->on('2026-12-09');

        $this->assertSame([SubscriptionNoticeMail::DOWNGRADED, 'Your plan has moved to Standard', [
            'Karim Stores has moved from Premium to Standard, as its paid period ended.',
            'Turned off with the move: eCommerce. Everything you recorded in them is kept, and they can be turned on again on a plan that has them.',
        ]], $this->lastMail());
        $this->getJson('/api/v1/subscription')->assertOk()->assertJsonPath('data.status', 'downgraded')
            ->assertJsonPath('data.left', ['package' => 'Premium', 'on' => '2026-12-09', 'as' => 'downgraded']);
        $this->assertSame(['downgraded'], $this->foundUnder());
        $this->asAdmin()->get(route('admin.subscriptions.show', $this->subscription()->id))->assertOk()
            ->assertSee('Downgraded')->assertSee('Nothing: it moved down from Premium on Dec 09, 2026')->assertSee('Since Nov 09, 2026');

        // A period there over, it is active again.
        $this->on('2027-01-02');
        $this->confirm($this->getJson('/api/v1/subscription')->json('data.open_invoice.id'));
        $this->on('2027-01-09');
        $this->getJson('/api/v1/subscription')->assertJsonPath('data.status', 'active')->assertJsonPath('data.left', null);
        $this->assertSame(['active'], $this->foundUnder());
    }

    public function test_a_cancellation_is_told_as_it_is_planned_and_shown_once_it_took_effect(): void
    {
        $this->active('standard');
        $this->postJson('/api/v1/apps/pos/activate')->assertOk();
        $this->postJson('/api/v1/apps/sales/activate')->assertOk();
        $this->postJson('/api/v1/subscription/cancel')->assertOk();

        $this->assertSame([SubscriptionNoticeMail::CANCELLATION_SCHEDULED, 'Your Standard subscription ends after 8 Dec 2026', [
            'As asked, Karim Stores keeps Standard until 8 Dec 2026, and nothing more is charged. The day after, it moves to Billing Starter, the free plan. Until then you can undo it on your Subscription page.',
            'Turned off then: Point of Sale and Sales (back to Sales Lite). Everything you recorded in them is kept.',
        ]], $this->lastMail());

        $this->postJson('/api/v1/subscription/resume')->assertOk();
        $this->assertSame(['Standard carries on'], $this->told($this->partner, 'change_undone'));
        $this->postJson('/api/v1/subscription/cancel')->assertOk();

        $this->on('2026-12-09');
        $this->getJson('/api/v1/subscription')->assertOk()->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.package.name', 'Billing Starter')
            ->assertJsonPath('data.left', ['package' => 'Standard', 'on' => '2026-12-09', 'as' => 'cancelled']);
        $this->assertSame(['cancelled'], $this->foundUnder());
        $this->asAdmin()->get(route('admin.subscriptions.index', ['status' => 'cancelled']))->assertSeeInOrder(['Karim Stores', 'Cancelled', 'Ended Dec 09, 2026']);

        // Asked for: its apps need the plan, and are not called suspended.
        $this->asOwner()->getJson('/api/v1/apps-center/pos')->assertJsonPath('data.editions.0.state', 'upgrade_required');

        // Subscribed again, that is past.
        $this->active('standard');
        $this->getJson('/api/v1/subscription')->assertJsonPath('data.status', 'active')->assertJsonPath('data.left', null);
        $this->assertSame(['active', '2026-12-09', null, null], [$this->subscription()->status, $this->subscription()->started_on->toDateString(), $this->subscription()->left_on, $this->subscription()->left_package_id]);
    }

    public function test_a_plan_not_paid_for_leaves_the_business_suspended_and_its_apps_too(): void
    {
        $this->active('standard');
        $this->postJson('/api/v1/apps/pos/activate')->assertOk();
        $this->postJson('/api/v1/apps/crm/activate')->assertOk();
        $this->travelTo(Carbon::parse('2026-11-20 10:00:00', 'UTC'));
        $this->postJson('/api/v1/apps/crm/deactivate')->assertOk();

        foreach (['2026-12-01', '2026-12-09', '2026-12-14'] as $day) {
            $this->on($day);
        }

        $this->getJson('/api/v1/subscription')->assertJsonPath('data.status', 'suspended')->assertJsonPath('data.left', ['package' => 'Standard', 'on' => '2026-12-14', 'as' => 'grace']);
        $this->assertSame(['suspended'], $this->foundUnder());
        $this->asAdmin()->get(route('admin.subscriptions.index', ['status' => 'suspended']))->assertSeeInOrder(['Karim Stores', 'Suspended', 'Ended Dec 14, 2026', 'Not paid for in its grace']);
        $this->asOwner();

        // What went off with the plan is suspended; what the business had turned off itself only needs the plan.
        $this->getJson('/api/v1/apps-center/pos')->assertJsonPath('data.editions.0.state', 'suspended')->assertJsonPath('data.editions.0.package', 'Standard')->assertJsonPath('data.editions.0.trial_days', 0);
        $this->getJson('/api/v1/apps-center/crm')->assertJsonPath('data.editions.0.state', 'upgrade_required');
    }

    public function test_a_plan_the_admin_moves_a_business_to_is_told_with_what_it_changes(): void
    {
        $this->asAdmin()->patch(route('admin.workspaces.package', $this->business->id), ['package_id' => Package::where('key', 'standard')->value('id')])->assertRedirect();
        $this->assertSame([SubscriptionNoticeMail::UPGRADED, 'Your plan is now Standard'], array_slice($this->lastMail(), 0, 2));
        $this->assertSame('izSuite has moved Karim Stores from Billing Starter to Standard.', $this->lastMail()[2][0]);

        // The same plan again tells nothing.
        $sent = Mail::queued(SubscriptionNoticeMail::class)->count();
        $this->patch(route('admin.workspaces.package', $this->business->id), ['package_id' => Package::where('key', 'standard')->value('id')])->assertRedirect();
        $this->assertSame($sent, Mail::queued(SubscriptionNoticeMail::class)->count());

        $this->asOwner()->postJson('/api/v1/apps/pos/activate')->assertOk();
        $this->travel(1)->minutes();
        $this->asAdmin()->patch(route('admin.workspaces.package', $this->business->id), ['package_id' => Package::where('key', 'starter')->value('id')])->assertRedirect();
        $this->assertSame([SubscriptionNoticeMail::DOWNGRADED, 'Your plan has moved to Billing Starter', [
            'izSuite has moved Karim Stores from Standard to Billing Starter.',
            'Turned off with the move: Point of Sale. Everything you recorded in them is kept, and they can be turned on again on a plan that has them.',
        ]], $this->lastMail());
    }

    public function test_the_migration_finds_the_day_each_running_subscription_began(): void
    {
        $this->active('standard');
        $this->on('2026-12-02');
        $this->confirm($this->getJson('/api/v1/subscription')->json('data.open_invoice.id'));
        $this->on('2026-12-09');
        $this->assertSame('2026-11-09', $this->subscription()->started_on->toDateString());

        // Another, paid after a trial: from the trial's first day.
        Package::where('key', 'premium')->update(['trial_days' => 14]);
        $other = User::factory()->create()->workspaces()->create(['name' => 'Uddin Traders']);
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($other->user);
        $this->putJson('/api/v1/subscription/billing-details', ['name' => 'Uddin', 'email' => 'accounts@uddin.example', 'address' => 'Dhaka', 'country' => 'BD'])->assertOk();
        $this->confirm($this->actingAsOwnerOf($other)->postJson('/api/v1/subscription', ['package' => 'premium', 'cycle' => 'monthly'])->assertCreated()->json('data.open_invoice.id'));
        $this->on('2026-12-23');
        $this->assertSame(['active', '2026-12-09'], [$other->subscription()->sole()->status, $other->subscription()->sole()->started_on->toDateString()]);

        // As they stood before the columns were there.
        $migration = require database_path('migrations/2025_01_01_000349_add_trial_rules_and_how_subscriptions_end.php');
        $migration->down();
        $this->assertFalse(DB::getSchemaBuilder()->hasColumn('workspace_subscriptions', 'started_on'));
        $migration->up();

        $this->assertSame(['2026-11-09', '2026-12-09'], [$this->subscription()->started_on->toDateString(), $other->subscription()->sole()->started_on->toDateString()]);
    }

    private function actingAsOwnerOf(Workspace $business): static
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($business->user);

        return $this;
    }
}
