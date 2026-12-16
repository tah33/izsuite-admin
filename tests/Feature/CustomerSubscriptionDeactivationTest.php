<?php

namespace Tests\Feature;

use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionPaymentReport;
use App\Models\User\DocumentLink;
use App\Models\User\Location;
use App\Models\User\PaymentAccount;
use App\Models\User\SalesDocument;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Models\User\WorkspaceMember;
use App\Services\Shared\BusinessCalendar;
use App\Support\Permissions;
use Carbon\CarbonImmutable;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 20 Phase J4: Subscriptions turned off (20.38) - what it stops, said
 * beforehand; nothing made, reminded or reported while it is off; caught up
 * once it is on again - and the data rules' gaps (20.39): a location
 * subscriptions are billed from kept, a merged customer's portal link
 * following its subscriptions.
 */
class CustomerSubscriptionDeactivationTest extends TestCase
{
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const SUBSCRIPTIONS = '/api/v1/subscriptions/subscriptions';

    private const SETTINGS = '/api/v1/business-settings/subscriptions';

    private User $user;

    private Workspace $business;

    private Location $dhaka;

    private PaymentAccount $bank;

    private int $support;

    /** The customers' ids by first name. */
    private array $contacts = [];

    /** The plans' ids by code. */
    private array $plans = [];

    /** The subscriptions' ids by name. */
    private array $id = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        Mail::fake();
        // The PDFs e-mails carry.
        Http::fake(['*/forms/chromium/convert/html' => Http::response('%PDF-1.7 fake', 200)]);

        $this->offerSalesLite();
        $subscriptions = Application::create(['app_key' => 'subscriptions', 'name' => 'Subscriptions', 'family_key' => 'subscriptions', 'edition' => 'full', 'category_id' => Application::sole()->category_id, 'sort_order' => 50, 'is_active' => true, 'status' => 'available']);
        $subscriptions->packages()->attach(Package::pluck('id'));

        $this->user     = $this->signIn();
        $this->business = $this->businessOf($this->user);
        $this->business->forceFill(['base_currency' => 'USD'])->save();
        $this->business->package()->associate(Package::where('key', 'premium')->sole())->save();

        $this->dhaka = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Dhaka', 'code' => 'DHK']);
        $this->bank  = $this->business->paymentAccounts()->create(['type' => 'bank', 'name' => 'City Bank', 'currency' => 'USD', 'bank_name' => 'City Bank PLC', 'holder_name' => 'Billing Starter', 'account_number' => '1234567890', 'show_on_documents' => true]);

        foreach (['Karim' => 'Karim Rahman', 'Nadia' => 'Nadia Islam', 'Rafiq' => 'Rafiq Ahmed'] as $first => $name) {
            $this->contacts[$first] = $this->business->contacts()->create(['name' => $name, 'role' => 'customer', 'customer_payment_terms' => 10, 'email' => strtolower($first).'@example.test'])->id;
        }

        $this->support = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Support Hours', 'unit' => 'Each', 'sale_price' => '1.00'])->id;
        $this->postJson('/api/v1/apps/subscriptions/activate')->assertOk();
        $this->plan('GOLD', [['item_id' => $this->support, 'billing_model' => 'fixed', 'quantity' => '1', 'unit_price' => '100']]);
    }

    private function plan(string $code, array $lines): void
    {
        $this->plans[$code] = $this->postJson('/api/v1/subscriptions/plans', [
            'code' => $code, 'name' => ucfirst(strtolower($code)), 'currency' => 'USD', 'interval_count' => 1, 'interval_unit' => 'month', 'timing' => 'advance',
            'proration' => 'immediate', 'status' => 'active', 'lines' => $lines,
        ])->assertCreated()->json('data.id');
    }

    private function onDay(string $day): void
    {
        $this->travelTo(CarbonImmutable::parse("{$day} 10:00", app(BusinessCalendar::class)->timezone($this->business)));
    }

    /** $first's subscription $name to $code - of $lines lines - at $location (Dhaka) from today: active, its invoices issued, unless a draft. */
    private function subscribe(string $name, string $code, string $first, string $status = 'active', int $lines = 1, ?Location $location = null): void
    {
        $this->id[$name] = $this->postJson(self::SUBSCRIPTIONS, [
            'contact_id' => $this->contacts[$first], 'customer_plan_id' => $this->plans[$code], 'plan_version' => 1, 'location_id' => ($location ?? $this->dhaka)->id,
            'start_date' => app(BusinessCalendar::class)->today($this->business)->toDateString(), 'lines' => array_fill(0, $lines, ['quantity' => null]),
            'invoice_method' => 'issue', 'status' => $status, 'agreed' => true,
        ])->assertCreated()->json('data.id');
    }

    /** The schedule's hourly run, as the scheduler runs it - no one signed in. */
    private function invoice(): void
    {
        $this->app['auth']->forgetGuards();
        $this->artisan('customer-subscriptions:invoice')->assertSuccessful();
        Sanctum::actingAs($this->user);
    }

    /** Subscription $name's $sequence-th billing period - from 1 - if it has come to be. */
    private function periodOf(string $name, int $sequence = 1): ?object
    {
        return DB::table('customer_subscription_periods')->where('customer_subscription_id', $this->id[$name])->where('kind', 'period')->where('sequence', $sequence - 1)->first();
    }

    private function invoiceOf(string $name): SalesDocument
    {
        return SalesDocument::query()->findOrFail($this->periodOf($name)->sales_document_id);
    }

    /** The page of the payment link of subscription $name's first invoice, made now. */
    private function payPage(string $name): string
    {
        $this->postJson("/api/v1/subscriptions/recurring-invoices/{$this->periodOf($name)->id}/payment-link")->assertOk();

        return '/d/'.DocumentLink::query()->latest('id')->firstOrFail()->token;
    }

    /** The customer's word, on the payment link's page $page, that they paid $amount today into City Bank. */
    private function reportPaid(string $page, string $amount): TestResponse
    {
        return $this->post("{$page}/payment", ['amount' => $amount, 'paid_on' => CarbonImmutable::now()->toDateString(), 'payment_account_id' => $this->bank->id, 'reference' => 'TRX-1', 'name' => 'Karim']);
    }

    private function number(string $name): string
    {
        return CustomerSubscription::query()->findOrFail($this->id[$name])->number;
    }

    /** One who may use the business under $permissions, at every location. */
    private function member(array $permissions): User
    {
        $member = User::factory()->create();
        $this->business->members()->create(['user_id' => $member->id, 'status' => 'active', 'location_access' => WorkspaceMember::ALL_LOCATIONS,
            'role_id' => $this->business->roles()->create(['name' => 'Role '.$member->id, 'permissions' => Permissions::expand($permissions)])->id]);

        return $member;
    }

    public function test_turning_subscriptions_off_says_what_it_stops_and_what_is_still_open(): void
    {
        // Metered: 50.00 a month, and API Calls over 100 at 0.50 each.
        $this->onDay('2026-11-01');
        $calls = $this->postJson('/api/v1/subscriptions/usage-metrics', ['code' => 'CALLS', 'name' => 'API Calls', 'unit' => 'call'])->assertCreated()->json('data.id');
        $this->plan('METERED', [
            ['item_id' => $this->support, 'billing_model' => 'fixed', 'quantity' => '1', 'unit_price' => '50'],
            ['item_id' => $this->support, 'billing_model' => 'metered', 'usage_metric_id' => $calls, 'included_quantity' => '100', 'unit_price' => '0.50'],
        ]);

        // A - Karim on Gold - B - Nadia on Gold - and D - Karim on Metered - invoiced, B's paid; C - Rafiq on Gold - a draft.
        $this->subscribe('A', 'GOLD', 'Karim');
        $this->subscribe('B', 'GOLD', 'Nadia');
        $this->subscribe('C', 'GOLD', 'Rafiq', 'draft');
        $this->subscribe('D', 'METERED', 'Karim', 'active', 2);
        $this->invoice();
        $this->postJson("/api/v1/sales/invoices/{$this->invoiceOf('B')->id}/payments", [
            'payment_date' => '2026-11-01', 'payment_account_id' => $this->bank->id, 'amount' => '100.00', 'method' => 'cheque', 'reference' => 'CHQ-1',
        ])->assertCreated();

        // Karim's portal link sent, Nadia's sent and taken back; Gold on sale online; Karim says he paid A's; 20 calls of D's waiting to be approved.
        $this->postJson(self::SUBSCRIPTIONS."/{$this->id['A']}/portal-link")->assertOk();
        $this->postJson(self::SUBSCRIPTIONS."/{$this->id['B']}/portal-link")->assertOk();
        $this->deleteJson(self::SUBSCRIPTIONS."/{$this->id['B']}/portal-link")->assertOk();
        DB::table('catalog_products')->insert([
            'workspace_id' => $this->business->id, 'item_id' => $this->support, 'title' => 'Gold Membership', 'slug' => 'gold-membership', 'status' => 'published',
            'sales_method' => 'subscription', 'customer_plan_id' => $this->plans['GOLD'], 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->reportPaid($this->payPage('A'), '100.00')->assertSessionHasNoErrors();
        Sanctum::actingAs($this->member(['subscriptions.usage.record']));
        $this->postJson(self::SUBSCRIPTIONS."/{$this->id['D']}/usage", ['usage_metric_id' => $calls, 'used_on' => '2026-11-01', 'quantity' => '20'])->assertCreated();
        Sanctum::actingAs($this->user);

        $running = 'The schedule, for 3 running subscriptions: invoices on their days, payment reminders and Past Due steps, and the trials, pauses, changes, renewals and cancellations falling due. '
            .'Turned on again, it catches up: the periods that fell due meanwhile are invoiced late, %s, as Settings → Customer Subscriptions says.';
        $this->getJson('/api/v1/apps/subscriptions/deactivation')->assertOk()
            ->assertJsonPath('data.open_items', [
                ['label' => 'Draft subscriptions', 'count' => 1],
                ['label' => 'Usage waiting for approval', 'count' => 1],
                ['label' => 'Reported payments to check', 'count' => 1],
            ])
            ->assertJsonPath('data.stops', [
                sprintf($running, "as each subscription's invoices are sent"),
                'The customer portal, for 1 customer with a link.',
                'Selling 1 plan online: an order for one is confirmed once it is on again.',
                'Payments reported through the payment links of 2 unpaid invoices.',
            ]);

        // Missed invoices made as drafts: so it says; and no other app says it stops anything.
        $this->putJson(self::SETTINGS, ['subscription_prefix' => 'SUB-', 'default_interval_count' => 1, 'default_interval_unit' => 'month', 'default_timing' => 'advance', 'missed_invoices' => 'draft'])->assertOk();
        $this->getJson('/api/v1/apps/subscriptions/deactivation')->assertJsonPath('data.stops.0', sprintf($running, 'as drafts to review'));
        $this->getJson('/api/v1/apps/sales_lite/deactivation')->assertOk()->assertJsonPath('data.stops', []);
    }

    public function test_while_it_is_off_nothing_is_made_or_reported_and_turned_on_again_it_catches_up(): void
    {
        $this->putJson(self::SETTINGS, ['subscription_prefix' => 'SUB-', 'default_interval_count' => 1, 'default_interval_unit' => 'month', 'default_timing' => 'advance', 'missed_invoices' => 'draft'])->assertOk();

        // 1 Nov 2026: A - Karim on Gold - invoiced; 20 Nov: its invoice's payment link, and Karim's portal link.
        $this->onDay('2026-11-01');
        $this->subscribe('A', 'GOLD', 'Karim');
        $this->invoice();
        $this->onDay('2026-11-20');
        $page   = $this->payPage('A');
        $portal = $this->postJson(self::SUBSCRIPTIONS."/{$this->id['A']}/portal-link")->assertOk()->json('data.link.url');
        $this->get($page)->assertOk()->assertSee('id="pay"', false);
        $this->get($portal)->assertOk()->assertSeeText($this->number('A'));

        // 25 Nov: Subscriptions turned off.
        $this->onDay('2026-11-25');
        $this->postJson('/api/v1/apps/subscriptions/deactivate')->assertOk();

        // 1 Dec: nothing made; the invoice's page takes no payment reported - one sent is refused - and the portal is closed.
        $this->onDay('2026-12-01');
        $this->invoice();
        $this->assertNull($this->periodOf('A', 2)?->sales_document_id);
        $this->assertSame(1, SalesDocument::query()->count());
        $this->get($page)->assertOk()->assertDontSee('id="pay"', false)->assertSeeText($this->invoiceOf('A')->number);
        $this->reportPaid($page, '100.00')->assertSessionHasErrorsIn('payment', ['amount' => 'Payments are not reported here just now: please contact us to pay this invoice.']);
        $this->assertSame(0, CustomerSubscriptionPaymentReport::query()->count());
        $this->get($portal)->assertStatus(410);

        // 5 Dec: on again - the run catches up, A's December invoice made late, as a draft to review; the links work again.
        $this->onDay('2026-12-05');
        $this->postJson('/api/v1/apps/subscriptions/activate')->assertOk();
        $this->invoice();
        $december = $this->periodOf('A', 2);
        $this->assertSame(['2026-12-01', 'invoiced', 'draft', true], [substr((string) $december->bill_on, 0, 10), $december->status, $december->sent_as, (bool) $december->late]);
        $this->assertTrue(SalesDocument::query()->findOrFail($december->sales_document_id)->isDraft());
        $this->get($page)->assertOk()->assertSee('id="pay"', false);
        $this->reportPaid($page, '100.00')->assertSessionHasNoErrors();
        $this->assertSame(1, CustomerSubscriptionPaymentReport::query()->count());
        $this->get($portal)->assertOk()->assertSeeText($this->number('A'));
    }

    public function test_a_location_subscriptions_are_billed_from_is_kept_and_a_merged_customers_portal_link_follows(): void
    {
        // 1 Nov 2026: a draft - Rafiq on Gold - at Sylhet, before any invoice: Sylhet is kept until the draft goes.
        $this->onDay('2026-11-01');
        $sylhet = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Sylhet', 'code' => 'SYL']);
        $this->subscribe('S', 'GOLD', 'Rafiq', 'draft', 1, $sylhet);
        $this->deleteJson("/api/v1/locations/{$sylhet->id}")->assertStatus(409)
            ->assertJsonPath('message', 'Subscriptions are billed from this location, so it cannot be deleted. Deactivate it instead.');
        $this->deleteJson(self::SUBSCRIPTIONS."/{$this->id['S']}")->assertOk();
        $this->deleteJson("/api/v1/locations/{$sylhet->id}")->assertOk();

        // A - Karim on Gold at Dhaka - invoiced; Dhaka deactivated on 10 Nov: A is billed there on 1 Dec all the same.
        $this->subscribe('A', 'GOLD', 'Karim');
        $this->invoice();
        $this->onDay('2026-11-10');
        $this->postJson("/api/v1/locations/{$this->dhaka->id}/deactivate")->assertOk();
        $this->onDay('2026-12-01');
        $this->invoice();
        $this->assertNotNull($this->periodOf('A', 2)?->sales_document_id);
        $this->assertSame($this->dhaka->id, SalesDocument::query()->findOrFail($this->periodOf('A', 2)->sales_document_id)->location_id);

        // Karim twice over: "K. Rahman", with E - on Gold - each with a portal link, merged into Karim: both links show A and E, now Karim's.
        $this->postJson("/api/v1/locations/{$this->dhaka->id}/activate")->assertOk();
        $this->contacts['Twin'] = $this->business->contacts()->create(['name' => 'K. Rahman', 'role' => 'customer', 'customer_payment_terms' => 10, 'email' => 'k.rahman@example.test'])->id;
        $this->subscribe('E', 'GOLD', 'Twin');
        $own    = $this->postJson(self::SUBSCRIPTIONS."/{$this->id['A']}/portal-link")->assertOk()->json('data.link.url');
        $portal = $this->postJson(self::SUBSCRIPTIONS."/{$this->id['E']}/portal-link")->assertOk()->json('data.link.url');
        $this->postJson("/api/v1/contacts/{$this->contacts['Karim']}/merge", ['merged_id' => $this->contacts['Twin']])->assertOk();
        $this->assertSame([$this->contacts['Karim'], $this->contacts['Karim']], DB::table('customer_portal_links')->orderBy('id')->pluck('contact_id')->all());
        $this->get($portal)->assertOk()->assertSeeText($this->number('E'))->assertSeeText($this->number('A'));
        $this->get($own)->assertOk()->assertSeeText($this->number('E'))->assertSeeText($this->number('A'));

        // Revoked from either subscription, neither link opens anything more.
        $this->deleteJson(self::SUBSCRIPTIONS."/{$this->id['A']}/portal-link")->assertOk()->assertJsonPath('data.link', null);
        $this->getJson(self::SUBSCRIPTIONS."/{$this->id['E']}/portal-link")->assertOk()->assertJsonPath('data.link', null);
        $this->get($own)->assertStatus(410);
        $this->get($portal)->assertStatus(410);
    }
}
