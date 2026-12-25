<?php

namespace Tests\Feature;

use App\Models\Admin\Role;
use App\Models\Billing\Package;
use App\Models\Billing\Promotion;
use App\Models\Billing\SubscriptionInvoice;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Services\Billing\SubscriptionCycle;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\PricesPlans;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Who is offered a free trial (Doc 13 section 12): by plan, by country and by
 * promotion code - once per business.
 */
class PlanTrialsTest extends TestCase
{
    use PricesPlans;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private User $admin;

    private User $owner;

    private Workspace $business;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        Mail::fake();
        Http::fake(['*' => Http::response('%PDF-1.7 fake', 200, ['Content-Type' => 'application/pdf'])]);
        $this->travelTo(Carbon::parse('2026-11-09 10:00:00', 'UTC'));

        $this->priced('standard', '19.50');
        $this->priced('premium', '49.00');
        Package::where('key', 'premium')->update(['trial_days' => 14]);

        $this->admin    = User::factory()->create(['role_id' => Role::SUPER_ADMIN_ID]);
        $this->owner    = $this->signIn();
        $this->business = $this->businessOf($this->owner);
    }

    private function asAdmin(): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($this->admin);
    }

    private function asOwner(): static
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($this->owner);

        return $this;
    }

    private function billedIn(string $country): void
    {
        $this->asOwner()->putJson('/api/v1/subscription/billing-details', ['name' => 'Uddin Traders Ltd', 'email' => 'accounts@uddin.example', 'address' => 'Dhaka', 'country' => $country])->assertOk();
    }

    /** @return array<string, ?int> plan => the days of trial the business is offered with it */
    private function offered(): array
    {
        return array_column($this->asOwner()->getJson('/api/v1/subscription')->assertOk()->json('data.packages'), 'trial_days', 'key');
    }

    private function quote(string $plan, ?string $code = null): TestResponse
    {
        return $this->asOwner()->getJson("/api/v1/subscription/quote?package={$plan}&cycle=monthly".($code ? "&code={$code}" : ''));
    }

    private function code(array $data): Promotion
    {
        return Promotion::create([...['name' => 'Autumn', 'code' => 'TRY30', 'discount_type' => Promotion::PERCENT, 'discount_value' => 0, 'trial_days' => 30, 'per_business' => 1, 'status' => Promotion::ACTIVE], ...$data]);
    }

    private function confirm(int $invoice): void
    {
        $this->asAdmin()->post(route('admin.subscription-invoices.confirm', $invoice))->assertRedirect();
    }

    public function test_a_trial_kept_to_some_countries_is_offered_and_started_there_only(): void
    {
        $premium = Package::where('key', 'premium')->sole();
        $form    = ['name' => 'Premium', 'price_currency' => 'USD', 'is_active' => 1, 'offers_monthly' => 1, 'offers_yearly' => 1, 'trial_days' => 14];

        $this->asAdmin()->putJson(route('admin.packages.update', $premium->id), [...$form, 'trial_countries' => ['XX']])->assertUnprocessable()->assertJsonValidationErrors('trial_countries.0');
        $this->putJson(route('admin.packages.update', $premium->id), [...$form, 'trial_countries' => ['IN', 'NP', 'IN']])->assertOk();
        $this->assertSame(['IN', 'NP'], $premium->fresh()->trial_countries);
        $this->get(route('admin.packages.edit', $premium->id))->assertOk()->assertSee('Trial given in');

        // The Pricing page names them - and none for a plan without a trial.
        $public = collect($this->getJson('/api/v1/catalog')->assertOk()->json('data.packages'))->keyBy('key');
        $this->assertSame([14, ['India', 'Nepal']], [$public['premium']['trial_days'], $public['premium']['trial_in']]);
        $this->assertSame([null, []], [$public['standard']['trial_days'], $public['standard']['trial_in']]);

        // Its country not known: none is promised. Its own counts until it gives the one it is billed in.
        $this->assertNull($this->offered()['premium']);
        $this->business->businessSetting()->create([
            'user_id' => $this->owner->id, 'business_name' => 'Uddin Traders', 'language' => 'en', 'country' => 'NP', 'state' => 'Bagmati', 'email' => 'hello@uddin.example',
            'city'    => 'Kathmandu', 'zip_code' => '44600', 'address_line_1' => 'Road 1', 'timezone' => 'Asia/Kathmandu', 'stock_accounting_method' => 'fifo',
        ]);
        $this->assertSame(14, $this->offered()['premium']);
        $this->billedIn('BD');
        $this->assertNull($this->offered()['premium']);
        $this->quote('premium')->assertOk()->assertJsonPath('data.trial_days', 0);

        $this->billedIn('IN');
        $this->assertSame(['starter' => null, 'standard' => null, 'premium' => 14], $this->offered());
        $this->quote('premium')->assertOk()->assertJsonPath('data.trial_days', 14);
        $this->postJson('/api/v1/subscription', ['package' => 'premium', 'cycle' => 'monthly'])->assertCreated()
            ->assertJsonPath('data.status', 'trialing')->assertJsonPath('data.subscription.trial_ends_on', '2026-11-22');

        // One per business: none is offered again, on any plan.
        $this->assertSame(['starter' => null, 'standard' => null, 'premium' => null], $this->offered());

        // Every country again.
        $this->asAdmin()->putJson(route('admin.packages.update', $premium->id), $form)->assertOk();
        $this->assertNull($premium->fresh()->trial_countries);
    }

    public function test_none_is_offered_while_a_subscription_runs_as_moving_up_is_paid_at_once(): void
    {
        $this->billedIn('BD');
        $this->assertSame(14, $this->offered()['premium']);

        // On Standard, first waiting for its payment, then paid.
        $invoice = $this->postJson('/api/v1/subscription', ['package' => 'standard', 'cycle' => 'monthly'])->assertCreated()->json('data.open_invoice.id');
        $this->assertNull($this->offered()['premium']);
        $this->confirm($invoice);
        $this->assertNull($this->offered()['premium']);

        // Without it again, it has its one trial still.
        app(SubscriptionCycle::class)->end($this->business->subscription()->sole(), 'cancelled');
        $this->assertSame(14, $this->offered()['premium']);
    }

    public function test_a_code_gives_a_trial_of_its_own_with_a_discount_or_without(): void
    {
        $this->billedIn('BD');
        $form = ['name' => 'Autumn', 'code' => 'try30', 'discount_type' => 'percent', 'trial_days' => '30', 'packages' => ['standard'], 'per_business' => '1', 'status' => 'active'];

        $this->asAdmin()->postJson(route('admin.promotions.store'), array_diff_key($form, ['trial_days' => 1]))->assertUnprocessable()
            ->assertJsonValidationErrors(['discount_value' => 'Enter a discount, a free trial, or both.']);
        // An amount left empty needs no currency: the code takes nothing off.
        $this->post(route('admin.promotions.store'), [...$form, 'discount_type' => 'fixed'])->assertRedirect(route('admin.promotions.index'))->assertSessionHasNoErrors();
        $code = Promotion::sole();
        $this->assertSame([30, 'percent', '0.00', null, false], [$code->trial_days, $code->discount_type, $code->discount_value, $code->currency, $code->hasDiscount()]);
        $this->get(route('admin.promotions.index'))->assertOk()->assertSeeInOrder(['Autumn', 'TRY30', '30-day free trial', 'Active']);
        $this->get(route('admin.promotions.edit', $code->id))->assertOk()->assertSee('name="trial_days"', false)->assertDontSee('value="0.00"', false);

        // Standard has no trial of its own.
        $this->quote('standard')->assertJsonPath('data.trial_days', 0);
        $this->quote('standard', 'try30')->assertOk()->assertJsonPath('data.trial_days', 30)->assertJsonPath('data.promotion', 'TRY30')->assertJsonPath('data.discount', '0.00')->assertJsonPath('data.total', '19.50');

        $page = $this->postJson('/api/v1/subscription', ['package' => 'standard', 'cycle' => 'monthly', 'code' => 'try30'])->assertCreated()
            ->assertJsonPath('message', 'Your 30-day Standard trial has started. Invoice IZS-INV-00001 is due by 8 Dec 2026.')
            ->assertJsonPath('data.status', 'trialing')->json('data');
        $this->assertSame(['2026-12-08', '19.50'], [$page['subscription']['trial_ends_on'], $page['open_invoice']['total']]);

        // It counts as used, and is not taken twice.
        $this->asAdmin()->get(route('admin.promotions.index'))->assertSeeInOrder(['TRY30', '1']);
        $this->asOwner()->postJson('/api/v1/subscription/cancel')->assertOk();
        $this->quote('standard', 'try30')->assertUnprocessable()->assertJsonPath('errors.code.0', 'This code gives a free trial, and your business has had its one already.');
    }

    public function test_the_longer_of_the_plans_trial_and_the_codes_is_given(): void
    {
        $this->billedIn('BD');
        $this->code([]);
        $this->code(['code' => 'WEEK', 'trial_days' => 7]);
        $this->code(['code' => 'BOTH', 'trial_days' => 7, 'discount_value' => 20]);

        $this->quote('premium', 'TRY30')->assertJsonPath('data.trial_days', 30);
        $this->quote('premium', 'WEEK')->assertUnprocessable()->assertJsonPath('errors.code.0', 'Premium has a free trial as long without a code.');

        // With something off, a shorter trial is no reason to refuse it: the plan's own is given.
        $this->quote('premium', 'BOTH')->assertOk()->assertJsonPath('data.trial_days', 14)->assertJsonPath('data.discount', '9.80');
        $this->quote('standard', 'BOTH')->assertOk()->assertJsonPath('data.trial_days', 7)->assertJsonPath('data.discount', '3.90');
        $this->assertSame(['20% off and a 7-day free trial', '7-day free trial'], [Promotion::where('code', 'BOTH')->sole()->describe(), Promotion::where('code', 'WEEK')->sole()->describe()]);

        // A plan's trial kept to India: a code gives one in Bangladesh all the same.
        Package::where('key', 'premium')->update(['trial_countries' => json_encode(['IN'])]);
        $this->quote('premium')->assertJsonPath('data.trial_days', 0);
        $this->quote('premium', 'WEEK')->assertOk()->assertJsonPath('data.trial_days', 7);
    }

    public function test_no_trial_of_the_plan_it_is_on_nor_one_where_a_plan_is_not_offered(): void
    {
        $this->billedIn('BD');
        $this->code([]);
        Package::where('key', 'premium')->update(['countries' => json_encode(['IN'])]);

        $this->assertArrayNotHasKey('premium', $this->offered());

        // On Standard, paid without a trial: the code would give it none of the plan it has.
        $this->confirm($this->asOwner()->postJson('/api/v1/subscription', ['package' => 'standard', 'cycle' => 'monthly'])->assertCreated()->json('data.open_invoice.id'));
        $this->assertSame('standard', $this->business->fresh()->package->key);
        $this->assertNull($this->offered()['standard']);
        $this->assertSame(SubscriptionInvoice::PAID, SubscriptionInvoice::sole()->status);
    }
}
