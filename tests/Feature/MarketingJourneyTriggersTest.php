<?php

namespace Tests\Feature;

use App\Mail\MarketingCampaignMail;
use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\User\Contact;
use App\Models\User\CustomerSubscription;
use App\Models\User\EcommerceCart;
use App\Models\User\MarketingCampaignMessage;
use App\Services\Shared\BusinessCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\ChecksOutAStore;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\RunsAStorefront;
use Tests\Concerns\SignsInStoreCustomers;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 21 Phase E3a: other apps' journey triggers - an abandoned cart
 * entering its customer's contact, once, its e-mails showing the cart with
 * a link back to it, the contact leaving once it is ordered or expired; a
 * trial ending and a renewal entering the subscription's customer days
 * before, its e-mails showing the subscription, the contact leaving once it
 * is ending; each offered, saved, made active and run only while its app is
 * on.
 */
class MarketingJourneyTriggersTest extends TestCase
{
    use ChecksOutAStore;
    use OffersSalesLite;
    use RefreshDatabase;
    use RunsAStorefront;
    use SignsInStoreCustomers;
    use SignsIntoBusinesses;

    private const JOURNEYS = '/api/v1/marketing/journeys';

    private const PLANS = '/api/v1/subscriptions/plans';

    private const SUBSCRIPTIONS = '/api/v1/subscriptions/subscriptions';

    private int $promotions;

    private int $template;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->travelTo('2026-11-28 10:00:00');
        $this->openStorefront(['Ceramic Mug' => ['sale_price' => '8.00'], 'Tea Towel' => ['sale_price' => '3.00']]);
        $this->listed('Ceramic Mug');
        $this->listed('Tea Towel');
        $this->setUpCheckout();

        $category = Application::where('app_key', 'ecommerce')->value('category_id');

        foreach (['marketing' => 'Marketing', 'subscriptions' => 'Subscriptions'] as $key => $name) {
            Application::create(['app_key' => $key, 'name' => $name, 'family_key' => $key, 'edition' => 'full', 'category_id' => $category, 'sort_order' => 60, 'is_active' => true, 'status' => 'available'])
                ->packages()->attach(Package::pluck('id'));
        }

        $this->business->forceFill(['date_format' => 'd M Y'])->save();
        $this->business->businessSetting()->updateOrCreate([], [
            'user_id' => $this->user->id, 'business_name' => 'Rahman Shop', 'language' => 'en', 'country' => 'BD', 'state' => 'Dhaka', 'email' => 'hello@rahman.test',
            'city'    => 'Dhaka', 'zip_code' => '1207', 'address_line_1' => 'Road 1', 'timezone' => 'Asia/Dhaka', 'stock_accounting_method' => 'fifo',
        ]);
        $this->postJson('/api/v1/apps/marketing/activate')->assertOk();
        $this->promotions = collect($this->getJson('/api/v1/marketing/campaigns/options')->assertOk()->json('data.purposes'))->firstWhere('name', 'Promotions and Offers')['id'];
        $this->template   = $this->postJson('/api/v1/marketing/templates', [
            'name' => 'Reminder', 'default_language' => 'en', 'status' => 'active', 'subject' => 'A word, {{first_name}}', 'content' => '<p>Hello {{first_name}}.</p>',
        ])->assertCreated()->json('data.id');
    }

    /** A contact of the business, agreed to Promotions and Offers by e-mail. */
    private function contact(string $name, string $email): int
    {
        $id = Contact::query()->create(['workspace_id' => $this->business->id, 'contact_type' => 'individual', 'role' => 'customer', 'name' => $name, 'email' => $email, 'is_active' => true])->id;

        DB::table('marketing_consents')->insert([
            'workspace_id' => $this->business->id, 'contact_id' => $id, 'purpose_id' => $this->promotions, 'channel' => 'email', 'status' => 'given',
            'source'       => 'web_form', 'recorded_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function email(): array
    {
        return ['kind' => 'email', 'template_id' => $this->template, 'consent_purpose_id' => $this->promotions];
    }

    /** An e-mail, a day's wait, and another. */
    private function twoEmails(): array
    {
        return [$this->email(), ['kind' => 'wait', 'wait_amount' => 1, 'wait_unit' => 'days'], $this->email()];
    }

    /** Journey $name on $trigger, of $steps - one e-mail, unless given - made active now. */
    private function journey(string $name, string $trigger, array $more = [], ?array $steps = null): int
    {
        $id = $this->postJson(self::JOURNEYS, ['name' => $name, 'trigger' => $trigger, 'steps' => $steps ?? [$this->email()], ...$more])->assertCreated()->json('data.id');
        $this->postJson(self::JOURNEYS."/{$id}/activate")->assertOk();

        return $id;
    }

    /** A cart of two mugs and a towel ($19), its checkout asked with $choices - as a guest, or signed in by $customer's token: its token. */
    private function cartAsked(array $choices, ?string $customer = null): string
    {
        $this->asCustomer($customer);
        $token = $this->cartWith(['ceramic-mug' => 2, 'tea-towel' => 1]);
        $this->quote($token, $choices)->assertOk();

        return $token;
    }

    /** 25 hours on, the carts left since abandoned - by the schedule's run. */
    private function abandonCarts(): void
    {
        $this->travel(25)->hours();
        $this->artisan('ecommerce:abandon-carts')->assertSuccessful();
        Sanctum::actingAs($this->user);
    }

    /** The subscriptions' hourly run, as the scheduler runs it - no one signed in. */
    private function bill(): void
    {
        $this->app['auth']->forgetGuards();
        $this->artisan('customer-subscriptions:invoice')->assertSuccessful();
        Sanctum::actingAs($this->user);
    }

    /** The scheduler's journeys' run: on $day of the business's, at 9 - else a quarter of an hour on. */
    private function runJourneys(?string $day = null): void
    {
        $day === null ? $this->travel(15)->minutes() : $this->travelToDay($day);
        $this->artisan('marketing:run-journeys')->assertSuccessful();
        Sanctum::actingAs($this->user);
    }

    private function travelToDay(string $day): void
    {
        $this->travelTo(CarbonImmutable::parse("{$day} 09:00", app(BusinessCalendar::class)->timezone($this->business)));
    }

    /** The journeys' e-mails sent to $email so far: their HTML. */
    private function sentTo(string $email): array
    {
        return Mail::sent(MarketingCampaignMail::class, fn (MarketingCampaignMail $mail) => $mail->hasTo($email))->map(fn (MarketingCampaignMail $mail) => $mail->htmlBody)->values()->all();
    }

    /** Journey $id's enrolments, by contact: [status, the step they are at, why they left, the event, what it was about]. */
    private function enrolments(int $id): array
    {
        return DB::table('marketing_journey_enrolments')->where('journey_id', $id)->orderBy('contact_id')->get()->mapWithKeys(fn ($row) => [
            (int) $row->contact_id => [$row->status, (int) $row->position, $row->exit_reason, $row->event_key, $row->subject_id === null ? null : (int) $row->subject_id],
        ])->all();
    }

    public function test_an_abandoned_cart_enters_its_customer_once_and_its_e_mails_show_it_till_it_is_ordered_or_expires(): void
    {
        $karim = $this->contact('Karim Rahman', 'Karim@Example.test');
        $this->contact('Laila Ahmed', 'laila@example.test');

        // Nadia's store account, verified - its contact made - and agreed to marketing from it.
        $signedIn = $this->verifiedCustomer('nadia@example.test', 'Nadia Islam');
        $this->asCustomer($signedIn)->putJson(self::STORE.'/account', ['name' => 'Nadia Islam', 'marketing' => true])->assertOk();
        $nadia = (int) DB::table('storefront_customers')->where('email', 'nadia@example.test')->value('contact_id');

        // Laila's cart, abandoned before the journey is made active, does not enter it.
        $this->cartAsked(['name' => 'Laila Ahmed', 'email' => 'laila@example.test']);
        $this->abandonCarts();
        $this->travel(1)->minutes();
        $journey = $this->journey('Come Back', 'abandoned_cart', [], $this->twoEmails());

        // Karim a guest, with his contact's e-mail; Nadia signed in; Rafi a guest whose e-mail no contact has.
        $karimsToken = $this->cartAsked(['name' => 'Karim Rahman', 'email' => 'karim@example.test']);
        $this->cartAsked([], $signedIn);
        $this->cartAsked(['name' => 'Rafi Hasan', 'email' => 'rafi@example.test']);
        $this->abandonCarts();
        $this->runJourneys();

        $carts = EcommerceCart::query()->pluck('id', 'customer_email')->all();
        $this->assertSame([
            $karim => ['active', 3, null, 'cart:'.$carts['karim@example.test'], $carts['karim@example.test']],
            $nadia => ['active', 3, null, 'cart:'.$carts['nadia@example.test'], $carts['nadia@example.test']],
        ], $this->enrolments($journey));

        // Each cart enters once.
        $this->runJourneys();
        $this->assertCount(2, $this->enrolments($journey));
        $this->assertSame([[], []], [$this->sentTo('laila@example.test'), $this->sentTo('rafi@example.test')]);
        $this->assertCount(1, $this->sentTo('nadia@example.test'));

        // The e-mail shows the cart after the message, with a link back to it - its own, signed.
        [$toKarim] = $this->sentTo('karim@example.test');
        foreach (['Hello Karim.', 'Your cart', 'Ceramic Mug', 'Tea Towel', 'USD 16.00', 'USD 19.00', 'Return to Your Cart'] as $shown) {
            $this->assertStringContainsString($shown, $toKarim);
        }

        $links = MarketingCampaignMessage::query()->where('contact_id', $karim)->sole()->links;
        $this->assertSame(1, preg_match('/recover=([0-9]+-[0-9a-f]{40})/', $toKarim.json_encode($links), $found));
        $this->assertStringStartsWith($carts['karim@example.test'].'-', $found[1]);
        $this->getJson(self::JOURNEYS."/{$journey}/enrolments")->assertOk()
            ->assertJsonFragment(['subject' => ['type' => 'cart', 'id' => $carts['karim@example.test'], 'label' => 'Cart of USD 19.00']]);

        // The link opens the cart in this browser - not counted as the recovery e-mail's link; a forged one opens nothing.
        $this->travel(1)->hours();
        $this->asCustomer(null)->postJson(self::STORE.'/cart/recover', ['token' => $carts['karim@example.test'].'-'.str_repeat('0', 40)])->assertNotFound();
        $fresh = $this->asCustomer(null)->postJson(self::STORE.'/cart/recover', ['token' => $found[1]])->assertOk()->assertJsonPath('data.count', 3)->json('data.token');
        $this->asCustomer(null)->withHeaders(['X-Cart-Token' => $karimsToken])->getJson(self::STORE.'/cart')->assertJsonPath('data.lines', []);
        $this->assertSame([EcommerceCart::ACTIVE, null], [EcommerceCart::find($carts['karim@example.test'])->status, EcommerceCart::find($carts['karim@example.test'])->recovery_opened_at]);

        // Karim orders it; Nadia's expires. A day on, before the next e-mail, both leave.
        $this->asCustomer(null);
        $this->place($fresh, $this->order('24.00'))->assertCreated();
        EcommerceCart::query()->whereKey($carts['nadia@example.test'])->update(['expires_at' => now()->subMinute()]);
        Sanctum::actingAs($this->user);
        $this->travel(1)->days();
        $this->runJourneys();

        $this->assertSame([
            $karim => ['exited', 3, 'cart_ordered', 'cart:'.$carts['karim@example.test'], $carts['karim@example.test']],
            $nadia => ['exited', 3, 'cart_expired', 'cart:'.$carts['nadia@example.test'], $carts['nadia@example.test']],
        ], $this->enrolments($journey));
        $this->assertSame([1, 1], [count($this->sentTo('karim@example.test')), count($this->sentTo('nadia@example.test'))]);
        $this->getJson(self::JOURNEYS."/{$journey}/enrolments")->assertOk()
            ->assertJsonFragment(['exit_reason' => 'cart_ordered', 'subject' => ['type' => 'cart', 'id' => $carts['karim@example.test'], 'label' => 'Cart of USD 19.00']]);
    }

    public function test_a_trial_ending_and_a_renewal_enter_the_customer_days_before_and_their_e_mails_show_the_subscription(): void
    {
        $this->postJson('/api/v1/apps/subscriptions/activate')->assertOk();
        $this->travelToDay('2027-01-01');
        $karim   = $this->contact('Karim Rahman', 'karim@example.test');
        $nadia   = $this->contact('Nadia Islam', 'nadia@example.test');
        $rafi    = $this->contact('Rafi Hasan', 'rafi@example.test');
        $dhaka   = $this->business->locations()->where('code', 'DHK')->sole();
        $support = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Support Hours', 'unit' => 'Hour', 'sale_price' => '50.00']);

        // Two support hours at $50.00, monthly in advance - as $fields say otherwise.
        $plan = fn (string $code, array $fields = []) => $this->postJson(self::PLANS, [
            'code'  => $code, 'name' => ucfirst(strtolower($code)), 'currency' => 'USD', 'interval_count' => 1, 'interval_unit' => 'month', 'timing' => 'advance', 'status' => 'active',
            'lines' => [['item_id' => $support->id, 'billing_model' => 'fixed', 'quantity' => '2', 'unit_price' => '50']],
            ...$fields,
        ])->assertCreated()->json('data');
        $subscribe = fn (int $contact, array $plan, array $fields = []) => $this->postJson(self::SUBSCRIPTIONS, [
            'contact_id' => $contact, 'customer_plan_id' => $plan['id'], 'plan_version' => $plan['version'], 'location_id' => $dhaka->id,
            'start_date' => '2027-01-01', 'anchor_date' => '2027-01-01', 'lines' => [['quantity' => null]], 'addons' => [],
            'invoice_method' => 'issue', 'status' => 'active', 'agreed' => true, ...$fields,
        ])->assertCreated()->json('data');

        // Karim in a trial to 31 January; Nadia's two months' term renews by itself on 1 March; Rafi's fixed term ends then.
        $trial = $subscribe($karim, $plan('TRIAL'), ['trial_end_date' => '2027-01-31', 'anchor_date' => '2027-01-31']);
        $gold  = $subscribe($nadia, $plan('GOLD', ['term_periods' => 2, 'renewal' => 'automatic']));
        $fixed = $subscribe($rafi, $plan('FIXED', ['term_periods' => 2, 'renewal' => 'fixed_term']));
        $this->bill();
        $this->assertSame(['trialing', '2027-03-01', '2027-03-01'], [
            CustomerSubscription::find($trial['id'])->status, CustomerSubscription::find($gold['id'])->renews_on?->toDateString(), CustomerSubscription::find($fixed['id'])->renews_on?->toDateString(),
        ]);

        // Three days before the trial ends, Karim enters - once.
        $this->travelToDay('2027-01-27');
        $trials = $this->journey('Trial Reminder', 'trial_ending', ['trigger_days' => 3]);
        $this->runJourneys('2027-01-28');
        $this->runJourneys();
        $this->assertSame([$karim => ['completed', 2, null, 'trial:2027-01-31', $trial['id']]], $this->enrolments($trials));
        [$toKarim] = $this->sentTo('karim@example.test');

        foreach (['Your subscription', $trial['number'], 'Trial', 'Trial ends', '31 Jan 2027', 'USD 100.00 each month, before tax'] as $shown) {
            $this->assertStringContainsString($shown, $toKarim);
        }

        // A week before her term renews, Nadia enters; Rafi's term ending renews nothing.
        $this->travelToDay('2027-02-21');
        $this->bill();
        $renewals = $this->journey('Renewal Notice', 'subscription_renewal', ['trigger_days' => 7], $this->twoEmails());
        $this->runJourneys('2027-02-22');
        $this->assertSame([$nadia => ['active', 3, null, 'renewal:2027-03-01', $gold['id']]], $this->enrolments($renewals));
        [$toNadia] = $this->sentTo('nadia@example.test');
        $this->assertStringContainsString('Renews on', $toNadia);
        $this->assertStringContainsString('01 Mar 2027', $toNadia);
        $this->assertSame([], $this->sentTo('rafi@example.test'));
        $this->getJson(self::JOURNEYS."/{$renewals}/enrolments")->assertOk()
            ->assertJsonPath('data.0.subject', ['type' => 'subscription', 'id' => $gold['id'], 'label' => $gold['number']]);

        // Her cancellation scheduled, she leaves before the next e-mail.
        $this->postJson(self::SUBSCRIPTIONS."/{$gold['id']}/cancellation", ['when' => 'period_end', 'reason' => 'Chose another provider', 'requested_by' => 'customer'])->assertOk();
        $this->runJourneys('2027-02-23');
        $this->assertSame([$nadia => ['exited', 3, 'subscription_ended', 'renewal:2027-03-01', $gold['id']]], $this->enrolments($renewals));
        $this->assertCount(1, $this->sentTo('nadia@example.test'));
    }

    public function test_another_apps_trigger_is_offered_saved_made_active_and_run_only_while_that_app_is_on(): void
    {
        // eCommerce on, Subscriptions off: Abandoned Cart is offered, a subscription's triggers are not - nor saved.
        $this->assertSame(['new_contact', 'first_purchase', 'completed_purchase', 'birthday', 'no_purchase', 'abandoned_cart', 'feedback_request'], $this->getJson(self::JOURNEYS.'/options')->assertOk()->json('data.triggers'));
        $this->postJson(self::JOURNEYS, ['name' => 'Trial Reminder', 'trigger' => 'trial_ending', 'trigger_days' => 3, 'steps' => [$this->email()]])
            ->assertJsonValidationErrors(['trigger' => 'Subscription Trial Ending needs the Subscriptions app: turn it on in the Apps Center first.']);

        // Subscriptions on: its triggers count 0 to 90 days before; No Purchase 1 day or more without one; the others none.
        $this->postJson('/api/v1/apps/subscriptions/activate')->assertOk();
        $this->assertContains('subscription_renewal', $this->getJson(self::JOURNEYS.'/options')->json('data.triggers'));
        $save = fn (string $trigger, ?int $days) => $this->postJson(self::JOURNEYS, ['name' => "On {$trigger}", 'trigger' => $trigger, 'trigger_days' => $days, 'steps' => [$this->email()]]);
        $save('trial_ending', null)->assertJsonValidationErrors(['trigger_days' => 'Say how many days before it a contact enters.']);
        $save('subscription_renewal', 91)->assertJsonValidationErrors(['trigger_days' => 'Choose 90 days before at most.']);
        $save('trial_ending', -1)->assertJsonValidationErrors(['trigger_days' => 'Choose 0 days or more.']);
        $save('no_purchase', 0)->assertJsonValidationErrors(['trigger_days' => 'Choose at least 1 day.']);
        $save('no_purchase', null)->assertJsonValidationErrors(['trigger_days' => 'Say how many days without a purchase enter a contact.']);
        $this->assertSame(0, $save('subscription_renewal', 0)->assertCreated()->json('data.trigger_days'));
        $this->assertNull($save('abandoned_cart', 5)->assertCreated()->json('data.trigger_days'));

        // eCommerce off: a journey on Abandoned Cart is not made active - it says why - nor its trigger offered or chosen; a draft on it still changes.
        $draft  = $this->postJson(self::JOURNEYS, ['name' => 'Cart Draft', 'trigger' => 'abandoned_cart', 'steps' => [$this->email()]])->assertCreated()->json('data.id');
        $active = $this->journey('Cart Reminder', 'abandoned_cart');
        $this->postJson('/api/v1/apps/ecommerce/deactivate')->assertOk();
        $this->getJson(self::JOURNEYS."/{$draft}")->assertOk()->assertJsonPath('data.trigger_app_off', true);
        $this->postJson(self::JOURNEYS."/{$draft}/activate")->assertJsonValidationErrors(['trigger' => 'Its trigger, Abandoned Cart, needs the eCommerce app: turn it on first.']);
        $this->putJson(self::JOURNEYS."/{$draft}", ['name' => 'Cart Draft Two', 'trigger' => 'abandoned_cart'])->assertOk()->assertJsonPath('data.trigger_app_off', true);
        $this->putJson(self::JOURNEYS."/{$draft}", ['trigger' => 'new_contact'])->assertOk()->assertJsonPath('data.trigger_app_off', false);
        $this->putJson(self::JOURNEYS."/{$draft}", ['trigger' => 'abandoned_cart'])->assertJsonValidationErrors(['trigger' => 'Abandoned Cart needs the eCommerce app: turn it on in the Apps Center first.']);
        $this->assertNotContains('abandoned_cart', $this->getJson(self::JOURNEYS.'/options')->json('data.triggers'));
        $this->putJson(self::JOURNEYS."/{$active}", ['name' => 'Cart Reminder Two'])->assertOk()->assertJsonPath('data.trigger_app_off', true);

        // The active one waits: its runs pass it by till eCommerce is on again.
        $checked = DB::table('marketing_journeys')->where('id', $active)->value('checked_until');
        $this->runJourneys();
        $this->assertSame($checked, DB::table('marketing_journeys')->where('id', $active)->value('checked_until'));
        $this->postJson('/api/v1/apps/ecommerce/activate')->assertOk();
        $this->getJson(self::JOURNEYS."/{$active}")->assertOk()->assertJsonPath('data.trigger_app_off', false);
        $this->runJourneys();
        $this->assertNotSame($checked, DB::table('marketing_journeys')->where('id', $active)->value('checked_until'));
    }
}
