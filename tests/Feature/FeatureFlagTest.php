<?php

namespace Tests\Feature;

use App\Models\Admin\AdminAuditLog;
use App\Models\Admin\FeatureFlag;
use App\Models\Admin\Role;
use App\Models\Billing\Package;
use App\Models\Frontend\MenuItem;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Services\Shared\Features;
use App\Support\FeatureCatalog;
use Database\Seeders\AppCatalogSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as Address;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 15 section 15.12 (Phase E1): feature flags - on, between their days,
 * for the businesses they name and a steady share of those in their plans
 * and countries; off at once by the switch. Each is for a feature the app
 * asks about (FeatureCatalog), which is on for everyone without one; off for
 * a business, its routes are refused and its pages leave the menu. What each
 * feature stops besides is in its own tests.
 */
class FeatureFlagTest extends TestCase
{
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private User $admin;

    /** @var array<string, Workspace> */
    private array $business = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->travelTo(Carbon::parse('2026-11-14 10:00:00', 'UTC'));
        $this->admin = User::factory()->create(['role_id' => Role::SUPER_ADMIN_ID]);

        foreach ([['karim', 'standard', 'BD'], ['rahim', 'premium', 'IN'], ['uddin', 'starter', 'BD']] as [$name, $plan, $country]) {
            $owner    = User::factory()->create();
            $business = $owner->workspaces()->create(['name' => ucfirst($name).' Stores']);
            Workspace::whereKey($business->id)->update(['package_id' => Package::where('key', $plan)->value('id')]);
            $business->businessSetting()->create([
                'user_id' => $owner->id, 'business_name' => ucfirst($name).' Stores', 'language' => 'en', 'country' => $country, 'state' => 'Dhaka',
                'city'    => 'Dhaka', 'zip_code' => '1207', 'address_line_1' => 'Near City Center', 'timezone' => 'UTC', 'stock_accounting_method' => 'fifo',
            ]);
            $this->business[$name] = $business->fresh();
        }
    }

    private function flag(string $key, array $data = []): FeatureFlag
    {
        return FeatureFlag::create([...['key' => $key, 'name' => ucfirst($key), 'status' => FeatureFlag::ON, 'percentage' => 0], ...$data]);
    }

    /** @return list<string> who has $key on, by name */
    private function reached(string $key): array
    {
        app(Features::class)->forget();

        return array_keys(array_filter($this->business, fn (Workspace $business) => Features::enabled($key, $business)));
    }

    public function test_a_flag_reaches_the_businesses_it_names_and_a_steady_share_of_its_plans_and_countries(): void
    {
        $this->flag('pilot', ['businesses' => [$this->business['uddin']->id]]);
        $this->flag('bd_standard', ['packages' => ['standard'], 'countries' => ['BD'], 'percentage' => 100]);
        $this->flag('everyone', ['percentage' => 100]);
        $this->flag('half', ['percentage' => 50]);

        $this->assertSame(['uddin'], $this->reached('pilot'));
        $this->assertSame(['karim'], $this->reached('bd_standard'));
        $this->assertSame(['karim', 'rahim', 'uddin'], $this->reached('everyone'));
        $this->assertSame(array_keys(array_filter($this->business, fn (Workspace $business) => Features::bucket('half', $business->id) < 50)), $this->reached('half'));
        // A business in a share stays in as the share grows.
        FeatureFlag::where('key', 'half')->update(['percentage' => 100]);
        $this->assertSame(['karim', 'rahim', 'uddin'], $this->reached('half'));

        // Without a business, only a flag on for every business is on; a feature not listed, without a flag, is off.
        $this->assertTrue(Features::enabled('everyone'));
        $this->assertFalse(Features::enabled('pilot'));
        $this->assertFalse(Features::enabled('no_such_flag', $this->business['karim']));
    }

    public function test_its_days_and_the_switch_decide_when(): void
    {
        $this->flag('later', ['percentage' => 100, 'starts_at' => '2026-11-15 09:00:00']);
        $this->flag('over', ['percentage' => 100, 'ends_at' => '2026-11-14 09:00:00']);
        $this->flag('off', ['percentage' => 100, 'status' => FeatureFlag::OFF]);

        $this->assertSame([[], [], []], [$this->reached('later'), $this->reached('over'), $this->reached('off')]);
        $this->assertSame(['scheduled', 'ended', 'off'], FeatureFlag::orderBy('id')->get()->map(fn (FeatureFlag $flag) => $flag->stateAt(now()))->all());

        $this->travelTo(Carbon::parse('2026-11-15 09:00:00', 'UTC'));
        $this->assertSame(['karim', 'rahim', 'uddin'], $this->reached('later'));
    }

    public function test_a_listed_feature_is_on_for_everyone_until_its_flag_says_who_has_it(): void
    {
        $this->assertSame(['karim', 'rahim', 'uddin'], $this->reached(FeatureCatalog::JOURNEYS));
        $this->assertTrue(Features::enabled(FeatureCatalog::JOURNEYS));

        $flag = $this->flag(FeatureCatalog::JOURNEYS, ['packages' => ['premium'], 'percentage' => 100]);
        $this->assertSame(['rahim'], $this->reached(FeatureCatalog::JOURNEYS));

        // Switched off, for nobody - those it names too; on again but still to start, for nobody yet.
        $flag->update(['status' => FeatureFlag::OFF, 'businesses' => [$this->business['uddin']->id]]);
        $this->assertSame([], $this->reached(FeatureCatalog::JOURNEYS));
        $flag->update(['status' => FeatureFlag::ON, 'starts_at' => '2026-11-15 09:00:00']);
        $this->assertSame([], $this->reached(FeatureCatalog::JOURNEYS));

        $flag->delete();
        $this->assertSame(['karim', 'rahim', 'uddin'], $this->reached(FeatureCatalog::JOURNEYS));
    }

    public function test_every_feature_says_what_stops_and_its_routes_and_pages_are_the_apps_own(): void
    {
        $this->seed(AppCatalogSeeder::class);
        $routes  = collect(Route::getRoutes()->getRoutes())->filter(fn (Address $route) => $route->getName() !== null);
        $guarded = $routes->filter(fn (Address $route) => in_array('access', $route->gatherMiddleware(), true))->map(fn (Address $route) => $route->getName());
        $pages   = MenuItem::query()->pluck('route')->all();

        foreach (FeatureCatalog::all() as $key => $feature) {
            $this->assertMatchesRegularExpression('/^[a-z][a-z0-9_]{2,59}$/', $key);
            $this->assertNotSame(['', '', ''], [$feature['name'], $feature['part'], $feature['off']]);
            $this->assertSame([], array_values(array_diff($feature['pages'], $pages)), "{$key} has a page the menu does not");

            foreach ($feature['routes'] as $prefix) {
                $its = $routes->map(fn (Address $route) => $route->getName())->filter(fn (string $name) => Str::startsWith($name, $prefix));
                $this->assertNotEmpty($its, "{$key} has no route beginning {$prefix}");
                $this->assertSame([], $its->diff($guarded)->values()->all(), "{$key} has routes the guard does not see");
                $this->assertSame([$key], $its->map(fn (string $name) => FeatureCatalog::ofRoute($name))->unique()->values()->all());
            }
        }
    }

    public function test_off_for_a_business_its_routes_are_refused_and_its_page_leaves_the_menu_until_it_is_back(): void
    {
        $this->seed(AppCatalogSeeder::class);
        $rahim = $this->business['rahim'];
        $this->signIn($rahim->user);
        $this->postJson('/api/v1/apps/marketing/activate', [], $this->pick($rahim))->assertOk();
        $pages = function () use ($rahim) {
            $found = [];
            $menu  = $this->getJson('/api/v1/navigation', $this->pick($rahim))->assertOk()->json('data.menu');
            array_walk_recursive($menu, function ($value, $key) use (&$found) {
                if ($key === 'route') {
                    $found[] = $value;
                }
            });

            return array_values(array_intersect(['/marketing', '/marketing/campaigns', '/marketing/journeys', '/marketing/feedback'], $found));
        };
        $this->assertSame(['/marketing', '/marketing/campaigns', '/marketing/journeys', '/marketing/feedback'], $pages());
        $this->getJson('/api/v1/marketing/journeys', $this->pick($rahim))->assertOk();

        // On for Karim's business alone: Rahim's owner is refused, and only this feature's page goes.
        $this->flag(FeatureCatalog::JOURNEYS, ['businesses' => [$this->business['karim']->id]]);
        app(Features::class)->forget();
        $this->getJson('/api/v1/marketing/journeys', $this->pick($rahim))->assertForbidden()->assertJsonPath('message', FeatureCatalog::CLOSED);
        $this->getJson('/api/v1/marketing/campaigns', $this->pick($rahim))->assertOk();
        $this->assertSame(['/marketing', '/marketing/campaigns', '/marketing/feedback'], $pages());

        FeatureFlag::query()->delete();
        app(Features::class)->forget();
        $this->getJson('/api/v1/marketing/journeys', $this->pick($rahim))->assertOk();
        $this->assertSame(['/marketing', '/marketing/campaigns', '/marketing/journeys', '/marketing/feedback'], $pages());
    }

    public function test_the_app_gets_a_business_s_features_with_its_navigation_and_a_switch_counts_at_once(): void
    {
        $karim = $this->business['karim'];
        $all   = collect(FeatureCatalog::keys())->sort()->values()->all();
        $this->signIn($karim->user);
        $this->getJson('/api/v1/navigation', $this->pick($karim))->assertOk()->assertJsonPath('data.features', $all);

        // Switched off from its row, without a flag: it gets one, and the next navigation leaves it out, cached or not.
        $this->actingAs($this->admin)->post(route('admin.feature-flags.switch', FeatureCatalog::REVIEWS), ['on' => '0'])->assertRedirect(route('admin.feature-flags.index'));
        $flag = FeatureFlag::sole();
        $this->assertSame([FeatureCatalog::REVIEWS, 'Product reviews', FeatureFlag::OFF, 100, $this->admin->id], [$flag->key, $flag->name, $flag->status, $flag->percentage, $flag->responsible_id]);
        $this->assertSame('Switched feature flag product_reviews off', AdminAuditLog::latest('id')->value('description'));
        $this->signIn($karim->user);
        $this->getJson('/api/v1/navigation', $this->pick($karim))->assertOk()->assertJsonPath('data.features', array_values(array_diff($all, [FeatureCatalog::REVIEWS])));

        // Switched on again, every business has it.
        $this->actingAs($this->admin)->post(route('admin.feature-flags.switch', FeatureCatalog::REVIEWS), ['on' => '1'])->assertRedirect();
        $this->signIn($karim->user);
        $this->getJson('/api/v1/navigation', $this->pick($karim))->assertOk()->assertJsonPath('data.features', $all);
        $this->actingAs($this->admin)->post(route('admin.feature-flags.switch', 'no_such_feature'), ['on' => '0'])->assertNotFound();
        $this->assertSame(1, FeatureFlag::count());
    }

    public function test_the_admin_sees_every_feature_and_makes_changes_and_removes_its_flag(): void
    {
        $this->actingAs($this->admin);
        $list = fn (array $filters = []) => $this->get(route('admin.feature-flags.index', $filters))->assertOk();
        $list()->assertSeeInOrder(['Campaigns', 'marketing_campaigns', 'No campaign goes out', 'On for Everyone', 'Every business. It has no flag.', 'Switch Off', 'Choose Who Has It', 'Journeys']);

        // A flag for a feature of the list, which has none yet.
        $key  = FeatureCatalog::JOURNEYS;
        $form = ['key' => $key, 'name' => 'Journeys, a few first', 'status' => 'on', 'businesses' => "BW-{$this->business['uddin']->id} Uddin Stores\n{$this->business['rahim']->id}", 'percentage' => '25', 'packages' => ['standard'], 'countries' => ['BD'], 'responsible_id' => $this->admin->id];
        $this->get(route('admin.feature-flags.create', ['feature' => $key]))->assertOk()->assertSee('No journey runs')->assertSee('Every business has it now.');
        $this->get(route('admin.feature-flags.create'))->assertNotFound();
        $this->post(route('admin.feature-flags.store'), [...$form, 'key' => 'new_reports'])->assertSessionHasErrors(['key' => 'The app asks about no such feature: a flag for it would do nothing.']);
        $this->post(route('admin.feature-flags.store'), [...$form, 'businesses' => 'BW-000999'])->assertSessionHasErrors(['businesses' => 'No business has the ID BW-000999.']);
        $this->post(route('admin.feature-flags.store'), [...$form, 'starts_at' => '2026-11-20T10:00', 'ends_at' => '2026-11-19T10:00'])->assertSessionHasErrors(['ends_at' => 'The end comes after the start.']);
        $this->post(route('admin.feature-flags.store'), $form)->assertRedirect(route('admin.feature-flags.index'));
        $this->post(route('admin.feature-flags.store'), $form)->assertSessionHasErrors(['key' => 'This feature has a flag already: change that one.']);

        $flag = FeatureFlag::sole();
        $this->assertSame([$key, [$this->business['uddin']->id, $this->business['rahim']->id], ['standard'], ['BD'], 25], [$flag->key, $flag->businesses, $flag->packages, $flag->countries, $flag->percentage]);
        $list(['flag' => 'with'])->assertSeeInOrder(['Journeys', $key, 'Live', '2 businesses named', '25% of businesses on Standard in BD', 'Switch Off'])->assertDontSee('marketing_campaigns');
        $list(['flag' => 'without'])->assertSee('marketing_campaigns')->assertDontSee($key);
        $list(['search' => 'loyalty'])->assertSee('loyalty_referrals')->assertDontSee($key);
        $this->get(route('admin.feature-flags.edit', $flag->id))->assertOk()->assertSee($this->business['uddin']->businessId().' Uddin Stores');

        // Its feature stays; the rest changes.
        $this->put(route('admin.feature-flags.update', $flag->id), [...$form, 'key' => FeatureCatalog::REVIEWS])->assertSessionHasErrors(['key' => 'A flag keeps the feature it was made for.']);
        $this->put(route('admin.feature-flags.update', $flag->id), [...array_diff_key($form, ['key' => 0]), 'businesses' => '', 'percentage' => '100'])->assertRedirect();
        $this->assertSame([null, 100], [$flag->fresh()->businesses, $flag->fresh()->percentage]);

        // Removed, on as it is: every business has the feature again.
        $list()->assertSee('Journeys is on for every business once its flag is gone.');
        $this->delete(route('admin.feature-flags.destroy', $flag->id))->assertRedirect()->assertSessionHas('success', 'Journeys, a few first has no flag any more: it is on for every business.');
        $this->assertSame(0, FeatureFlag::count());
        $this->assertSame(['karim', 'rahim', 'uddin'], $this->reached($key));
        $this->assertSame(["Deleted feature flag {$key}", "Changed feature flag {$key}, on", "Added feature flag {$key}, on"], AdminAuditLog::where('description', 'like', '%feature flag%')->latest('id')->pluck('description')->all());
    }

    public function test_an_older_flag_nothing_asks_about_is_listed_to_be_deleted_once_off(): void
    {
        $flag = $this->flag('new_reports', ['percentage' => 100]);
        $this->actingAs($this->admin)->get(route('admin.feature-flags.index'))->assertOk()->assertSeeInOrder(['data_import', 'New_reports', 'new_reports', 'Nothing in the app asks about it: this flag can be deleted.']);

        $this->delete(route('admin.feature-flags.destroy', $flag->id))->assertSessionHasErrors(['flag' => 'Switch new_reports off before deleting it.']);
        $this->post(route('admin.feature-flags.switch', 'new_reports'), ['on' => '0'])->assertRedirect();
        $this->delete(route('admin.feature-flags.destroy', $flag->id))->assertRedirect()->assertSessionHas('success', 'The feature flag is deleted.');
        $this->assertSame(0, FeatureFlag::count());
    }

    public function test_product_administrators_run_flags_read_only_ones_look(): void
    {
        $flag = $this->flag(FeatureCatalog::REFERRALS);
        $role = fn (string $slug) => User::factory()->create(['role_id' => Role::where('slug', $slug)->value('id')]);

        $this->actingAs($role('product-administrator'))->post(route('admin.feature-flags.switch', $flag->key), ['on' => '0'])->assertRedirect();
        $this->assertSame(FeatureFlag::OFF, $flag->fresh()->status);

        $readOnly = $role('read-only-administrator');
        $this->actingAs($readOnly)->get(route('admin.feature-flags.index'))->assertOk()->assertDontSee('Switch On')->assertDontSee('Switch Off')->assertDontSee('Choose Who Has It');
        $this->actingAs($readOnly)->post(route('admin.feature-flags.switch', $flag->key), ['on' => '1'])->assertForbidden();
        $this->actingAs($readOnly)->get(route('admin.feature-flags.create', ['feature' => FeatureCatalog::REVIEWS]))->assertForbidden();
        $this->actingAs($role('billing-administrator'))->get(route('admin.feature-flags.index'))->assertForbidden();
    }
}
