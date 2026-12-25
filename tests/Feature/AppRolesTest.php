<?php

namespace Tests\Feature;

use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Services\User\Workspaces\SetUpNewWorkspace;
use App\Support\Permissions;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * The roles apps bring (Doc 12 section 11): one each for CRM, Point of Sale,
 * eCommerce, Subscriptions, Marketing and Loyalty, added as the app is first
 * turned on and held by nobody until someone gives it - or there from the
 * start, in a business set up with the app on. A role of the business's own
 * by that name is left alone.
 */
class AppRolesTest extends TestCase
{
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private User $owner;

    private Workspace $business;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->offerSalesLite();

        foreach (['crm' => 'CRM', 'pos' => 'Point of Sale', 'loyalty' => 'Loyalty'] as $key => $name) {
            Application::create(['app_key' => $key, 'name' => $name, 'family_key' => $key, 'edition' => 'full', 'category_id' => Application::firstOrFail()->category_id, 'is_active' => true, 'status' => 'available'])
                ->packages()->attach(Package::pluck('id'));
        }

        $this->owner    = $this->signIn();
        $this->business = $this->businessOf($this->owner);
        app(SetUpNewWorkspace::class)->handle($this->business, $this->owner, 'api');
    }

    private function roles(): array
    {
        return collect($this->getJson('/api/v1/roles')->assertOk()->json('data'))->keyBy('name')->all();
    }

    public function test_turning_an_app_on_brings_its_role(): void
    {
        $this->assertArrayNotHasKey('Cashier', $this->roles());

        $this->postJson('/api/v1/apps/pos/activate')->assertOk();
        $this->postJson('/api/v1/apps/crm/activate')->assertOk();

        // After the default ones, in their own order; nobody holds them yet.
        $roles = $this->roles();
        $this->assertSame(['Finance User', 'View Only', 'CRM User', 'Cashier'], array_slice(array_keys($roles), -4));
        $this->assertSame(['Sales, returns and cash at the till, in their own Point of Sale sessions.', 'template', false, true, 0], [
            $roles['Cashier']['description'], $roles['Cashier']['kind'], $roles['Cashier']['full_access'], $roles['Cashier']['is_active'], $roles['Cashier']['members'],
        ]);
        $this->assertDatabaseHas('activity_logs', ['description' => 'Added role "Cashier", which Point of Sale brings', 'workspace_id' => $this->business->id, 'user_id' => $this->owner->id]);

        // Renamed, and the app turned off and on again: the one it has stays, as it is.
        $this->business->roles()->where('template', 'cashier')->sole()->update(['name' => 'Till Staff', 'permissions' => ['pos.registers.view']]);
        $this->postJson('/api/v1/apps/pos/deactivate', ['confirm' => true])->assertOk();
        $this->postJson('/api/v1/apps/pos/activate')->assertOk();

        $this->assertSame(['Till Staff'], $this->business->roles()->where('template', 'cashier')->pluck('name')->all());
        $this->assertSame(1, ActivityLog::where('description', 'like', 'Added role "Cashier"%')->count());
    }

    public function test_a_role_of_the_business_by_that_name_is_left_alone(): void
    {
        $this->postJson('/api/v1/roles', ['name' => 'Cashier', 'permissions' => ['contacts.view']])->assertCreated();
        $this->postJson('/api/v1/apps/pos/activate')->assertOk();

        $this->assertSame([[null, ['contacts.view']]], $this->business->roles()->where('name', 'Cashier')->get()->map(fn ($role) => [$role->template, $role->permissions])->all());
        $this->assertSame(0, ActivityLog::where('description', 'like', '%which Point of Sale brings')->count());
    }

    public function test_an_app_without_a_role_of_its_own_brings_none(): void
    {
        $before = count($this->roles());
        Application::create(['app_key' => 'expenses_lite', 'name' => 'Expenses Lite', 'family_key' => 'expenses', 'edition' => 'lite', 'category_id' => Application::firstOrFail()->category_id, 'is_active' => true, 'status' => 'available'])
            ->packages()->attach(Package::pluck('id'));

        $this->postJson('/api/v1/apps/expenses_lite/activate')->assertOk();

        $this->assertCount($before, $this->roles());
    }

    public function test_a_business_set_up_with_the_app_on_has_the_role_from_the_start(): void
    {
        $second = $this->owner->workspaces()->create(['name' => 'Second Shop']);
        $second->workspaceApps()->create(['app_id' => Application::where('app_key', 'loyalty')->sole()->id, 'family_key' => 'loyalty', 'status' => 'active']);

        app(SetUpNewWorkspace::class)->handle($second, $this->owner, 'api');
        app(SetUpNewWorkspace::class)->handle($second, $this->owner, 'api');

        $this->assertSame(['Loyalty User'], $second->roles()->whereIn('template', array_keys(Permissions::APP_TEMPLATES))->pluck('name')->all());
        $this->assertSame(1, ActivityLog::where('workspace_id', $second->id)->where('description', 'Added the default roles')->count());
    }

    public function test_a_business_that_has_the_app_on_already_gets_its_role(): void
    {
        $with      = $this->owner->workspaces()->create(['name' => 'With POS']);
        $own       = $this->owner->workspaces()->create(['name' => 'With Its Own']);
        $off       = $this->owner->workspaces()->create(['name' => 'Turned Off']);
        $pos       = Application::where('app_key', 'pos')->sole()->id;
        $migration = require database_path('migrations/2025_01_01_000348_add_the_roles_apps_bring.php');

        foreach ([$with, $own, $off] as $business) {
            app(SetUpNewWorkspace::class)->handle($business, $this->owner, 'api');
            $business->workspaceApps()->create(['app_id' => $pos, 'family_key' => 'pos', 'status' => $business->is($off) ? 'inactive' : 'active']);
        }

        $own->roles()->create(['name' => 'CASHIER', 'permissions' => ['contacts.view']]);
        $migration->up();
        $migration->up();

        $role = $with->roles()->where('template', 'cashier')->sole();
        $this->assertSame(['Cashier', false, true], [$role->name, $role->full_access, $role->is_active]);
        $this->assertSame(Permissions::forTemplate('cashier', ['pos']), $role->permissions);
        $this->assertSame([0, 0], [$own->roles()->where('template', 'cashier')->count(), $off->roles()->where('template', 'cashier')->count()]);

        // Taken back, one that someone holds stays.
        $with->members()->create(['user_id' => User::factory()->create()->id, 'role_id' => $role->id]);
        $this->business->roles()->create(['template' => 'crm_user', 'name' => 'CRM User', 'permissions' => []]);
        $migration->down();
        $this->assertSame([1, 0], [$with->roles()->where('template', 'cashier')->count(), $this->business->roles()->where('template', 'crm_user')->count()]);
    }

    /** Each role's own permissions, in full: what an app's user does all day, without its settings, reports or approvals. */
    public function test_each_role_holds_what_its_work_needs(): void
    {
        $expected = [
            'crm_user'          => ['crm.leads.view', 'crm.leads.manage', 'crm.leads.convert', 'crm.opportunities.view', 'crm.opportunities.manage', 'crm.opportunities.stage', 'crm.opportunities.close', 'crm.activities.view', 'crm.activities.manage', 'crm.emails.send'],
            'cashier'           => ['pos.registers.view', 'pos.sessions.view', 'pos.sessions.open', 'pos.selling.open', 'pos.selling.sell', 'pos.selling.discount', 'pos.selling.hold', 'pos.orders.view', 'pos.receipts.reprint', 'pos.returns.view', 'pos.returns.process', 'pos.cash.view', 'pos.cash.move'],
            'ecommerce_user'    => ['ecommerce.store.view', 'ecommerce.catalog.view', 'ecommerce.orders.view', 'ecommerce.orders.edit', 'ecommerce.orders.confirm', 'ecommerce.orders.hold', 'ecommerce.fulfilment.manage', 'ecommerce.returns.process'],
            'subscription_user' => ['subscriptions.subscriptions.view', 'subscriptions.subscriptions.create', 'subscriptions.subscriptions.activate', 'subscriptions.subscriptions.edit', 'subscriptions.subscriptions.change_plan', 'subscriptions.subscriptions.renew', 'subscriptions.invoices.generate', 'subscriptions.usage.record'],
            'marketing_user'    => ['marketing.marketing.view', 'marketing.campaigns.create', 'marketing.campaigns.schedule', 'marketing.campaigns.send', 'marketing.audiences.manage', 'marketing.templates.manage', 'marketing.journeys.manage', 'marketing.feedback.view', 'marketing.feedback.ask', 'marketing.consent.manage', 'marketing.reports.view'],
            'loyalty_user'      => ['loyalty.loyalty.view', 'loyalty.members.manage', 'loyalty.points.redeem', 'loyalty.referrals.manage'],
        ];

        $this->assertSame(array_keys($expected), array_keys(Permissions::APP_TEMPLATES));

        foreach ($expected as $template => $own) {
            $family = Permissions::APP_TEMPLATES[$template][2];
            $role   = Permissions::roleFrom($template, [$family, "{$family}:full"]);
            $held   = array_values(array_filter($role['permissions'], fn (string $key) => str_starts_with($key, "{$family}.")));

            $this->assertEqualsCanonicalizing($own, $held, "{$role['name']} holds something else than its work needs.");
            $this->assertSame([$template], Permissions::appTemplates([$family]));

            // Nothing of Settings, nor of an app that is off.
            $this->assertSame([], array_values(array_filter($role['permissions'], fn (string $key) => str_starts_with($key, 'settings.') || str_starts_with($key, 'sales.'))));
        }
    }

    public function test_a_cashier_reaches_the_till_and_not_its_settings(): void
    {
        $this->postJson('/api/v1/apps/pos/activate')->assertOk();
        $cashier = User::factory()->create();
        $this->business->members()->create(['user_id' => $cashier->id, 'status' => 'active', 'role_id' => $this->business->roles()->where('template', 'cashier')->sole()->id]);

        Sanctum::actingAs($cashier);
        $pick = $this->pick($this->business);

        $this->getJson('/api/v1/pos/registers', $pick)->assertOk();
        $this->getJson('/api/v1/contacts', $pick)->assertOk();
        $this->getJson('/api/v1/business-settings/pos', $pick)->assertForbidden();
        $this->getJson('/api/v1/roles', $pick)->assertForbidden();
        $this->postJson('/api/v1/pos/registers', [], $pick)->assertForbidden();
    }
}
