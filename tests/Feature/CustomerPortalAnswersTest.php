<?php

namespace Tests\Feature;

use App\Jobs\SendDocumentEmail;
use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
use App\Models\Shared\UserNotification;
use App\Models\User\Contact;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionChange;
use App\Models\User\Location;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Models\User\WorkspaceMember;
use App\Services\Shared\BusinessCalendar;
use App\Services\User\Workspaces\SetUpNewWorkspace;
use App\Support\Permissions;
use Carbon\CarbonImmutable;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 20 Phase H2a: what a customer answers from their portal (20.28) - a
 * new price that waits for their answer, accepted or declined, and the next
 * term of a subscription on Manual Renewal, confirmed - each with their
 * name, recorded as theirs, logged as their doing and told to the business;
 * once only, never another customer's, and only as the settings let them.
 */
class CustomerPortalAnswersTest extends TestCase
{
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const PLANS = '/api/v1/subscriptions/plans';

    private const SUBSCRIPTIONS = '/api/v1/subscriptions/subscriptions';

    private const SETTINGS = '/api/v1/business-settings/subscriptions';

    private const ASKED = 'Its price changes from 01 Feb 2027: from USD 100.00 to USD 120.00 monthly, before tax. Do you accept the new price? Unless you accept it by 01 Feb 2027, it goes on at its present price.';

    private User $user;

    private Workspace $business;

    private Location $dhaka;

    private Contact $karim;

    private array $items;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        Queue::fake([SendDocumentEmail::class]);
        Mail::fake();

        $this->offerSalesLite();
        $subscriptions = Application::create(['app_key' => 'subscriptions', 'name' => 'Subscriptions', 'family_key' => 'subscriptions', 'edition' => 'full', 'category_id' => Application::sole()->category_id, 'sort_order' => 50, 'is_active' => true, 'status' => 'available']);
        $subscriptions->packages()->attach(Package::pluck('id'));

        $this->user     = $this->signIn();
        $this->business = $this->businessOf($this->user);
        $this->business->forceFill(['base_currency' => 'USD'])->save();
        $this->business->package()->associate(Package::where('key', 'premium')->sole())->save();
        // The owner as a member, so the business's notices reach them.
        app(SetUpNewWorkspace::class)->handle($this->business, $this->user, 'api');

        $this->dhaka = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Dhaka', 'code' => 'DHK']);
        $this->karim = $this->business->contacts()->create(['name' => 'Karim Rahman', 'role' => 'customer', 'email' => 'karim@example.test', 'customer_payment_terms' => 7]);
        $this->items = [
            'support' => $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Support Hours', 'unit' => 'Hour', 'sale_price' => '50.00']),
            'seat'    => $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Cloud Seat', 'unit' => 'Seat', 'sale_price' => '10.00']),
        ];

        $this->postJson('/api/v1/apps/subscriptions/activate')->assertOk();
        $this->travelTo(CarbonImmutable::parse('2027-01-01 10:00', app(BusinessCalendar::class)->timezone($this->business)));
    }

    /** $code: a support hour at $50.00 and 5 seats at $10.00, monthly in advance - $100.00 - as $fields say otherwise. */
    private function plan(string $code, array $fields = []): array
    {
        return $this->postJson(self::PLANS, [
            'code' => $code, 'name' => ucfirst(strtolower($code)), 'currency' => 'USD', 'interval_count' => 1, 'interval_unit' => 'month', 'timing' => 'advance', 'status' => 'active',
            'lines' => [
                ['item_id' => $this->items['support']->id, 'billing_model' => 'fixed', 'quantity' => '1', 'unit_price' => '50'],
                ['item_id' => $this->items['seat']->id, 'billing_model' => 'per_unit', 'quantity' => '5', 'unit_price' => '10'],
            ],
            ...$fields,
        ])->assertCreated()->json('data');
    }

    /** $contact on $plan at Dhaka from 1 January, active - its first period invoiced by the hourly run. */
    private function subscribed(Contact $contact, array $plan): array
    {
        $subscription = $this->postJson(self::SUBSCRIPTIONS, [
            'contact_id' => $contact->id, 'customer_plan_id' => $plan['id'], 'plan_version' => 1, 'location_id' => $this->dhaka->id,
            'start_date' => '2027-01-01', 'anchor_date' => '2027-01-01', 'lines' => [['quantity' => null], ['quantity' => '5']], 'addons' => [],
            'invoice_method' => 'issue', 'status' => 'active', 'agreed' => true,
        ])->assertCreated()->json('data');

        $this->app['auth']->forgetGuards();
        $this->artisan('customer-subscriptions:invoice')->assertSuccessful();
        Sanctum::actingAs($this->user);

        return $subscription;
    }

    /** $plan's new prices - $60.00 an hour, $12.00 a seat: $120.00 - from 1 February, its customers asked to accept them. */
    private function repriced(array $plan, array $subscriptions): void
    {
        $this->putJson(self::PLANS."/{$plan['id']}", [
            ...Arr::only($plan, ['code', 'name', 'description', 'currency', 'interval_count', 'interval_unit', 'timing', 'payment_terms', 'notes']),
            'lines'  => array_map(fn (array $line, string $price) => [...Arr::only($line, ['id', 'item_id', 'description', 'billing_model', 'quantity', 'discountable']), 'unit_price' => $price], $plan['lines'], ['60', '12']),
            'addons' => [],
        ])->assertOk();

        $this->postJson(self::PLANS."/{$plan['id']}/price-changes", [
            'subscription_ids' => array_column($subscriptions, 'id'), 'effective' => 'date', 'effective_on' => '2027-02-01', 'needs_answer' => true,
        ])->assertOk();
    }

    /** The portal of $subscription's customer, e-mailed them from it. */
    private function portalOf(array $subscription): string
    {
        $url = $this->postJson(self::SUBSCRIPTIONS."/{$subscription['id']}/portal-link")->assertOk()->json('data.link.url');

        return substr($url, strlen(rtrim((string) config('app.url'), '/')));
    }

    private function changeOf(array $subscription): CustomerSubscriptionChange
    {
        return CustomerSubscriptionChange::query()->where('customer_subscription_id', $subscription['id'])->sole();
    }

    private function settings(array $data): void
    {
        $this->putJson(self::SETTINGS, ['subscription_prefix' => 'SUB-', 'default_interval_count' => 1, 'default_interval_unit' => 'month', 'default_timing' => 'advance', ...$data])->assertOk();
    }

    /** Back on the portal at $subscription, told $message - $done: recorded. */
    private function said(TestResponse $response, string $portal, array $subscription, bool $done, string $message): void
    {
        $anchor = "subscription-{$subscription['id']}";

        $response->assertRedirect(url($portal)."#{$anchor}")->assertSessionHas('portal_said', ['anchor' => $anchor, 'done' => $done, 'message' => $message]);
    }

    /** In the Activity Log as the customer's doing - no one in the business. */
    private function loggedByCustomer(string $description): void
    {
        $this->assertTrue(ActivityLog::query()->where('description', $description)->whereNull('user_id')->where('properties->customer', true)->exists(), "Not logged: {$description}");
    }

    /** @return list<array{0: int, 1: string, 2: string, 3: string}> the business told: whom, what and where */
    private function notices(): array
    {
        return UserNotification::query()->where('trigger', 'subscriptions.portal_answer')->orderBy('id')->get()
            ->map(fn (UserNotification $notice) => [$notice->user_id, $notice->title, $notice->body, $notice->link])->all();
    }

    public function test_a_customer_accepts_or_declines_a_new_price_from_their_portal_once_as_the_business_lets_them(): void
    {
        $gold   = $this->plan('GOLD');
        $first  = $this->subscribed($this->karim, $gold);
        $second = $this->subscribed($this->karim, $gold);
        $rahim  = $this->business->contacts()->create(['name' => 'Rahim Uddin', 'role' => 'customer', 'email' => 'rahim@example.test', 'customer_payment_terms' => 7]);
        $his    = $this->subscribed($rahim, $gold);
        $this->repriced($gold, [$first, $second, $his]);
        [$one, $two, $theirs] = [$this->changeOf($first), $this->changeOf($second), $this->changeOf($his)];
        $portal = $this->portalOf($first);

        // His page asks him of each of his - with his name - and may send it back to itself only.
        $page = $this->get($portal)->assertOk()->assertSeeText(self::ASKED)
            ->assertSee("action=\"{$portal}/subscriptions/{$first['id']}/changes/{$one->id}/answer\"", false)
            ->assertSee("action=\"{$portal}/subscriptions/{$second['id']}/changes/{$two->id}/answer\"", false)
            ->assertDontSee("/subscriptions/{$his['id']}/changes/", false)
            ->assertSee('name="name"', false)->assertSeeText('Accept')->assertSeeText('Decline');
        $this->assertStringContainsString("form-action 'self'", $page->headers->get('Content-Security-Policy'));
        $this->assertSame(2, substr_count($page->getContent(), 'Do you accept the new price?'));

        // Who answers, and how: asked for - said beside it.
        $answer = "{$portal}/subscriptions/{$first['id']}/changes/{$one->id}/answer";
        $this->post($answer, ['answer' => 'accepted', 'name' => ' ', 'for' => "subscription-{$first['id']}"])
            ->assertRedirect(url($portal)."#subscription-{$first['id']}")->assertSessionHasErrors(['name' => 'Please enter your name: who answers.']);
        $this->get($portal)->assertOk()->assertSeeText('Please enter your name: who answers.');
        $this->post($answer, ['answer' => 'maybe', 'name' => 'Karim'])->assertSessionHasErrors(['answer' => 'Choose Accept or Decline.']);
        $this->assertNull($one->refresh()->answer);

        // Accepted: his answer, from the portal - made on its day, as one recorded by hand is.
        $this->said($this->post($answer, ['answer' => 'accepted', 'name' => 'Karim Rahman']), $portal, $first, true, "Thank you: SUB-00001's new price applies from 01 Feb 2027.");
        $one->refresh();
        $this->assertSame(['scheduled', 'accepted', 'Through the customer portal, by Karim Rahman', null], [$one->status, $one->answer, $one->answer_how, $one->answered_by]);
        $this->assertNotNull($one->answered_at);
        $this->loggedByCustomer('Karim Rahman accepted the new price of subscription SUB-00001 through the customer portal (price change 1), from 01 Feb 2027 (as Karim Rahman)');
        $this->getJson(self::SUBSCRIPTIONS."/{$first['id']}")->assertOk()
            ->assertJsonPath('data.changes.0.answer', 'accepted')->assertJsonPath('data.changes.0.answered_by', null)
            ->assertJsonPath('data.changes.0.answer_how', 'Through the customer portal, by Karim Rahman');

        // Its page no longer asks; and once is all.
        $this->followingRedirects()->post($answer, ['answer' => 'declined', 'name' => 'Karim Rahman'])->assertOk()
            ->assertSeeText('There is no new price of SUB-00001 waiting for your answer here.');
        $this->assertSame(['scheduled', 'accepted'], [$one->refresh()->status, $one->answer]);
        $this->assertSame(1, substr_count($this->get($portal)->getContent(), 'Do you accept the new price?'));

        // Not asked there, as the business now says: his other one waits on, for a reply to its e-mail.
        $this->settings(['portal_price_answers' => false]);
        $this->getJson(self::SETTINGS)->assertOk()->assertJsonPath('data.portal_price_answers', false)->assertJsonPath('data.portal_renewals', true);
        $this->get($portal)->assertOk()->assertDontSeeText('Do you accept the new price?');
        $decline = "{$portal}/subscriptions/{$second['id']}/changes/{$two->id}/answer";
        $this->said($this->post($decline, ['answer' => 'declined', 'name' => 'Karim']), $portal, $second, false, 'There is no new price of SUB-00002 waiting for your answer here.');
        $this->assertNull($two->refresh()->answer);

        // Asked again: declined - it keeps its price.
        $this->settings(['portal_price_answers' => true]);
        $this->said($this->post($decline, ['answer' => 'declined', 'name' => 'Karim']), $portal, $second, true, 'Thank you: SUB-00002 keeps its present price.');
        $two->refresh();
        $this->assertSame(['declined', 'declined', 'Through the customer portal, by Karim', null], [$two->status, $two->answer, $two->answer_how, $two->answered_by]);
        $this->loggedByCustomer('Karim Rahman declined the new price of subscription SUB-00002 through the customer portal (price change 1) (as Karim) - it keeps its price');

        // Never another customer's - nor one his link does not name.
        $this->said($this->post("{$portal}/subscriptions/{$his['id']}/changes/{$theirs->id}/answer", ['answer' => 'accepted', 'name' => 'Karim']), $portal, $his, false, 'There is no such subscription of yours.');
        $this->said($this->post("{$portal}/subscriptions/{$second['id']}/changes/{$theirs->id}/answer", ['answer' => 'accepted', 'name' => 'Karim']), $portal, $second, false, 'There is no new price of SUB-00002 waiting for your answer here.');
        $this->assertNull($theirs->refresh()->answer);

        // The business told: those who set prices, at its location - once an answer.
        $this->assertSame([
            [$this->user->id, 'Karim Rahman accepted the new price of SUB-00001', 'It applies from 01 Feb 2027: answered through the customer portal by Karim Rahman.', "/subscriptions/{$first['id']}"],
            [$this->user->id, 'Karim Rahman declined the new price of SUB-00002', 'It keeps its present price: answered through the customer portal by Karim.', "/subscriptions/{$second['id']}"],
        ], $this->notices());

        // Revoked: it answers nothing more.
        $this->deleteJson(self::SUBSCRIPTIONS."/{$first['id']}/portal-link")->assertOk();
        $this->post($answer, ['answer' => 'accepted', 'name' => 'Karim'])->assertStatus(410)->assertSeeText('This page is no longer available');
    }

    public function test_a_customer_confirms_the_next_term_of_one_on_manual_renewal_from_their_portal_once(): void
    {
        $manual = $this->subscribed($this->karim, $this->plan('TERM', ['term_periods' => 2, 'renewal' => 'manual']));
        $fixed  = $this->subscribed($this->karim, $this->plan('FIXED', ['term_periods' => 2, 'renewal' => 'fixed_term']));
        $open   = $this->subscribed($this->karim, $this->plan('OPEN'));
        $portal = $this->portalOf($manual);
        $asked  = 'Renew it for another 2 months from 01 Mar 2027? Unless it is renewed, it ends on 28 Feb 2027.';
        $clerk  = User::factory()->create();
        $this->business->members()->create(['user_id' => $clerk->id, 'status' => 'active', 'location_access' => WorkspaceMember::ALL_LOCATIONS,
            'role_id' => $this->business->roles()->create(['name' => 'Clerk', 'permissions' => Permissions::expand(['subscriptions.subscriptions.view'])])->id]);
        $renew  = "{$portal}/subscriptions/{$manual['id']}/renew";

        // Asked of the one on Manual Renewal only: a fixed term is the business's to renew, an open one runs on.
        $page = $this->get($portal)->assertOk()->assertSeeText($asked)->assertSee("action=\"{$renew}\"", false)
            ->assertDontSee("/subscriptions/{$fixed['id']}/renew", false)->assertDontSee("/subscriptions/{$open['id']}/renew", false);
        $this->assertSame(1, substr_count($page->getContent(), 'Renew it for another'));
        $this->said($this->post("{$portal}/subscriptions/{$fixed['id']}/renew", ['name' => 'Karim']), $portal, $fixed, false, "SUB-00002's next term is not waiting for your confirmation here.");
        $this->said($this->post("{$portal}/subscriptions/{$open['id']}/renew", ['name' => 'Karim']), $portal, $open, false, "SUB-00003's next term is not waiting for your confirmation here.");

        // Not there, as the business says - nor without his name.
        $this->settings(['portal_renewals' => false]);
        $this->get($portal)->assertOk()->assertDontSeeText('Renew it for another');
        $this->said($this->post($renew, ['name' => 'Karim Rahman']), $portal, $manual, false, "SUB-00001's next term is not waiting for your confirmation here.");
        $this->settings(['portal_renewals' => true, 'renewal_confirmation' => true]);
        $this->post($renew, ['name' => ''])->assertSessionHasErrors(['name' => 'Please enter your name: who confirms it.']);
        $this->assertNull(CustomerSubscription::query()->findOrFail($manual['id'])->renewed_term);

        // Confirmed: his confirmation, from the portal - it renews on 1 March, as one confirmed by hand does.
        $this->followingRedirects()->post($renew, ['name' => 'Karim Rahman'])->assertOk()
            ->assertSeeText('Thank you: SUB-00001 renews for another 2 months from 01 Mar 2027.')
            ->assertSeeText('2 months, 01 Jan 2027 to 28 Feb 2027 - it renews on 01 Mar 2027')->assertDontSeeText($asked);
        $renewed = CustomerSubscription::query()->findOrFail($manual['id']);
        $this->assertSame([1, null, 'Through the customer portal, by Karim Rahman'], [$renewed->renewed_term, $renewed->renewed_by, $renewed->renewal_confirmation]);
        $this->loggedByCustomer('Karim Rahman confirmed the renewal of subscription SUB-00001 through the customer portal: term 2, 2 months from 01 Mar 2027 (as Karim Rahman)');
        $this->getJson(self::SUBSCRIPTIONS."/{$manual['id']}")->assertOk()
            ->assertJsonPath('data.schedule.term.renewed.by', null)
            ->assertJsonPath('data.schedule.term.renewed.confirmation', 'Through the customer portal, by Karim Rahman');

        // Once is all.
        $this->said($this->post($renew, ['name' => 'Karim Rahman']), $portal, $manual, false, "SUB-00001's next term is not waiting for your confirmation here.");

        // The business told: those who renew subscriptions, at its location - not one who may only see them.
        $this->assertSame([[$this->user->id, 'Karim Rahman renewed SUB-00001', 'For another 2 months from 01 Mar 2027: confirmed through the customer portal by Karim Rahman.', "/subscriptions/{$manual['id']}"]], $this->notices());

        // On its day it renews - as its customer confirmed it.
        $this->travelTo(CarbonImmutable::parse('2027-03-01 10:00', app(BusinessCalendar::class)->timezone($this->business)));
        $this->app['auth']->forgetGuards();
        $this->artisan('customer-subscriptions:invoice')->assertSuccessful();
        $this->assertTrue(ActivityLog::query()->where('description', 'Renewed subscription SUB-00001 for another 2 months from 01 Mar 2027 (term 2), as its customer confirmed it: through the customer portal, by Karim Rahman')->exists());
    }
}
