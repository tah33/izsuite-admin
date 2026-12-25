<?php

namespace Tests\Feature;

use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Services\User\Apps\CatalogVersion;
use App\Services\User\Apps\SyncAppsWithPackage;
use Database\Seeders\AppCatalogSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * What the seeded catalog says of the apps, on the website and in the Apps
 * Center: an app that is not built is coming soon, and no description names
 * what its app does not do. Migration 000345 brings a catalog filled before
 * to the same, but for what an admin has changed in it.
 */
class AppCatalogSeederTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'migrations/2025_01_01_000345_list_only_built_apps_as_available.php';

    /** app_key => the status and the description it was seeded with before. */
    private const BEFORE = [
        'ecommerce'      => ['available', 'An online store that shares your items and stock.'],
        'expenses'       => ['available', 'Record spending, receipts and recurring costs.'],
        'expenses_lite'  => ['available', 'Record spending, receipts and recurring costs.'],
        'inventory'      => ['available', 'Stock levels, movements and adjustments.'],
        'purchases'      => ['available', 'Bills, purchase orders and vendor credits.'],
        'purchases_lite' => ['available', 'Bills, purchase orders and vendor credits.'],
    ];

    /** app_key => what it is seeded with now. */
    private const NOW = [
        'ecommerce'      => ['available', 'An online store that shares your items, prices and customers.'],
        'expenses'       => ['coming_soon', 'Record spending by category, with its receipts.'],
        'expenses_lite'  => ['available', 'Record spending by category, with its receipts.'],
        'inventory'      => ['coming_soon', 'Stock levels, movements and adjustments.'],
        'purchases'      => ['coming_soon', 'Supplier bills, the payments you make, and what you still owe.'],
        'purchases_lite' => ['available', 'Supplier bills, the payments you make, and what you still owe.'],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->seed(AppCatalogSeeder::class);
    }

    /** @return array<string, array{string, string}> the six apps' status and description, by app_key */
    private function catalog(): array
    {
        return Application::whereIn('app_key', array_keys(self::NOW))->orderBy('app_key')->get()
            ->mapWithKeys(fn (Application $app) => [$app->app_key => [$app->status, $app->description]])
            ->all();
    }

    /** The catalog as it was filled before the migration. */
    private function fillAsBefore(): void
    {
        foreach (self::BEFORE as $key => [$status, $description]) {
            Application::where('app_key', $key)->update(['status' => $status, 'description' => $description]);
        }
    }

    private function migration(): object
    {
        return require database_path(self::MIGRATION);
    }

    private function onStandard(string $name): Workspace
    {
        $workspace = User::factory()->create()->workspaces()->create(['name' => $name]);
        app(SyncAppsWithPackage::class)->changePackage($workspace, Package::where('key', 'standard')->firstOrFail());

        return $workspace;
    }

    /** @return array<string, string> the state of each edition of $family in the Apps Center, by app_key */
    private function states(string $family): array
    {
        return array_column($this->getJson("/api/v1/apps-center/{$family}")->assertOk()->json('data.editions'), 'state', 'app_key');
    }

    public function test_the_website_shows_an_app_as_ready_only_once_it_is_built(): void
    {
        $catalog = $this->getJson('/api/v1/catalog')->assertOk()->json('data');
        $apps    = collect($catalog['categories'])->flatMap(fn (array $category) => $category['apps'])->keyBy('family_key');

        $this->assertEqualsCanonicalizing(
            ['sales', 'purchases', 'expenses', 'crm', 'pos', 'ecommerce', 'subscriptions', 'marketing', 'loyalty'],
            $apps->where('coming_soon', false)->keys()->all(),
        );
        $this->assertSame(self::NOW, $this->catalog());
        $this->assertSame(self::NOW['ecommerce'][1], $apps['ecommerce']['description']);

        // Purchases and Expenses are ready as Lite: a paid plan has that, and counts their Full among what is to come.
        $plans = collect($catalog['packages'])->keyBy('key');
        $this->assertEqualsCanonicalizing(['Sales Lite', 'Purchases Lite', 'Expenses Lite'], $plans['starter']['apps']);
        $this->assertEqualsCanonicalizing(['Sales', 'Purchases Lite', 'Expenses Lite', 'CRM', 'Point of Sale'], $plans['standard']['apps']);
        $this->assertSame(
            Package::where('key', 'standard')->sole()->apps()->where('status', 'coming_soon')->count(),
            $plans['standard']['coming_soon'],
        );
    }

    public function test_every_app_that_is_ready_has_a_page_of_its_own_words(): void
    {
        $ready = Application::where('status', 'available')->get()->keyBy('app_key');

        $this->assertEqualsCanonicalizing(
            ['sales_lite', 'sales', 'purchases_lite', 'expenses_lite', 'crm', 'pos', 'ecommerce', 'subscriptions', 'marketing', 'loyalty'],
            $ready->keys()->all(),
        );
        $ready->each(function (Application $app) {
            $this->assertNotEmpty($app->long_description, $app->app_key);
            $this->assertGreaterThanOrEqual(4, count($app->features ?? []), $app->app_key);
        });

        // Lite has no sales orders, so its line does not name them.
        $this->assertSame('Quotations, proforma invoices and invoices, and the payments for them.', $ready['sales_lite']->description);
        $this->assertStringContainsString('sales orders', $ready['sales']->description);

        // The seventh category whole (13.4): what is not built is listed as coming.
        $coming = Application::where('status', Application::COMING_SOON)->whereHas('category', fn ($category) => $category->where('name', 'Analytics, AI & Integrations'))->pluck('app_key')->all();
        $this->assertEqualsCanonicalizing(['advanced-reports', 'analytics', 'ai-assistant', 'automation', 'integrations', 'api-webhooks', 'data-import', 'migration', 'external-sync'], $coming);
    }

    public function test_words_it_wrote_before_are_brought_up_to_date_and_an_admins_own_are_kept(): void
    {
        $words   = fn (string $key) => Application::where('app_key', $key)->sole()->only(['description', 'long_description', 'features']);
        $now     = ['marketing' => $words('marketing'), 'sales_lite' => $words('sales_lite')];
        $before  = 'Reach your customers with what they agreed to hear about: their consent kept for each purpose and channel, the messages sent in your name, and how each channel stands - with campaigns, audiences and journeys as they come.';
        $feature = ['Consent for each purpose and channel, with where and when it was given', 'Push notifications, SMS, messaging apps, e-mail and phone kept apart', 'Messages sent in your name, with replies to your address', 'How many of your contacts each channel reaches'];
        $loyalty = ['description' => 'Points at our counters.', 'long_description' => 'As our shops explain it.', 'features' => ['One point a dollar']];

        // Marketing's page as it was written first, and Lite with its family's line - which names the orders it has not.
        Application::where('app_key', 'marketing')->sole()->update(['long_description' => $before, 'features' => $feature]);
        Application::where('app_key', 'sales_lite')->sole()->update(['description' => $words('sales')['description']]);
        Application::where('app_key', 'loyalty')->sole()->update($loyalty);
        $this->seed(AppCatalogSeeder::class);

        $this->assertSame($now, ['marketing' => $words('marketing'), 'sales_lite' => $words('sales_lite')]);
        $this->assertSame($loyalty, $words('loyalty'));

        // One of its features changed by an admin: all of it is theirs.
        $theirs = ['long_description' => $before, 'features' => [...array_slice($feature, 0, 3), 'Replies read every day']];
        Application::where('app_key', 'marketing')->sole()->update($theirs);
        $this->seed(AppCatalogSeeder::class);
        $this->assertSame(['description' => $now['marketing']['description'], ...$theirs], $words('marketing'));
    }

    public function test_a_plan_says_how_many_reports_a_business_has_with_its_apps_on(): void
    {
        $plans = collect($this->getJson('/api/v1/catalog')->assertOk()->json('data.packages'))->keyBy('key');

        foreach (['starter', 'standard', 'premium'] as $key) {
            $business = $this->onStandard("On {$key}");
            app(SyncAppsWithPackage::class)->changePackage($business, Package::where('key', $key)->firstOrFail());
            $business->forceFill(['tax_mode' => Workspace::TAXES_ENABLED])->save();

            $this->app['auth']->forgetGuards();
            Sanctum::actingAs($business->user);

            foreach (Application::where('status', 'available')->whereHas('packages', fn ($plan) => $plan->where('key', $key))->orderBy('sort_order')->get() as $app) {
                if ($app->edition->value === 'full') {
                    $this->postJson("/api/v1/apps/{$app->app_key}/activate")->assertOk();
                }
            }

            $this->assertCount($plans[$key]['reports'], $this->getJson('/api/v1/reports')->assertOk()->json('data'), $key);
        }

        $this->assertGreaterThan($plans['starter']['reports'], $plans['standard']['reports']);
        $this->assertGreaterThan($plans['standard']['reports'], $plans['premium']['reports']);
    }

    public function test_a_catalog_filled_before_is_brought_to_the_same_and_back(): void
    {
        $this->fillAsBefore();
        $others  = fn () => Application::whereNotIn('app_key', array_keys(self::NOW))->orderBy('id')->get(['app_key', 'status', 'description'])->toArray();
        $was     = $others();
        $version = CatalogVersion::current();

        $this->migration()->up();

        $this->assertSame(self::NOW, $this->catalog());
        // Every business's cached sidebar and catalog is made afresh.
        $this->assertNotSame($version, CatalogVersion::current());

        $this->migration()->down();

        $this->assertSame(self::BEFORE, $this->catalog());
        $this->assertSame($was, $others());
    }

    public function test_an_admins_own_words_and_statuses_are_kept(): void
    {
        $this->fillAsBefore();
        Application::where('app_key', 'inventory')->update(['status' => Application::UNAVAILABLE]);
        Application::where('app_key', 'purchases')->update(['status' => Application::DEPRECATED, 'description' => 'Everything you buy.']);
        Application::where('app_key', 'ecommerce')->update(['description' => 'Your shop, online.']);

        $this->migration()->up();

        $this->assertSame([
            ...self::NOW,
            'ecommerce' => ['available', 'Your shop, online.'],
            'inventory' => [Application::UNAVAILABLE, self::NOW['inventory'][1]],
            'purchases' => [Application::DEPRECATED, 'Everything you buy.'],
        ], $this->catalog());
    }

    public function test_a_business_that_has_inventory_on_keeps_it_but_cannot_turn_it_on_again(): void
    {
        $this->fillAsBefore();
        $has    = $this->onStandard('Karim Stores');
        $hasNot = $this->onStandard('Rahim Traders');

        Sanctum::actingAs($has->user);
        $this->postJson('/api/v1/apps/inventory/activate')->assertOk();
        $this->postJson('/api/v1/apps/purchases/activate')->assertOk();

        $this->migration()->up();

        // On, with its page in the menu, whatever the catalog says since.
        $this->assertSame(['inventory' => 'active'], $this->states('inventory'));
        $this->assertSame(['purchases_lite' => 'included', 'purchases' => 'active'], $this->states('purchases'));
        $this->assertStringContainsString('/inventory/stock', str_replace('\/', '/', $this->getJson('/api/v1/navigation')->assertOk()->getContent()));

        // Turned off, it stays off until it is built. Purchases goes back to its Lite edition.
        $this->postJson('/api/v1/apps/inventory/deactivate')->assertOk();
        $this->postJson('/api/v1/apps/inventory/activate')->assertUnprocessable()->assertJsonPath('errors.app.0', 'Inventory is not available yet.');
        $this->postJson('/api/v1/apps/purchases/deactivate')->assertOk();
        $this->assertSame(['purchases_lite' => 'active', 'purchases' => 'coming_soon'], $this->states('purchases'));

        // One that never had it is told it is coming.
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($hasNot->user);
        $this->assertSame(['inventory' => 'coming_soon'], $this->states('inventory'));
        $this->postJson('/api/v1/apps/inventory/activate')->assertUnprocessable();
    }
}
