<?php

namespace Tests\Feature;

use App\Jobs\SendDocumentEmail;
use App\Mail\RecordMail;
use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
use App\Models\User\Contact;
use App\Models\User\CustomerPortalLink;
use App\Models\User\CustomerSubscriptionPeriod;
use App\Models\User\DocumentLink;
use App\Models\User\Location;
use App\Models\User\PaymentAccount;
use App\Models\User\SalesDocument;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Models\User\WorkspaceMember;
use App\Services\Shared\BusinessCalendar;
use App\Support\FeatureCatalog;
use App\Support\Permissions;
use Carbon\CarbonImmutable;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\HoldsFeaturesBack;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 20 Phase H1: the customer portal (20.28) - a customer's secure link,
 * e-mailed from a subscription's page, opening their subscriptions and
 * invoices without signing in, each invoice at its own secure link; never a
 * draft, nor anything of another customer's; revoked, it opens nothing.
 */
class CustomerPortalTest extends TestCase
{
    use HoldsFeaturesBack;
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const SUBSCRIPTIONS = '/api/v1/subscriptions/subscriptions';

    private User $user;

    private Workspace $business;

    private Location $dhaka;

    private Contact $karim;

    private PaymentAccount $bank;

    private array $plan;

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

        $this->dhaka = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Dhaka', 'code' => 'DHK']);
        $this->karim = $this->business->contacts()->create(['name' => 'Karim Rahman', 'role' => 'customer', 'email' => 'karim@example.test', 'customer_payment_terms' => 7]);
        $this->bank  = $this->business->paymentAccounts()->create(['type' => 'bank', 'name' => 'City Bank', 'currency' => 'USD', 'bank_name' => 'City Bank PLC', 'account_number' => '1234567890', 'show_on_documents' => true]);
        $support     = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Support Hours', 'unit' => 'Hour', 'sale_price' => '50.00']);
        $seat        = $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => 'Cloud Seat', 'unit' => 'Seat', 'sale_price' => '10.00']);

        $this->postJson('/api/v1/apps/subscriptions/activate')->assertOk();

        $this->plan = $this->postJson('/api/v1/subscriptions/plans', [
            'code' => 'GOLD', 'name' => 'Gold', 'currency' => 'USD', 'interval_count' => 1, 'interval_unit' => 'month', 'timing' => 'advance', 'status' => 'active',
            'lines' => [
                ['item_id' => $support->id, 'billing_model' => 'fixed', 'quantity' => '1', 'unit_price' => '50'],
                ['item_id' => $seat->id, 'billing_model' => 'per_unit', 'quantity' => '5', 'unit_price' => '10'],
            ],
        ])->assertCreated()->json('data');

        $this->onDay('2027-01-01');
    }

    private function onDay(string $day): void
    {
        $this->travelTo(CarbonImmutable::parse("{$day} 10:00", app(BusinessCalendar::class)->timezone($this->business)));
    }

    /** $contact on Gold at Dhaka from 1 January - a draft, or active - its first period invoiced by the hourly run: $100.00, due on 8 January. */
    private function subscribed(Contact $contact, string $status = 'active'): array
    {
        $subscription = $this->postJson(self::SUBSCRIPTIONS, [
            'contact_id' => $contact->id, 'customer_plan_id' => $this->plan['id'], 'plan_version' => 1, 'location_id' => $this->dhaka->id,
            'start_date' => '2027-01-01', 'anchor_date' => '2027-01-01', 'lines' => [['quantity' => null], ['quantity' => '5']], 'addons' => [],
            'invoice_method' => 'issue', 'status' => $status, 'agreed' => true,
        ])->assertCreated()->json('data');

        $this->app['auth']->forgetGuards();
        $this->artisan('customer-subscriptions:invoice')->assertSuccessful();
        Sanctum::actingAs($this->user);

        return $subscription;
    }

    private function invoiceOf(array $subscription): SalesDocument
    {
        return CustomerSubscriptionPeriod::query()->where('customer_subscription_id', $subscription['id'])->where('kind', 'period')->where('sequence', 0)->sole()->invoice;
    }

    /** The page $url opens, at the API's own address. */
    private function path(string $url): string
    {
        return substr($url, strlen(rtrim((string) config('app.url'), '/')));
    }

    private function logged(string $description): void
    {
        $this->assertTrue(ActivityLog::query()->where('description', $description)->where('user_id', $this->user->id)->exists(), "Not logged: {$description}");
    }

    public function test_a_customers_portal_link_is_e_mailed_and_opens_their_subscriptions_and_invoices_until_revoked(): void
    {
        $gold    = $this->subscribed($this->karim);
        $draft   = $this->subscribed($this->karim, 'draft');
        $rahim   = $this->business->contacts()->create(['name' => 'Rahim Uddin', 'role' => 'customer', 'email' => 'rahim@example.test', 'customer_payment_terms' => 7]);
        $his     = $this->subscribed($rahim);
        $invoice = $this->invoiceOf($gold);
        $other   = $this->invoiceOf($his);

        // Never sent: none, yet - where it would go.
        $this->getJson(self::SUBSCRIPTIONS."/{$gold['id']}/portal-link")->assertOk()
            ->assertExactJson(['data' => ['email' => 'karim@example.test', 'sendable' => true, 'link' => null]]);

        $sent = $this->postJson(self::SUBSCRIPTIONS."/{$gold['id']}/portal-link")->assertOk()
            ->assertJsonPath('message', 'E-mailed Karim Rahman the link to their customer portal.')
            ->assertJsonPath('data.link.views', 0)
            ->assertJsonPath('data.link.sent_by', trim("{$this->user->first_name} {$this->user->last_name}"))
            ->json('data.link');
        $url = $sent['url'];
        $this->assertMatchesRegularExpression('#^'.preg_quote(rtrim((string) config('app.url'), '/'), '#').'/portal/[A-Za-z0-9]{48}$#', $url);
        $business = $this->business->name;
        Mail::assertQueued(RecordMail::class, fn (RecordMail $mail) => $mail->hasTo('karim@example.test') && $mail->mailSubject === "Your subscriptions with {$business}"
            && str_contains($mail->body, "Dear Karim Rahman,\n\nSee your subscriptions with {$business} - what each one bills and when - and your invoices, to see and pay them, here:\n{$url}"));
        $this->logged('E-mailed Karim Rahman the link to their customer portal');

        // Sent again, from his other subscription too: the same link - one a customer.
        $this->postJson(self::SUBSCRIPTIONS."/{$gold['id']}/portal-link")->assertOk()->assertJsonPath('data.link.url', $url);
        $this->getJson(self::SUBSCRIPTIONS."/{$draft['id']}/portal-link")->assertOk()->assertJsonPath('data.link.url', $url)->assertJsonPath('data.sendable', false);
        $this->assertSame(1, CustomerPortalLink::query()->count());

        // His page: his subscription - what it bills, how and when - and his invoice, to pay; not the draft, nothing of Rahim's.
        $page = $this->get($this->path($url))->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertSeeText('Karim Rahman')->assertSeeText('USD 100.00 to pay')
            ->assertSeeText('Gold')->assertSeeText($gold['number'])->assertSeeText('Active')
            ->assertSeeText('USD 100.00, billed monthly in advance - before tax')
            ->assertSeeText('Support Hours')->assertSeeText('5 × USD 10.00')->assertSeeText('USD 50.00')
            ->assertSeeText('Next invoice')->assertSeeText('01 Feb 2027')->assertSeeText('This period')->assertSeeText('01 Jan 2027 to 31 Jan 2027')
            ->assertSeeText($invoice->number)->assertSeeText('To pay')->assertSeeText('Due 08 Jan 2027')->assertSeeText('View and pay')
            ->assertDontSeeText($his['number'])->assertDontSeeText($other->number)->assertDontSeeText('Rahim');
        if ($draft['number'] ?? null) {
            $page->assertDontSeeText($draft['number']);
        }
        $this->assertStringContainsString("default-src 'none'", $page->headers->get('Content-Security-Policy'));
        $this->assertSame(1, CustomerPortalLink::query()->sole()->views);
        $this->getJson(self::SUBSCRIPTIONS."/{$gold['id']}/portal-link")->assertOk()->assertJsonPath('data.link.views', 1);

        // His invoice opens at its own secure link, made by none; Rahim's is not his to open.
        $this->get($this->path($url)."/invoices/{$invoice->id}")->assertRedirect(rtrim((string) config('app.url'), '/').'/d/'.DocumentLink::query()->where('linkable_id', $invoice->id)->sole()->token);
        $this->assertNull(DocumentLink::query()->where('linkable_id', $invoice->id)->sole()->created_by);
        $this->get($this->path($url)."/invoices/{$other->id}")->assertStatus(410);

        // Overdue a week on, then paid: as he reads it.
        $this->onDay('2027-01-15');
        $this->get($this->path($url))->assertOk()->assertSeeText('Overdue')->assertSeeText('USD 100.00 of it overdue');
        $this->postJson("/api/v1/sales/invoices/{$invoice->id}/payments", [
            'payment_date' => '2027-01-15', 'payment_account_id' => $this->bank->id, 'amount' => '100.00', 'method' => 'bank_transfer', 'reference' => 'TRF-1',
        ])->assertCreated();
        $this->get($this->path($url))->assertOk()->assertSeeText('Nothing to pay')->assertSeeText('Paid')->assertDontSeeText('View and pay');

        // Revoked: it opens nothing - his page, nor his invoice - and sending again makes a new one.
        $this->deleteJson(self::SUBSCRIPTIONS."/{$gold['id']}/portal-link")->assertOk()
            ->assertJsonPath('message', 'Portal link revoked: it opens nothing more. Send it again for a new one.')
            ->assertJsonPath('data.link', null);
        $this->logged("Revoked Karim Rahman's customer portal link: it opens nothing more");
        $this->get($this->path($url))->assertStatus(410)->assertSeeText('This page is no longer available');
        $this->get($this->path($url)."/invoices/{$invoice->id}")->assertStatus(410);
        $again = $this->postJson(self::SUBSCRIPTIONS."/{$gold['id']}/portal-link")->assertOk()->json('data.link.url');
        $this->assertNotSame($url, $again);
        $this->get($this->path($again))->assertOk()->assertSeeText($gold['number']);

        // Held back by izSuite: none opens or is sent, the subscription still shown; back, it opens as before.
        $this->holdBack(FeatureCatalog::CUSTOMER_PORTAL);
        $this->get($this->path($again))->assertStatus(410);
        $this->getJson(self::SUBSCRIPTIONS."/{$gold['id']}/portal-link")->assertForbidden()->assertJsonPath('message', FeatureCatalog::CLOSED);
        $this->postJson(self::SUBSCRIPTIONS."/{$gold['id']}/portal-link")->assertForbidden();
        $this->getJson(self::SUBSCRIPTIONS."/{$gold['id']}")->assertOk();
        $this->giveBack(FeatureCatalog::CUSTOMER_PORTAL);
        $this->get($this->path($again))->assertOk();

        // The Subscriptions app switched off: none opens.
        $this->postJson('/api/v1/apps/subscriptions/deactivate')->assertOk();
        $this->get($this->path($again))->assertStatus(410);
    }

    public function test_a_portal_link_goes_only_to_a_customer_with_an_address_from_a_subscription_that_has_begun_by_one_who_may_send_invoices(): void
    {
        $draft = $this->subscribed($this->karim, 'draft');
        $this->postJson(self::SUBSCRIPTIONS."/{$draft['id']}/portal-link")->assertStatus(409)
            ->assertJsonPath('message', 'Activate it first: the portal shows the subscriptions that have begun.');

        $rahim = $this->business->contacts()->create(['name' => 'Rahim Uddin', 'role' => 'customer', 'customer_payment_terms' => 7]);
        $his   = $this->subscribed($rahim);
        $this->getJson(self::SUBSCRIPTIONS."/{$his['id']}/portal-link")->assertOk()->assertJsonPath('data.email', null);
        $this->postJson(self::SUBSCRIPTIONS."/{$his['id']}/portal-link")->assertStatus(409)
            ->assertJsonPath('message', 'Rahim Uddin has no e-mail address: add one to their contact first.');
        $this->deleteJson(self::SUBSCRIPTIONS."/{$his['id']}/portal-link")->assertStatus(409)
            ->assertJsonPath('message', 'Rahim Uddin has no portal link to revoke.');
        $this->assertSame(0, CustomerPortalLink::query()->count());
        Mail::assertNotQueued(RecordMail::class);

        // One who sees subscriptions but may not send invoices: none of it.
        $gold  = $this->subscribed($this->karim);
        $clerk = User::factory()->create();
        $this->business->members()->create(['user_id' => $clerk->id, 'status' => 'active', 'location_access' => WorkspaceMember::ALL_LOCATIONS,
            'role_id' => $this->business->roles()->create(['name' => 'Clerk', 'permissions' => Permissions::expand(['subscriptions.subscriptions.view'])])->id]);
        Sanctum::actingAs($clerk);
        $this->getJson(self::SUBSCRIPTIONS."/{$gold['id']}")->assertOk();
        $this->getJson(self::SUBSCRIPTIONS."/{$gold['id']}/portal-link")->assertForbidden();
        $this->postJson(self::SUBSCRIPTIONS."/{$gold['id']}/portal-link")->assertForbidden();
        $this->deleteJson(self::SUBSCRIPTIONS."/{$gold['id']}/portal-link")->assertForbidden();

        // A link that never was: the same page as a revoked one.
        $this->get('/portal/'.str_repeat('a', 48))->assertStatus(410)->assertSeeText('This page is no longer available');
    }
}
