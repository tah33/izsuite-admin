<?php

namespace Tests\Feature;

use App\Models\Admin\Currency;
use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\Notifications\Notice;
use App\Services\Shared\Notifications\Notifier;
use App\Support\NotificationKinds;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as ApiRoute;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\MakesSalesDocuments;
use Tests\Concerns\OffersExpensesLite;
use Tests\Concerns\OffersPurchasesLite;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * What a business's Activity Log (Doc 11 section 24) leaves out: requests that
 * only work something out - totals, prices, a quote, a preview - or mark a
 * notification read, by their route's `unlogged` marker (SkipActivityLog), and
 * saves that change nothing. Saving and issuing are named as ever; raw lines
 * written before the marker are kept, but not shown. Wednesday 28 October 2026.
 */
class UnloggedRequestsTest extends TestCase
{
    use MakesSalesDocuments;
    use OffersExpensesLite;
    use OffersPurchasesLite;
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private User $user;

    private Workspace $business;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        Currency::firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'symbol' => '$', 'is_default' => true, 'is_active' => true]);

        $this->offerSalesLite();
        $this->offerPurchasesLite();
        $this->offerExpensesLite();
        Application::create(['app_key' => 'sales', 'name' => 'Sales', 'family_key' => 'sales', 'edition' => 'full', 'category_id' => Application::value('category_id'), 'sort_order' => 10, 'is_active' => true, 'status' => 'available'])
            ->packages()->attach(Package::pluck('id'));

        $this->travelTo(Carbon::parse('2026-10-28 10:00:00', 'UTC'));
        $this->user     = $this->signIn();
        $this->business = $this->businessOf($this->user);
        $this->setUpSales();
        $this->postJson('/api/v1/apps/sales/activate')->assertOk();
    }

    /** What $do adds to the Activity Log, oldest first - as written, whatever the business is shown of it. */
    private function adds(callable $do): array
    {
        $last = (int) ActivityLog::max('id');

        $do();

        return ActivityLog::where('id', '>', $last)->orderBy('id')->pluck('description')->all();
    }

    public function test_working_out_totals_and_prices_adds_no_entry_while_saving_and_issuing_do(): void
    {
        $lines = [['quantity' => '3', 'unit_price' => '10.00', 'tax_rate_id' => $this->vat->id]];

        $this->assertSame([], $this->adds(function () use ($lines) {
            $this->postJson('/api/v1/sales/calculate', $this->invoice())->assertOk()->assertJsonPath('data.grand_total', '335.50');
            $this->postJson('/api/v1/sales/prices', ['currency' => 'USD', 'date' => '2026-10-28', 'lines' => [['key' => 'a', 'item_id' => $this->chair->id, 'quantity' => '2']]])->assertOk();
            $this->postJson('/api/v1/purchases/calculate', ['lines' => $lines])->assertOk()->assertJsonPath('data.grand_total', '34.50');
            $this->postJson('/api/v1/expenses/calculate', ['lines' => $lines])->assertOk()->assertJsonPath('data.grand_total', '34.50');
        }));

        $id = 0;
        $this->assertSame(['Added draft invoice for "Uddin Traders"', 'Issued invoice INV-00001'], $this->adds(function () use (&$id) {
            $id = $this->issuedInvoice();
        }));

        // Nor does what a credit note for it would come to.
        $credit = ['lines' => [['source_line_id' => $this->lineOf($id, 0), 'quantity' => '1', 'unit_price' => '150.00']]];
        $this->assertSame([], $this->adds(fn () => $this->postJson("/api/v1/sales/invoices/{$id}/credit-notes/calculate", $credit)->assertOk()));
    }

    public function test_every_route_that_only_works_something_out_is_marked(): void
    {
        $marked = fn (ApiRoute $route) => in_array('unlogged', $route->gatherMiddleware(), true);
        $writes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn (ApiRoute $route) => array_diff($route->methods(), ['GET', 'HEAD']) && in_array('auth:sanctum', $route->gatherMiddleware(), true))
            ->keyBy(fn (ApiRoute $route) => (string) $route->getName());
        $works  = $writes->filter(fn (ApiRoute $route, string $name) => preg_match('/\.(calculate|quote|preview)$/', $name));

        $this->assertGreaterThanOrEqual(13, $works->count());
        $this->assertSame([], $works->reject($marked)->keys()->all());

        // The others that change nothing, which no ending of their name tells apart.
        foreach (['api.sales.prices', 'api.notifications.read', 'api.notifications.read-all', 'api.subscription.card.checkout', 'api.subscription.card.setup'] as $name) {
            $this->assertTrue($marked($writes[$name]), $name);
        }
    }

    public function test_the_marker_leaves_out_the_raw_line_but_not_an_entry_written_by_name(): void
    {
        $done = fn () => response()->json(['message' => 'Done.']);

        Route::middleware(['api', 'auth:sanctum'])->prefix('api/v1/test-log')->group(function () use ($done) {
            Route::post('/plain', $done);
            Route::post('/marked', $done)->middleware('unlogged');
            Route::post('/named', function () use ($done) {
                ActivityLogService::record('viewed', 'Checked a balance');

                return $done();
            })->middleware('unlogged');
        });

        $post = fn (string $route) => $this->adds(fn () => $this->postJson("/api/v1/test-log/{$route}")->assertOk());

        $this->assertSame(['POST api/v1/test-log/plain completed with status 200'], $post('plain'));
        $this->assertSame([], $post('marked'));
        $this->assertSame(['Checked a balance'], $post('named'));
    }

    public function test_reading_notifications_adds_no_entry(): void
    {
        app(Notifier::class)->send($this->business, [$this->user], new Notice('apps.activated', 'apps.activated:test', 'Sales is turned on'));
        $id = $this->getJson('/api/v1/notifications')->assertOk()->json('data.0.id');

        $this->assertSame([], $this->adds(fn () => $this->postJson("/api/v1/notifications/{$id}/read")->assertOk()->assertJsonPath('data.read', true)));
        $this->assertSame([], $this->adds(fn () => $this->postJson('/api/v1/notifications/read')->assertOk()));
    }

    public function test_a_save_is_named_once_and_the_same_again_adds_no_entry(): void
    {
        $invoice = $this->issuedInvoice();
        $role    = $this->business->roles()->create(['name' => 'Cashier', 'permissions' => []])->id;
        $quiet   = ['apps' => ['in_app' => false, 'email' => false]];

        $saves = [
            'Made a secure link to invoice INV-00001'                                                        => fn () => $this->postJson("/api/v1/sales/invoices/{$invoice}/link"),
            'Changed the credit control of Uddin Traders: limit USD 400.00, buys on credit, going over warns' => fn () => $this->putJson("/api/v1/sales/customers/{$this->customer->id}/credit", ['credit_limit' => '400.00', 'credit_sales' => true, 'credit_action' => 'warn', 'credit_warning' => null]),
            'Switched off role "Cashier"'                                                                    => fn () => $this->postJson("/api/v1/roles/{$role}/deactivate"),
            'Changed which notifications the business sends: Apps'                                           => fn () => $this->putJson('/api/v1/business-settings/notifications', ['preferences' => NotificationKinds::resolve($quiet)]),
            'Changed which notifications they receive: Apps'                                                 => fn () => $this->putJson('/api/v1/profile/notifications', ['preferences' => NotificationKinds::resolve($quiet, user: true)]),
        ];

        foreach ($saves as $entry => $save) {
            $this->assertSame([$entry], $this->adds(fn () => $save()->assertSuccessful()));
            $this->assertSame([], $this->adds(fn () => $save()->assertSuccessful()), "{$entry}, again");
        }
    }

    public function test_old_raw_lines_of_requests_that_changed_nothing_are_kept_but_not_shown(): void
    {
        ActivityLog::query()->delete();

        $rafi = User::factory()->create(['first_name' => 'Rafi', 'last_name' => 'Ahmed']);
        $raw  = fn (User $user, string $path, string $route) => ActivityLog::create([
            'user_id' => $user->id, 'workspace_id' => $this->business->id, 'action' => 'created', 'description' => "POST {$path} completed with status 200",
            'properties' => ['source' => 'api_auto', 'http_method' => 'POST', 'path' => "/{$path}", 'route_name' => $route, 'route_uri' => $path, 'status_code' => 200],
        ]);

        $raw($rafi, 'api/v1/sales/calculate', 'api.sales.calculate');
        $raw($rafi, 'api/v1/notifications/read', 'api.notifications.read-all');
        $raw($this->user, 'api/v1/pos/lock', 'api.pos.lock');
        ActivityLog::create(['user_id' => $this->user->id, 'workspace_id' => $this->business->id, 'action' => 'exported', 'description' => 'Exported contacts']);

        // A raw line that is all there is to show for a real change - a register locked - stays.
        $list = $this->getJson('/api/v1/activity-log')->assertOk()->assertJsonPath('pagination.total', 2);
        $this->assertSame(['Exported contacts', 'POST api/v1/pos/lock completed with status 200'], array_column($list->json('data'), 'description'));
        $this->getJson('/api/v1/activity-log?search=calculate')->assertOk()->assertJsonCount(0, 'data');

        // Rafi has nothing left to be shown, so is not offered in its user filter.
        $this->assertSame([$this->user->id], array_column($this->getJson('/api/v1/activity-log/users')->assertOk()->json('data'), 'id'));
        $this->assertSame(4, ActivityLog::count());
    }
}
