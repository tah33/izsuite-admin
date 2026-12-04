<?php

namespace Tests\Feature;

use App\Mail\RecordMail;
use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
use App\Models\User\Contact;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionPeriod;
use App\Models\User\Item;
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
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 20 Phase D1: trials and one-time charges (sections 20.15 and 20.16) -
 * a plan's one-time lines of their kinds and its trial; a subscription's
 * trial started, told it ends, made active as it ends or by hand, expired
 * or cancelled, each step in its history; one-time charges on the first
 * invoice after a trial, or on an invoice of their own as it starts.
 */
class CustomerSubscriptionTrialsTest extends TestCase
{
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const SUBSCRIPTIONS = '/api/v1/subscriptions/subscriptions';

    private const RECURRING = '/api/v1/subscriptions/recurring-invoices';

    private const PLANS = '/api/v1/subscriptions/plans';

    private const SETTINGS = '/api/v1/business-settings/subscriptions';

    private User $user;

    private Workspace $business;

    private Location $dhaka;

    private Contact $karim;

    private Item $support;

    private Item $seat;

    private Item $onboarding;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);

        $this->offerSalesLite();
        $subscriptions = Application::create(['app_key' => 'subscriptions', 'name' => 'Subscriptions', 'family_key' => 'subscriptions', 'edition' => 'full', 'category_id' => Application::sole()->category_id, 'sort_order' => 50, 'is_active' => true, 'status' => 'available']);
        $subscriptions->packages()->attach(Package::pluck('id'));

        $this->user     = $this->signIn();
        $this->business = $this->businessOf($this->user);
        $this->business->forceFill(['base_currency' => 'USD', 'additional_currencies' => ['EUR']])->save();
        $this->business->package()->associate(Package::where('key', 'premium')->sole())->save();

        $this->dhaka      = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Dhaka', 'code' => 'DHK']);
        $this->karim      = $this->business->contacts()->create(['name' => 'Karim Rahman', 'role' => 'customer', 'email' => 'karim@example.test', 'customer_payment_terms' => 7]);
        $this->support    = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Support Hours', 'unit' => 'Hour', 'sale_price' => '50.00']);
        $this->seat       = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Cloud Seat', 'unit' => 'Seat', 'sale_price' => '10.00']);
        $this->onboarding = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Onboarding', 'unit' => 'Session', 'sale_price' => '150.00']);

        $this->postJson('/api/v1/apps/subscriptions/activate')->assertOk();
    }

    /** Trial: 2 support hours at $50.00 and 5 seats at $10.00 monthly in advance, a $75.00 setup fee, a 14-day trial - as $fields say otherwise. */
    private function plan(array $fields = []): array
    {
        return $this->postJson(self::PLANS, [
            'code' => 'TRIAL', 'name' => 'Trial', 'currency' => 'USD', 'interval_count' => 1, 'interval_unit' => 'month', 'timing' => 'advance', 'status' => 'active',
            'trial_days' => 14,
            'lines'  => [
                ['item_id' => $this->support->id, 'billing_model' => 'fixed', 'quantity' => '2', 'unit_price' => '50'],
                ['item_id' => $this->seat->id, 'billing_model' => 'per_unit', 'quantity' => '5', 'unit_price' => '10'],
                ['item_id' => $this->onboarding->id, 'description' => 'Account set-up', 'billing_model' => 'one_time', 'charge_kind' => 'setup', 'quantity' => '1', 'unit_price' => '75'],
            ],
            'addons' => [
                ['item_id' => $this->onboarding->id, 'description' => 'On-site training', 'billing_model' => 'one_time', 'charge_kind' => 'installation', 'quantity' => '1', 'unit_price' => '120'],
            ],
            ...$fields,
        ])->assertCreated()->json('data');
    }

    private function today(): CarbonImmutable
    {
        return app(BusinessCalendar::class)->today($this->business);
    }

    /** Karim on $plan at Dhaka from today, its trial to the day 14 days on, started at once, agreed to be billed, issued automatically - as $fields say otherwise. */
    private function subscribe(array $plan, array $fields = []): array
    {
        return $this->postJson(self::SUBSCRIPTIONS, [
            'contact_id' => $this->karim->id, 'customer_plan_id' => $plan['id'], 'plan_version' => $plan['version'], 'location_id' => $this->dhaka->id,
            'start_date' => $this->today()->toDateString(), 'trial_end_date' => $this->today()->addDays(14)->toDateString(),
            'lines' => [['quantity' => null], ['quantity' => '8'], ['quantity' => null]], 'addons' => [],
            'invoice_method' => 'issue', 'status' => 'active', 'agreed' => true, 'agreement' => 'Signed order form',
            ...$fields,
        ])->assertCreated()->json('data');
    }

    /** The schedule's hourly run, as the scheduler runs it - no one signed in. */
    private function runSchedule(string $output): void
    {
        $this->app['auth']->forgetGuards();
        $this->artisan('customer-subscriptions:invoice')->expectsOutput($output)->assertSuccessful();
        Sanctum::actingAs($this->user);
    }

    private function member(array $permissions): User
    {
        $user = User::factory()->create();
        $role = $this->business->roles()->create(['name' => 'Role '.$user->id, 'permissions' => Permissions::expand($permissions)]);
        $this->business->members()->create(['user_id' => $user->id, 'status' => 'active', 'role_id' => $role->id, 'location_access' => WorkspaceMember::ALL_LOCATIONS]);

        return $user;
    }

    private function invoiceOf(array $subscription, ?int $number): ?SalesDocument
    {
        return CustomerSubscriptionPeriod::query()->where('customer_subscription_id', $subscription['id'])
            ->when($number === null, fn ($query) => $query->where('kind', CustomerSubscriptionPeriod::SETUP), fn ($query) => $query->where('sequence', $number - 1))
            ->first()?->invoice()->with('lines')->first();
    }

    public function test_a_plan_has_one_time_charges_of_their_kinds_and_a_trial(): void
    {
        $plan = $this->plan();

        // One-time lines are in neither its amount nor its billing model: their total is its one-time amount.
        $this->assertSame(['hybrid', '150.00', '75.00', 14, true, 'after'], [$plan['billing_model'], $plan['amount'], $plan['one_time_amount'], $plan['trial_days'], $plan['trial_auto_convert'], $plan['trial_charges']]);
        $this->assertSame(['fixed', 'per_unit', 'one_time'], array_column($plan['lines'], 'billing_model'));
        $this->assertSame([null, null, 'setup'], array_column($plan['lines'], 'charge_kind'));
        $this->assertSame('installation', $plan['addons'][0]['charge_kind']);
        $this->getJson(self::PLANS.'?search=TRIAL')->assertOk()->assertJsonPath('data.0.one_time_amount', '75.00')->assertJsonPath('data.0.trial_days', 14);

        // Its trial is versioned with its other terms; saved as it is, it keeps no new version - one kept before had no trial and no kinds.
        $form = fn (array $changes = []) => [
            ...collect($plan)->only(['code', 'name', 'currency', 'interval_count', 'interval_unit', 'timing', 'trial_days', 'trial_auto_convert', 'trial_charges'])->all(),
            'lines'  => array_map(fn (array $line) => collect($line)->only(['id', 'item_id', 'description', 'billing_model', 'charge_kind', 'quantity', 'unit_price'])->all(), $plan['lines']),
            'addons' => array_map(fn (array $line) => collect($line)->only(['id', 'item_id', 'description', 'billing_model', 'charge_kind', 'quantity', 'unit_price'])->all(), $plan['addons']),
            ...$changes,
        ];
        $this->putJson(self::PLANS."/{$plan['id']}", $form())->assertOk()->assertJsonPath('data.version', 1);
        $plan = $this->putJson(self::PLANS."/{$plan['id']}", $form(['trial_days' => 30, 'trial_charges' => 'start']))->assertOk()->assertJsonPath('data.version', 2)->json('data');
        $this->getJson(self::PLANS."/{$plan['id']}/versions/1")->assertOk()->assertJsonPath('data.trial_days', 14)->assertJsonPath('data.one_time_amount', '75.00')->assertJsonPath('data.lines.2.charge_kind', 'setup');
        $this->getJson(self::PLANS."/{$plan['id']}/versions/2")->assertOk()->assertJsonPath('data.trial_days', 30)->assertJsonPath('data.trial_charges', 'start');

        // Refused: a trial over a year, a kind of charge not known, a trial setting not known.
        $this->putJson(self::PLANS."/{$plan['id']}", $form(['trial_days' => 366]))->assertUnprocessable()->assertJsonValidationErrors(['trial_days' => 'A trial is 365 days at most.']);
        $lines = $form()['lines'];
        $lines[2]['charge_kind'] = 'deposit';
        $this->putJson(self::PLANS."/{$plan['id']}", $form(['lines' => $lines]))->assertUnprocessable()->assertJsonValidationErrors(['lines.2.charge_kind']);
        $this->putJson(self::PLANS."/{$plan['id']}", $form(['trial_charges' => 'never']))->assertUnprocessable()->assertJsonValidationErrors(['trial_charges']);

        // A one-time line's kind is Other when none is sent; the plan's defaults offer no trial.
        $plain = $this->plan(['code' => 'PLAIN', 'trial_days' => 0, 'lines' => [['item_id' => $this->seat->id, 'billing_model' => 'per_unit', 'quantity' => '1', 'unit_price' => '10'], ['item_id' => $this->onboarding->id, 'billing_model' => 'one_time', 'quantity' => '2', 'unit_price' => '40']], 'addons' => []]);
        $this->assertSame(['other', '80.00', 'per_unit'], [$plain['lines'][1]['charge_kind'], $plain['one_time_amount'], $plain['billing_model']]);
        $this->getJson(self::PLANS.'/defaults')->assertOk()->assertJsonPath('data.trial_days', 0)->assertJsonPath('data.trial_auto_convert', true)->assertJsonPath('data.trial_charges', 'after');

        // Settings → Customer Subscriptions: the trial-ending notice, so many days before (0: none, 30 at most).
        $settings = ['subscription_prefix' => 'SUB-', 'default_interval_count' => 1, 'default_interval_unit' => 'month', 'default_timing' => 'advance'];
        $this->getJson(self::SETTINGS)->assertOk()->assertJsonPath('data.trial_notice_days', 3);
        $this->putJson(self::SETTINGS, [...$settings, 'trial_notice_days' => 7])->assertOk()->assertJsonPath('data.trial_notice_days', 7);
        $this->putJson(self::SETTINGS, [...$settings, 'trial_notice_days' => 31])->assertUnprocessable()->assertJsonValidationErrors(['trial_notice_days' => 'Enter whole days, from 0 to 30.']);
    }

    public function test_a_trial_is_told_it_ends_and_made_active_as_it_ends_its_one_time_charges_on_the_first_invoice(): void
    {
        Mail::fake();

        $plan  = $this->plan();
        $today = $this->today();
        $end   = $today->addDays(14);
        $sub   = $this->postJson(self::SUBSCRIPTIONS, [
            'contact_id' => $this->karim->id, 'customer_plan_id' => $plan['id'], 'plan_version' => 1, 'location_id' => $this->dhaka->id,
            'start_date' => $today->toDateString(), 'trial_end_date' => $end->toDateString(),
            'lines' => [['quantity' => null], ['quantity' => '8'], ['quantity' => null]], 'addons' => [['index' => 0]],
            'invoice_method' => 'issue', 'status' => 'active', 'agreed' => true, 'agreement' => 'Signed order form',
        ])->assertCreated()->assertJsonPath('message', 'Subscription SUB-00001 added, and its trial started.')->json('data');

        // In its trial: no first invoice until it ends, its one-time lines kept with their kinds, its amount without them.
        $this->assertSame(['trialing', $end->toDateString(), $end->toDateString(), '180.00', true], [$sub['status'], $sub['trial_end_date'], $sub['schedule']['next_invoice_date'], $sub['amount'], $sub['trial_auto_convert']]);
        $this->assertSame(['setup', 'installation'], [$sub['lines'][2]['charge_kind'], $sub['addons'][0]['charge_kind']]);
        $this->assertSame([['event' => 'trial_started', 'from_status' => 'draft', 'to_status' => 'trialing']], array_map(fn (array $step) => collect($step)->only(['event', 'from_status', 'to_status'])->all(), $sub['history']));
        $this->assertStringContainsString('The customer agreed to be billed after it.', $sub['history'][0]['note']);
        $this->assertNotNull($sub['agreed_at']);
        $this->assertTrue(ActivityLog::query()->where('description', 'like', 'Added subscription SUB-00001 for Karim Rahman on Trial (TRIAL), in its trial to %')->exists());

        // A trial is never invoiced, by the schedule or by hand.
        $this->runSchedule('Billed 0 periods.');
        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/invoice-now")->assertStatus(409)->assertJsonPath('message', 'SUB-00001 is in its trial: it is invoiced once it is active.');
        Mail::assertNothingQueued();

        // Three days before it ends (the notice's days to start with), its customer is told - once.
        $this->travelTo($end->subDays(3)->setTime(9, 0));
        $this->runSchedule('Billed 0 periods.');
        $this->runSchedule('Billed 0 periods.');
        Mail::assertQueued(RecordMail::class, 1);
        Mail::assertQueued(RecordMail::class, fn (RecordMail $mail) => $mail->hasTo('karim@example.test')
            && $mail->mailSubject === 'Your trial of Trial ends on '.$end->format('d M Y')
            && str_contains($mail->body, 'From then on it is billed USD 180.00 monthly, before tax, as agreed - its first invoice on '.$end->format('d M Y').'.'));
        $this->assertSame('emailed', CustomerSubscription::find($sub['id'])->trial_notice);

        // The day it ends: made active by the schedule, and its first period billed the same run - with its one-time charges.
        $this->travelTo($end->setTime(9, 0));
        $this->runSchedule('Billed 1 period.');
        $shown = $this->getJson(self::SUBSCRIPTIONS."/{$sub['id']}")->assertOk()->json('data');
        $this->assertSame(['active', 'trial', null], [$shown['status'], $shown['activation_source'], $shown['activated_by']]);
        $this->assertSame(['converted', $end->toDateString(), null], [$shown['history'][0]['event'], $shown['history'][0]['effective_on'], $shown['history'][0]['by']]);
        $this->assertTrue(ActivityLog::query()->where('description', 'Made subscription SUB-00001 active as its trial ended on '.$end->format('d M Y'))->exists());

        $invoice = $this->invoiceOf($sub, 1);
        $this->assertSame(['Support Hours', 'Cloud Seat', 'Onboarding', 'Onboarding'], $invoice->lines->pluck('name')->all());
        $this->assertSame("Account set-up\nSetup fee\nSUB-00001: once", $invoice->lines[2]->description);
        $this->assertSame("On-site training\nInstallation fee\nSUB-00001: once", $invoice->lines[3]->description);
        $this->assertSame('375.00', (string) $invoice->subtotal);

        // The next period has no one-time charge.
        $this->travelTo($end->addMonth()->setTime(9, 0));
        $this->runSchedule('Billed 1 period.');
        $this->assertSame(['Support Hours', 'Cloud Seat'], $this->invoiceOf($sub, 2)->lines->pluck('name')->all());
    }

    public function test_a_trial_not_agreed_or_on_a_plan_that_does_not_convert_expires_and_is_never_invoiced(): void
    {
        Mail::fake();

        $nadia = $this->business->contacts()->create(['name' => 'Nadia Islam', 'role' => 'customer']);
        $plan  = $this->plan();
        $hand  = $this->plan(['code' => 'HAND', 'trial_auto_convert' => false]);
        $end   = $this->today()->addDays(14);

        // Not agreed: started all the same - an activation without a trial still needs it.
        $unsure = $this->subscribe($plan, ['contact_id' => $nadia->id, 'agreed' => false, 'agreement' => null]);
        $this->assertSame(['trialing', null], [$unsure['status'], $unsure['agreed_at']]);
        $this->assertStringContainsString('The customer has not yet agreed to be billed after it.', $unsure['history'][0]['note']);
        $this->postJson(self::SUBSCRIPTIONS, [
            'contact_id' => $this->karim->id, 'customer_plan_id' => $plan['id'], 'plan_version' => 1, 'location_id' => $this->dhaka->id,
            'start_date' => $this->today()->toDateString(), 'lines' => [['quantity' => null], ['quantity' => '1'], ['quantity' => null]], 'invoice_method' => 'issue', 'status' => 'active', 'agreed' => false,
        ])->assertUnprocessable()->assertJsonValidationErrors(['agreed' => 'Confirm the customer has agreed to it.']);
        $byHand = $this->subscribe($hand, ['customer_plan_id' => $hand['id']]);

        // Told it ends: Nadia has no e-mail address - kept so, not tried again.
        $this->travelTo($end->subDays(2)->setTime(9, 0));
        $this->runSchedule('Billed 0 periods.');
        Mail::assertQueued(RecordMail::class, 1);
        Mail::assertQueued(RecordMail::class, fn (RecordMail $mail) => $mail->hasTo('karim@example.test') && str_contains($mail->body, 'It ends then. To go on with it, reply to this e-mail.'));
        $this->assertSame('no_email', CustomerSubscription::find($unsure['id'])->trial_notice);
        $this->assertTrue(ActivityLog::query()->where('description', 'Could not tell Nadia Islam that the trial of subscription SUB-00001 ends on '.$end->format('d M Y').': they have no e-mail address')->exists());

        // As they end, both expire - with why - and nothing is ever invoiced for them.
        $this->travelTo($end->setTime(9, 0));
        $this->runSchedule('Billed 0 periods.');
        $this->runSchedule('Billed 0 periods.');
        $first  = $this->getJson(self::SUBSCRIPTIONS."/{$unsure['id']}")->assertOk()->json('data');
        $second = $this->getJson(self::SUBSCRIPTIONS."/{$byHand['id']}")->assertOk()->json('data');
        $this->assertSame(['expired', 'expired'], [$first['status'], $second['status']]);
        $this->assertNull(CustomerSubscription::find($unsure['id'])->next_invoice_date);
        $this->assertSame('Its trial ended on '.$end->format('d M Y').' without being made active: the customer had not agreed to be billed.', $first['end_reason']);
        $this->assertSame('Its trial ended on '.$end->format('d M Y').' without being made active: its plan does not make a trial active by itself.', $second['end_reason']);
        $this->assertSame(['expired', $end->toDateString(), null], [$first['history'][0]['event'], $first['history'][0]['effective_on'], $first['history'][0]['by']]);
        $this->assertSame(0, CustomerSubscriptionPeriod::count());
        $this->postJson(self::SUBSCRIPTIONS."/{$unsure['id']}/invoice-now")->assertStatus(409)->assertJsonPath('message', 'SUB-00001 has ended: nothing more is invoiced for it.');
        $this->putJson(self::SUBSCRIPTIONS."/{$unsure['id']}", [])->assertUnprocessable();
        $this->getJson(self::SUBSCRIPTIONS.'?status=expired')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_one_time_charges_invoiced_as_the_trial_starts_are_on_an_invoice_of_their_own(): void
    {
        $plan = $this->plan(['trial_charges' => 'start']);
        $sub  = $this->subscribe($plan, ['addons' => [['index' => 0]]]);

        // At once: SUB-00001/Setup, its one-time charges alone, issued as the subscription says.
        $setup = $this->invoiceOf($sub, null);
        $this->assertSame(['issued', '195.00'], [$setup->status->value, (string) $setup->subtotal]);
        $this->assertSame(['Onboarding', 'Onboarding'], $setup->lines->pluck('name')->all());
        $this->assertStringContainsString("SUB-00001's one-time charges (SUB-00001/Setup), as its trial started", $setup->internal_notes);
        $row = $this->getJson(self::RECURRING)->assertOk()->json('data.0');
        $this->assertSame(['setup', null, 'invoiced', $this->today()->toDateString(), $this->today()->addDays(13)->toDateString()], [$row['kind'], $row['number'], $row['status'], $row['starts_on'], $row['ends_on']]);
        $this->assertTrue(ActivityLog::query()->where('description', 'like', "Issued invoice {$setup->number} for subscription SUB-00001/Setup (%")->exists());

        // Made active as it ends, its first invoice has no one-time charge: they were billed.
        $this->travelTo($this->today()->addDays(14)->setTime(9, 0));
        $this->runSchedule('Billed 1 period.');
        $this->assertSame(['Support Hours', 'Cloud Seat'], $this->invoiceOf($sub, 1)->lines->pluck('name')->all());

        // Its invoice voided in Sales, it is invoiced again the same way - its one-time charges alone.
        $setup->update(['status' => 'void']);
        $again = $this->postJson(self::RECURRING."/{$row['id']}/invoice-again")->assertCreated()->json('data');
        $this->assertSame('setup', $again['kind']);
        $this->assertSame(['Onboarding', 'Onboarding'], $this->invoiceOf($sub, null)->lines->pluck('name')->all());

        // Once a trial has ended, its one-time charges voided are not invoiced again.
        $ended = $this->subscribe($plan, ['addons' => [['index' => 0]]]);
        $this->postJson(self::SUBSCRIPTIONS."/{$ended['id']}/cancel", ['reason' => 'Changed their mind.'])->assertOk();
        $this->invoiceOf($ended, null)->update(['status' => 'void']);
        $endedSetup = CustomerSubscriptionPeriod::query()->where('customer_subscription_id', $ended['id'])->where('kind', 'setup')->value('id');
        $this->postJson(self::RECURRING."/{$endedSetup}/invoice-again")->assertStatus(409)->assertJsonPath('message', "{$ended['number']} has ended: nothing more is invoiced for it.");

        // A trial whose one-time charges cannot be invoiced is not started: EUR has no rate.
        $euro = $this->plan(['code' => 'EURO', 'currency' => 'EUR', 'trial_charges' => 'start']);
        $draft = $this->subscribe($euro, ['status' => 'draft']);
        $this->postJson(self::SUBSCRIPTIONS."/{$draft['id']}/activate", ['agreed' => true])->assertStatus(409)
            ->assertJsonPath('message', fn (string $message) => str_starts_with($message, 'Its one-time charges are invoiced as its trial starts, and their invoice could not be made: There is no exchange rate for EUR'));
        $this->assertSame('draft', CustomerSubscription::find($draft['id'])->status);
        $this->assertSame(2, CustomerSubscriptionPeriod::query()->where('kind', 'setup')->count());
    }

    public function test_a_trial_is_made_active_now_or_cancelled_by_hand(): void
    {
        $plan  = $this->plan();
        $today = $this->today();
        $sub   = $this->subscribe($plan);
        $other = $this->subscribe($plan, ['anchor_date' => $today->addDays(20)->toDateString()]);

        // Made active now, under Activate Subscriptions, the customer's agreement confirmed.
        $viewer = $this->member(['subscriptions.subscriptions.view']);
        Sanctum::actingAs($viewer);
        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/convert", ['agreed' => true])->assertForbidden();
        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/cancel", ['reason' => 'No'])->assertForbidden();
        Sanctum::actingAs($this->user);
        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/convert", [])->assertUnprocessable()->assertJsonValidationErrors(['agreed' => 'Confirm the customer has agreed to be billed.']);

        $active = $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/convert", ['agreed' => true, 'agreement' => 'By phone'])->assertOk()
            ->assertJsonPath('message', 'Subscription SUB-00001 is active.')->json('data');
        // Its trial ends today, and billing starts today.
        $this->assertSame(['active', $today->toDateString(), $today->toDateString(), $today->toDateString(), 'trial', 'By phone'], [$active['status'], $active['trial_end_date'], $active['anchor_date'], $active['schedule']['next_invoice_date'], $active['activation_source'], $active['agreement']]);
        $this->assertSame('By hand, 14 days before its trial was to end on '.$today->addDays(14)->format('d M Y').'.', $active['history'][0]['note']);
        $this->runSchedule('Billed 1 period.');

        // One anchored later than its trial's end keeps its anchor, within a period of today.
        $kept = $this->postJson(self::SUBSCRIPTIONS."/{$other['id']}/convert", ['agreed' => true])->assertOk()->json('data');
        $this->assertSame([$today->toDateString(), $today->addDays(20)->toDateString()], [$kept['trial_end_date'], $kept['anchor_date']]);
        $this->postJson(self::SUBSCRIPTIONS."/{$other['id']}/convert", ['agreed' => true])->assertStatus(409)->assertJsonPath('message', 'SUB-00002 is not in its trial.');

        // Cancelled under Cancel Immediately, with why: never invoiced, and kept.
        $third     = $this->subscribe($plan);
        $canceller = $this->member(['subscriptions.subscriptions.cancel']);
        Sanctum::actingAs($canceller);
        $this->postJson(self::SUBSCRIPTIONS."/{$third['id']}/cancel", [])->assertUnprocessable()->assertJsonValidationErrors(['reason' => 'Say why it is cancelled.']);
        $cancelled = $this->postJson(self::SUBSCRIPTIONS."/{$third['id']}/cancel", ['reason' => 'Chose another provider'])->assertOk()
            ->assertJsonPath('message', 'Subscription SUB-00003 cancelled.')->json('data');
        $this->assertSame(['cancelled', 'Chose another provider', $canceller->first_name.' '.$canceller->last_name], [$cancelled['status'], $cancelled['end_reason'], $cancelled['ended_by']]);
        $this->assertNull(CustomerSubscription::find($third['id'])->next_invoice_date);
        $this->assertSame(['cancelled', 'trialing', 'cancelled', 'Chose another provider'], [$cancelled['history'][0]['event'], $cancelled['history'][0]['from_status'], $cancelled['history'][0]['to_status'], $cancelled['history'][0]['note']]);
        $this->postJson(self::SUBSCRIPTIONS."/{$sub['id']}/cancel", ['reason' => 'No'])->assertStatus(409)->assertJsonPath('message', 'Only a subscription in its trial is cancelled here: SUB-00001 is active.');
        Sanctum::actingAs($this->user);
        $this->deleteJson(self::SUBSCRIPTIONS."/{$third['id']}")->assertStatus(409)->assertJsonPath('message', 'SUB-00003 has been started, so it is kept.');
        // Ended, its details stay as they were; in its trial they may change.
        $details = ['invoice_method' => 'issue', 'payment_terms' => 10, 'customer_reference' => 'PO-9', 'notes' => null];
        $this->putJson(self::SUBSCRIPTIONS."/{$third['id']}/details", $details)->assertStatus(409)->assertJsonPath('message', 'SUB-00003 has ended: it is kept as it was.');

        $this->travelTo($today->addDays(14)->setTime(9, 0));
        $this->runSchedule('Billed 0 periods.');
        $this->assertSame(0, CustomerSubscriptionPeriod::query()->where('customer_subscription_id', $third['id'])->count());
        $this->assertTrue(ActivityLog::query()->where('description', 'Cancelled subscription SUB-00003 in its trial: Chose another provider')->exists());

        $fourth = $this->subscribe($this->plan(['code' => 'FOURTH']));
        $this->putJson(self::SUBSCRIPTIONS."/{$fourth['id']}/details", $details)->assertOk()->assertJsonPath('data.customer_reference', 'PO-9');
    }

    public function test_a_trials_days_are_checked(): void
    {
        $plan  = $this->plan();
        $today = $this->today();
        $draft = fn (array $fields) => $this->postJson(self::SUBSCRIPTIONS, [
            'contact_id' => $this->karim->id, 'customer_plan_id' => $plan['id'], 'plan_version' => 1, 'location_id' => $this->dhaka->id,
            'start_date' => $today->toDateString(), 'lines' => [['quantity' => null], ['quantity' => '1'], ['quantity' => null]], 'invoice_method' => 'issue', ...$fields,
        ]);

        $draft(['trial_end_date' => $today->toDateString()])->assertUnprocessable()->assertJsonValidationErrors(['trial_end_date' => 'End its trial after its start.']);
        $draft(['trial_end_date' => $today->addDays(366)->toDateString()])->assertUnprocessable()
            ->assertJsonValidationErrors(['trial_end_date' => 'A trial is 365 days at most: end it by '.$today->addDays(365)->format('j M Y').'.']);
        $draft(['trial_end_date' => $today->addDays(14)->toDateString(), 'anchor_date' => $today->addDays(10)->toDateString()])->assertUnprocessable()
            ->assertJsonValidationErrors(['anchor_date' => 'Anchor it on its trial\'s end or after it.']);
        $draft(['trial_end_date' => $today->addDays(14)->toDateString(), 'anchor_date' => $today->addDays(14)->addMonth()->toDateString()])->assertUnprocessable()
            ->assertJsonValidationErrors(['anchor_date' => 'Anchor it within one billing period of its trial\'s end: before '.$today->addDays(14)->addMonth()->format('j M Y').'.']);

        // A draft whose trial would have ended is not started.
        $late = $draft(['start_date' => $today->subDays(20)->toDateString(), 'trial_end_date' => $today->subDays(6)->toDateString()])->assertCreated()->json('data');
        $this->assertSame(['draft', null], [$late['status'], $late['schedule']['unbilled_from']]);
        $this->postJson(self::SUBSCRIPTIONS."/{$late['id']}/activate", ['agreed' => true])->assertStatus(409)
            ->assertJsonPath('message', 'Its trial would have ended on '.$today->subDays(6)->format('d M Y').'. Change its trial\'s end, or take its trial off, first.');

        // Billed from its anchor after its trial: those days are prorated on its first invoice - a new plan's policy to start with (Phase D2a).
        $anchored = $draft(['trial_end_date' => $today->addDays(14)->toDateString(), 'anchor_date' => $today->addDays(20)->toDateString()])->assertCreated()->json('data');
        $this->assertSame([null, $today->addDays(14)->toDateString(), $today->addDays(19)->toDateString(), $today->addDays(20)->toDateString()], [$anchored['schedule']['unbilled_from'], $anchored['schedule']['partial']['starts_on'], $anchored['schedule']['partial']['ends_on'], $anchored['schedule']['partial']['bill_on']]);
    }
}
