<?php

namespace Tests\Feature;

use App\Models\Admin\Role;
use App\Models\Billing\Package;
use App\Models\Frontend\AppDependency;
use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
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
use Tests\Concerns\PricesPlans;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 20 Phases J4 and J5a: Subscriptions turned off (20.38) - what it
 * stops, said beforehand as 20.38 lists it; nothing made or reminded while
 * it is off, its issued invoices still payable; caught up once it is on
 * again, the billing periods it missed reviewed first (J5b); a move down
 * that turns it off warns of it beforehand, and is made once that is
 * reviewed - and the data rules' gaps (20.39): a location subscriptions are
 * billed from kept, a merged customer's portal links following their
 * subscriptions.
 */
class CustomerSubscriptionDeactivationTest extends TestCase
{
    use OffersSalesLite;
    use PricesPlans;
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

    private function plan(string $code, array $lines, array $fields = []): void
    {
        $this->plans[$code] = $this->postJson('/api/v1/subscriptions/plans', [
            'code' => $code, 'name' => ucfirst(strtolower($code)), 'currency' => 'USD', 'interval_count' => 1, 'interval_unit' => 'month', 'timing' => 'advance',
            'proration' => 'immediate', 'status' => 'active', 'lines' => $lines, ...$fields,
        ])->assertCreated()->json('data.id');
    }

    /** Settings → Customer Subscriptions saved: its form's required fields, and $data. */
    private function settings(array $data): void
    {
        $this->putJson(self::SETTINGS, ['subscription_prefix' => 'SUB-', 'default_interval_count' => 1, 'default_interval_unit' => 'month', 'default_timing' => 'advance', ...$data])->assertOk();
    }

    private function onDay(string $day): void
    {
        $this->travelTo(CarbonImmutable::parse("{$day} 10:00", app(BusinessCalendar::class)->timezone($this->business)));
    }

    /** $first's subscription $name to $code - of $lines lines - at $location (Dhaka) from today: active, its invoices issued, unless a draft - as $fields say otherwise. */
    private function subscribe(string $name, string $code, string $first, string $status = 'active', int $lines = 1, ?Location $location = null, array $fields = []): void
    {
        $this->id[$name] = $this->postJson(self::SUBSCRIPTIONS, [
            'contact_id' => $this->contacts[$first], 'customer_plan_id' => $this->plans[$code], 'plan_version' => 1, 'location_id' => ($location ?? $this->dhaka)->id,
            'start_date' => app(BusinessCalendar::class)->today($this->business)->toDateString(), 'lines' => array_fill(0, $lines, ['quantity' => null]),
            'invoice_method' => 'issue', 'status' => $status, 'agreed' => true, ...$fields,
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
        // A Past Due subscription suspended after 14 days unpaid, cancelled after 30; Metered: 50.00 a month, and API Calls over 100 at 0.50 each; Trial: 100.00 after 14 days free.
        $this->settings(['suspend_after_days' => 14, 'cancel_after_days' => 30]);
        $this->onDay('2026-11-01');
        $this->plan('TRIAL', [['item_id' => $this->support, 'billing_model' => 'fixed', 'quantity' => '1', 'unit_price' => '100']], ['trial_days' => 14]);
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
        // On sale since its first day, though its status still says scheduled.
        DB::table('catalog_products')->insert([
            'workspace_id' => $this->business->id, 'item_id' => $this->support, 'title' => 'Gold Membership', 'slug' => 'gold-membership', 'status' => 'scheduled', 'available_from' => '2026-10-30',
            'sales_method' => 'subscription', 'customer_plan_id' => $this->plans['GOLD'], 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->reportPaid($this->payPage('A'), '100.00')->assertSessionHasNoErrors();
        Sanctum::actingAs($this->member(['subscriptions.usage.record']));
        $this->postJson(self::SUBSCRIPTIONS."/{$this->id['D']}/usage", ['usage_metric_id' => $calls, 'used_on' => '2026-11-01', 'quantity' => '20'])->assertCreated();
        Sanctum::actingAs($this->user);

        // 20 Nov: A's and D's invoices, due on 11 Nov, unpaid - Karim Past Due; E - Nadia on Trial - begins, free to 4 Dec.
        $this->onDay('2026-11-20');
        $this->invoice();
        $this->subscribe('E', 'TRIAL', 'Nadia', fields: ['trial_end_date' => '2026-12-04']);
        $this->assertSame(['past_due', 'past_due', null, 'trialing'], [
            CustomerSubscription::query()->findOrFail($this->id['A'])->dunning, CustomerSubscription::query()->findOrFail($this->id['D'])->dunning,
            CustomerSubscription::query()->findOrFail($this->id['B'])->dunning, CustomerSubscription::query()->findOrFail($this->id['E'])->status,
        ]);

        // As 20.38 lists it - the next invoices of A, B and D on 1 Dec within the 30 days; no automatic payment schedule to stop.
        $upcoming = "Upcoming invoices: 3 in the next 30 days, not made while it is off. Turned on again, the periods that fell due meanwhile are invoiced late, %s, as Settings → Customer Subscriptions says.";
        $this->getJson('/api/v1/apps/subscriptions/deactivation')->assertOk()
            ->assertJsonPath('data.open_items', [
                ['label' => 'Draft subscriptions', 'count' => 1],
                ['label' => 'Usage waiting for approval', 'count' => 1],
                ['label' => 'Reported payments to check', 'count' => 1],
            ])
            ->assertJsonPath('data.stops', [
                'Active subscriptions: 3. Their renewals, plan changes and cancellations falling due wait until it is on again.',
                sprintf($upcoming, "as each subscription's invoices are sent"),
                'Trials: 1. One that ends meanwhile turns into a paid subscription, or ends, once it is on again.',
                'Past-due customers: 1. Until it is on again no payment reminder is sent and no subscription is marked Past Due; paying meanwhile still clears it.',
                'Service-access automations: suspending a Past Due subscription after 14 days unpaid and cancelling it after 30 stop until it is on again; paying still lifts a suspension.',
                'Customer portal: 1 customer with a link. It is closed until it is on again.',
                'Plans sold online: 1. None can be bought until it is on again, and an order for one is confirmed once it is.',
            ]);

        // Missed invoices made as drafts, and no suspension: so it says; and no other app says it stops anything.
        $this->settings(['missed_invoices' => 'draft', 'suspend_after_days' => null]);
        $this->getJson('/api/v1/apps/subscriptions/deactivation')
            ->assertJsonPath('data.stops.1', sprintf($upcoming, 'as drafts to review'))
            ->assertJsonPath('data.stops.4', 'Service-access automations: cancelling a Past Due subscription after 30 days unpaid stops until it is on again.');
        // Sales Lite says nothing of its own - but Subscriptions, needing it, goes with it and says what it stops.
        AppDependency::create(['app_id' => Application::query()->where('app_key', 'subscriptions')->value('id'), 'requires_family' => 'sales', 'min_edition' => 'lite']);
        $this->getJson('/api/v1/apps/sales_lite/deactivation')->assertOk()->assertJsonPath('data.dependents', ['Subscriptions'])
            ->assertJsonPath('data.stops.0', 'Subscriptions - Active subscriptions: 3. Their renewals, plan changes and cancellations falling due wait until it is on again.');
    }

    public function test_while_it_is_off_nothing_is_made_its_invoices_stay_payable_and_turned_on_again_it_catches_up(): void
    {
        // 1 Nov 2026: A - Karim on Gold - B - Nadia on Gold - and F - Rafiq on Gold - invoiced; 20 Nov: A's invoice's payment link, Karim's portal link,
        // B cancelled at its period's end, F paused with its billing going on, and E - Nadia on Trial - free to 4 Dec.
        $this->onDay('2026-11-01');
        $this->plan('TRIAL', [['item_id' => $this->support, 'billing_model' => 'fixed', 'quantity' => '1', 'unit_price' => '100']], ['trial_days' => 14]);
        $this->subscribe('A', 'GOLD', 'Karim');
        $this->subscribe('B', 'GOLD', 'Nadia');
        $this->subscribe('F', 'GOLD', 'Rafiq');
        $this->invoice();
        $this->onDay('2026-11-20');
        $this->subscribe('E', 'TRIAL', 'Nadia', fields: ['trial_end_date' => '2026-12-04']);
        $this->postJson(self::SUBSCRIPTIONS."/{$this->id['B']}/cancellation", ['when' => 'period_end', 'reason' => 'Moving away', 'requested_by' => 'customer'])->assertSuccessful();
        $this->postJson(self::SUBSCRIPTIONS."/{$this->id['F']}/pause", ['reason' => 'Away for a month', 'billing' => 'continue', 'access' => 'keep'])->assertSuccessful();
        $page   = $this->payPage('A');
        $portal = $this->postJson(self::SUBSCRIPTIONS."/{$this->id['A']}/portal-link")->assertOk()->json('data.link.url');
        $this->get($page)->assertOk()->assertSee('id="pay"', false);
        $this->get($portal)->assertOk()->assertSeeText($this->number('A'));

        // 25 Nov: Subscriptions turned off.
        $this->onDay('2026-11-25');
        $this->postJson('/api/v1/apps/subscriptions/deactivate')->assertOk();

        // 1 Dec: nothing made, and the portal is closed; A's invoice stays payable (20.38) - its page offers to pay it, and takes Karim's word that he did.
        $this->onDay('2026-12-01');
        $this->invoice();
        $this->assertNull($this->periodOf('A', 2)?->sales_document_id);
        $this->assertSame(3, SalesDocument::query()->count());
        $this->get($portal)->assertStatus(410);
        $this->get($page)->assertOk()->assertSee('id="pay"', false)->assertSeeText($this->invoiceOf('A')->number);
        $this->reportPaid($page, '100.00')->assertSessionHasNoErrors();
        $this->assertSame(1, CustomerSubscriptionPaymentReport::query()->count());

        // 5 Dec, before it is on again (20.38): A's and F's December billing periods, missed, to review - F's pause bills on - their invoices sent as Settings say now;
        // B's not, cancelled from that day; E's trial, ended; the other apps resume nothing.
        $this->onDay('2026-12-05');
        $this->getJson('/api/v1/apps/subscriptions/activation')->assertOk()->assertExactJson(['data' => [
            'resumes' => [
                'Billing periods missed while it was off: 2 subscriptions, from 1 Dec 2026. Within the hour they are invoiced late; the Missed and Failed Invoicing report lists them.',
                'Trials ended meanwhile: 1. Within the hour each becomes a paid subscription, or ends.',
                'Cancellations due meanwhile: 1. Within the hour they take effect.',
            ],
            'setup'        => [],
            'over'         => null,
            'waits'        => [],
            'missed'       => [
                ['subscription' => $this->number('A'), 'customer' => 'Karim Rahman', 'since' => '2026-12-01'],
                ['subscription' => $this->number('F'), 'customer' => 'Rafiq Ahmed', 'since' => '2026-12-01'],
            ],
            'missed_count' => 2,
            'catch_up'     => 'as_set',
        ]]);
        $this->getJson('/api/v1/apps/sales_lite/activation')->assertOk()->assertExactJson(['data' => ['resumes' => [], 'waits' => [], 'missed' => [], 'missed_count' => 0, 'catch_up' => null, 'setup' => [], 'over' => null]]);

        // On again, the missed periods made as drafts to review - so Settings say now, the change logged; the run catches up: A's December invoice made late, a draft; E's trial ends, paid.
        $this->postJson('/api/v1/apps/subscriptions/activate', ['missed_invoices' => 'later'])->assertUnprocessable()
            ->assertJsonValidationErrors(['missed_invoices' => 'Choose how the missed billing periods are invoiced.']);
        $this->postJson('/api/v1/apps/subscriptions/activate', ['missed_invoices' => 'draft'])->assertOk();
        $this->assertSame('draft', $this->business->customerSubscriptionSetting()->value('missed_invoices'));
        $this->assertSame([['setting' => 'missed_invoices', 'from' => 'as_set', 'to' => 'draft']], ActivityLog::query()->where('description', 'Updated the Customer Subscriptions settings')->sole()->properties['changes']);
        $this->invoice();
        $this->assertSame(['active', 'cancelled', 'invoiced'], [
            CustomerSubscription::query()->findOrFail($this->id['E'])->status, CustomerSubscription::query()->findOrFail($this->id['B'])->status, $this->periodOf('F', 2)?->status,
        ]);

        // On already, turning it on changes nothing - Settings' rule with it.
        $this->postJson('/api/v1/apps/subscriptions/activate', ['missed_invoices' => 'as_set'])->assertOk();
        $this->assertSame('draft', $this->business->customerSubscriptionSetting()->value('missed_invoices'));
        $this->getJson('/api/v1/apps/subscriptions/activation')->assertOk()->assertJsonPath('data.resumes', [])->assertJsonPath('data.missed_count', 0);
        $december = $this->periodOf('A', 2);
        $this->assertSame(['2026-12-01', 'invoiced', 'draft', true], [substr((string) $december->bill_on, 0, 10), $december->status, $december->sent_as, (bool) $december->late]);
        $this->assertTrue(SalesDocument::query()->findOrFail($december->sales_document_id)->isDraft());
        $this->get($page)->assertOk()->assertSee('id="pay"', false);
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

    public function test_a_move_down_that_turns_subscriptions_off_warns_of_it_and_is_made_once_reviewed(): void
    {
        // Standard and Billing Starter have no Subscriptions; the business pays for Premium from 1 Nov 2026, monthly; A - Karim on Gold - invoiced.
        Application::query()->where('app_key', 'subscriptions')->sole()->packages()->detach(Package::query()->whereIn('key', ['standard', 'starter'])->pluck('id'));
        $this->priced('standard', '19.50');
        $this->priced('premium', '49.00', '490.00');
        $this->onDay('2026-11-01');
        $this->putJson('/api/v1/subscription/billing-details', ['name' => 'Uddin Traders Ltd', 'email' => 'accounts@uddin.example', 'address' => 'Dhaka', 'country' => 'BD'])->assertOk();
        $invoice = $this->postJson('/api/v1/subscription', ['package' => 'premium', 'cycle' => 'monthly'])->assertCreated()->json('data.open_invoice.id');
        $this->actingAs(User::factory()->create(['role_id' => Role::SUPER_ADMIN_ID]))->post(route('admin.subscription-invoices.confirm', $invoice))->assertRedirect();
        Sanctum::actingAs($this->user);
        $this->subscribe('A', 'GOLD', 'Karim');
        $this->invoice();

        // To Standard: on 1 Dec Subscriptions turns off - what it stops said in advance, to be reviewed first.
        $stops = [
            'Active subscriptions: 1. Their renewals, plan changes and cancellations falling due wait until it is on again.',
            "Upcoming invoices: 1 in the next 30 days, not made while it is off. Turned on again, the periods that fell due meanwhile are invoiced late, as each subscription's invoices are sent, as Settings → Customer Subscriptions says.",
        ];
        $preview = $this->getJson('/api/v1/subscription/change?package=standard&cycle=monthly')->assertOk()
            ->assertJsonPath('data.kind', 'downgrade')->assertJsonPath('data.effective_on', '2026-12-01')->assertJsonPath('data.review', true);
        $this->assertSame(['name' => 'Subscriptions', 'lite' => null, 'stops' => $stops], collect($preview->json('data.apps'))->firstWhere('name', 'Subscriptions'));
        $this->getJson('/api/v1/subscription/change?package=premium&cycle=yearly')->assertOk()->assertJsonPath('data.apps', [])->assertJsonPath('data.review', false);

        // Not reviewed, it is not made; reviewed, it is - and logged so.
        $this->postJson('/api/v1/subscription/change', ['package' => 'standard', 'cycle' => 'monthly'])->assertUnprocessable()
            ->assertJsonValidationErrors(['reviewed' => 'Review what stops when these apps turn off, then tick the box to confirm.']);
        $this->assertNull($this->business->subscription()->firstOrFail()->scheduled_package_id);
        $this->postJson('/api/v1/subscription/change', ['package' => 'standard', 'cycle' => 'monthly', 'reviewed' => true])->assertOk()
            ->assertJsonPath('message', 'Your plan moves to Standard, monthly, on 1 Dec 2026, when this paid period ends. Until then you keep Premium.');
        $this->assertStringEndsWith('turns off Subscriptions, what stops reviewed', ActivityLog::query()->where('description', 'like', 'Scheduled a move from Premium to Standard%')->sole()->description);

        // Cancelling moves it to Billing Starter, which has no Subscriptions either: the same said first, and reviewed.
        $cancellation = $this->getJson('/api/v1/subscription/cancellation')->assertOk()->assertJsonPath('data.review', true);
        $this->assertSame(['name' => 'Subscriptions', 'lite' => null, 'stops' => $stops], collect($cancellation->json('data.apps'))->firstWhere('name', 'Subscriptions'));
        $this->postJson('/api/v1/subscription/cancel')->assertUnprocessable()
            ->assertJsonValidationErrors(['reviewed' => 'Review what stops when these apps turn off, then tick the box to confirm.']);
        $this->postJson('/api/v1/subscription/cancel', ['reviewed' => true])->assertOk()
            ->assertJsonPath('message', 'Premium stays until 30 Nov 2026. Then your business moves to Billing Starter, the free plan.');

        // The admin moving it down sees the same, under the app it turns off.
        $this->actingAs(User::factory()->create(['role_id' => Role::SUPER_ADMIN_ID]))
            ->get(route('admin.workspaces.package.review', ['id' => $this->business->id, 'package_id' => Package::query()->where('key', 'standard')->value('id')]))
            ->assertOk()->assertSeeInOrder(['Subscriptions', 'Turned off', $stops[0], 'Upcoming invoices: 1 in the next 30 days']);
    }
}
