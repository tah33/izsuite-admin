<?php

namespace Tests\Feature;

use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\User\Contact;
use App\Models\User\CustomerSubscriptionPeriod;
use App\Models\User\Location;
use App\Models\User\SalesDocument;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Models\User\WorkspaceMember;
use App\Services\Shared\BusinessCalendar;
use App\Support\Permissions;
use Carbon\CarbonImmutable;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 20 Phase G1: payments on a subscription's invoices (20.25) - each
 * recurring invoice's due day and whether it is overdue, as Sales says, on
 * the subscription's Invoices card and the Recurring Invoices page; the
 * latter's Unpaid and Overdue filters; a payment recorded through Sales on
 * the invoice moving it on.
 */
class CustomerSubscriptionPaymentsTest extends TestCase
{
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const SUBSCRIPTIONS = '/api/v1/subscriptions/subscriptions';

    private const RECURRING = '/api/v1/subscriptions/recurring-invoices';

    private User $user;

    private Workspace $business;

    private Location $dhaka;

    private Contact $karim;

    private array $plan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);

        $this->offerSalesLite();
        $subscriptions = Application::create(['app_key' => 'subscriptions', 'name' => 'Subscriptions', 'family_key' => 'subscriptions', 'edition' => 'full', 'category_id' => Application::sole()->category_id, 'sort_order' => 50, 'is_active' => true, 'status' => 'available']);
        $subscriptions->packages()->attach(Package::pluck('id'));

        $this->user     = $this->signIn();
        $this->business = $this->businessOf($this->user);
        $this->business->forceFill(['base_currency' => 'USD'])->save();
        $this->business->package()->associate(Package::where('key', 'premium')->sole())->save();

        $this->dhaka = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Dhaka', 'code' => 'DHK']);
        $this->karim = $this->business->contacts()->create(['name' => 'Karim Rahman', 'role' => 'customer', 'email' => 'karim@example.test', 'customer_payment_terms' => 7]);
        $support     = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Support Hours', 'unit' => 'Hour', 'sale_price' => '50.00']);

        $this->postJson('/api/v1/apps/subscriptions/activate')->assertOk();

        $this->plan = $this->postJson('/api/v1/subscriptions/plans', [
            'code' => 'GOLD', 'name' => 'Gold', 'currency' => 'USD', 'interval_count' => 1, 'interval_unit' => 'month', 'timing' => 'advance', 'status' => 'active',
            'lines' => [['item_id' => $support->id, 'billing_model' => 'fixed', 'quantity' => '2', 'unit_price' => '50']],
        ])->assertCreated()->json('data');
    }

    private function today(): CarbonImmutable
    {
        return app(BusinessCalendar::class)->today($this->business);
    }

    /** Karim on Gold at Dhaka from today, issued automatically, its first period invoiced by the schedule: $100.00, due in 7 days. */
    private function invoiced(): array
    {
        $subscription = $this->postJson(self::SUBSCRIPTIONS, [
            'contact_id' => $this->karim->id, 'customer_plan_id' => $this->plan['id'], 'plan_version' => 1, 'location_id' => $this->dhaka->id,
            'start_date' => $this->today()->toDateString(), 'lines' => [['quantity' => null]], 'invoice_method' => 'issue', 'status' => 'active', 'agreed' => true,
        ])->assertCreated()->json('data');

        $this->app['auth']->forgetGuards();
        $this->artisan('customer-subscriptions:invoice')->expectsOutput('Billed 1 period.')->assertSuccessful();
        Sanctum::actingAs($this->user);

        return $subscription;
    }

    private function invoiceOf(array $subscription): SalesDocument
    {
        return CustomerSubscriptionPeriod::query()->where('customer_subscription_id', $subscription['id'])->sole()->invoice;
    }

    private function filtered(string $status): array
    {
        return $this->getJson(self::RECURRING."?status={$status}")->assertOk()->json('data.*.id');
    }

    private function pay(SalesDocument $invoice, string $amount): void
    {
        $cash = $this->business->paymentAccounts()->firstOrCreate(['name' => 'Cash'], ['type' => 'cash', 'currency' => 'USD'])->id;

        $this->postJson("/api/v1/sales/invoices/{$invoice->id}/payments", ['payment_date' => $this->today()->toDateString(), 'payment_account_id' => $cash, 'amount' => $amount])->assertCreated();
    }

    public function test_its_invoices_say_when_they_are_due_and_whether_they_are_overdue(): void
    {
        $subscription = $this->invoiced();
        $invoice      = $this->invoiceOf($subscription);
        $period       = CustomerSubscriptionPeriod::query()->sole()->id;
        $due          = $this->today()->addDays(7)->toDateString();

        // Issued today, due in 7 days: unpaid, not overdue - with what Record Payment needs.
        $this->getJson(self::SUBSCRIPTIONS."/{$subscription['id']}/invoices")->assertOk()
            ->assertJsonPath('data.0.invoice.due_date', $due)
            ->assertJsonPath('data.0.invoice.overdue', false)
            ->assertJsonPath('data.0.invoice.location_id', $this->dhaka->id)
            ->assertJsonPath('data.0.invoice.net_total', '100.00')
            ->assertJsonPath('data.0.invoice.balance_due', '100.00');
        $this->assertSame([$period], $this->filtered('unpaid'));
        $this->assertSame([], $this->filtered('overdue'));

        // The day after its due day: overdue, on both lists.
        $this->travelTo($this->today()->addDays(8)->setTime(10, 0));
        $this->getJson(self::SUBSCRIPTIONS."/{$subscription['id']}/invoices")->assertOk()->assertJsonPath('data.0.invoice.overdue', true);
        $this->getJson(self::RECURRING)->assertOk()->assertJsonPath('data.0.invoice.overdue', true);
        $this->assertSame([$period], $this->filtered('overdue'));

        // Part of it paid through Sales: still overdue, its balance less.
        $this->pay($invoice, '40');
        $this->getJson(self::SUBSCRIPTIONS."/{$subscription['id']}/invoices")->assertOk()
            ->assertJsonPath('data.0.invoice.payment_status', 'partially_paid')
            ->assertJsonPath('data.0.invoice.balance_due', '60.00')
            ->assertJsonPath('data.0.invoice.overdue', true);
        $this->assertSame([$period], $this->filtered('overdue'));

        // The rest paid: neither unpaid nor overdue.
        $this->pay($invoice, '60');
        $this->getJson(self::SUBSCRIPTIONS."/{$subscription['id']}/invoices")->assertOk()
            ->assertJsonPath('data.0.invoice.payment_status', 'paid')
            ->assertJsonPath('data.0.invoice.overdue', false);
        $this->assertSame([], $this->filtered('unpaid'));
        $this->assertSame([], $this->filtered('overdue'));
        $this->assertSame([$period], $this->filtered('issued'));
    }

    public function test_a_member_who_may_not_see_sales_values_sees_no_amounts(): void
    {
        $subscription = $this->invoiced();
        $this->travelTo($this->today()->addDays(8)->setTime(10, 0));

        $viewer = User::factory()->create();
        $role   = $this->business->roles()->create(['name' => 'Viewer', 'permissions' => Permissions::expand(['subscriptions.subscriptions.view'])]);
        $this->business->members()->create(['user_id' => $viewer->id, 'status' => 'active', 'role_id' => $role->id, 'location_access' => WorkspaceMember::ALL_LOCATIONS]);
        Sanctum::actingAs($viewer);

        // Its due day and Overdue shown; its amounts - the total before tax too - not.
        $this->getJson(self::SUBSCRIPTIONS."/{$subscription['id']}/invoices")->assertOk()
            ->assertJsonPath('data.0.invoice.overdue', true)
            ->assertJsonPath('data.0.invoice.net_total', null)
            ->assertJsonPath('data.0.invoice.balance_due', null);
    }
}
