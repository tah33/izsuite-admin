<?php

namespace Tests\Feature;

use App\Mail\DocumentMail;
use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
use App\Models\User\Contact;
use App\Models\User\CustomerPortalLink;
use App\Models\User\CustomerSubscription;
use App\Models\User\DocumentEmail;
use App\Models\User\Location;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Models\User\WorkspaceMember;
use App\Services\Shared\BusinessCalendar;
use App\Support\Permissions;
use Carbon\CarbonImmutable;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 20 Phase H3: a subscription's confirmation (20.29) - what it bills and
 * when, as a PDF in the invoice's template - from its page under View
 * Subscriptions, for one that has begun; e-mailed with it to its customer
 * under Send or Share Invoices, its words from Settings → Email; and saved
 * from its customer's portal, theirs alone.
 */
class CustomerSubscriptionDocumentsTest extends TestCase
{
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const SUBSCRIPTIONS = '/api/v1/subscriptions/subscriptions';

    private User $user;

    private Workspace $business;

    private Location $dhaka;

    private Contact $karim;

    private array $plan;

    private bool $gotenbergDown = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        Mail::fake();
        Http::preventStrayRequests();
        Http::fake(['*/forms/chromium/convert/html' => fn () => $this->gotenbergDown
            ? Http::response('down', 503)
            : Http::response('%PDF-1.7 fake', 200, ['Content-Type' => 'application/pdf'])]);

        $this->offerSalesLite();
        $subscriptions = Application::create(['app_key' => 'subscriptions', 'name' => 'Subscriptions', 'family_key' => 'subscriptions', 'edition' => 'full', 'category_id' => Application::sole()->category_id, 'sort_order' => 50, 'is_active' => true, 'status' => 'available']);
        $subscriptions->packages()->attach(Package::pluck('id'));

        $this->user     = $this->signIn();
        $this->business = $this->businessOf($this->user);
        $this->business->forceFill(['base_currency' => 'USD'])->save();
        $this->business->package()->associate(Package::where('key', 'premium')->sole())->save();

        $this->dhaka = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Dhaka', 'code' => 'DHK']);
        $this->karim = $this->business->contacts()->create(['name' => 'Karim Rahman', 'role' => 'customer', 'email' => 'karim@example.test', 'customer_payment_terms' => 7,
            'billing_line1' => '12 Gulshan Avenue', 'billing_city' => 'Dhaka', 'billing_country' => 'BD']);
        $item = fn (string $name, string $price) => $this->business->items()->create(['type' => 'service', 'usage' => 'sales', 'name' => $name, 'unit' => 'Each', 'sale_price' => $price]);

        $this->postJson('/api/v1/apps/subscriptions/activate')->assertOk();

        // Monthly in advance for a 12-month term, renewed by itself: support and seats, with priority support and a migration as add-ons.
        $this->plan = $this->postJson('/api/v1/subscriptions/plans', [
            'code' => 'GOLD', 'name' => 'Gold', 'currency' => 'USD', 'interval_count' => 1, 'interval_unit' => 'month', 'timing' => 'advance', 'status' => 'active',
            'term_periods' => 12, 'renewal' => 'automatic',
            'lines'  => [
                ['item_id' => $item('Support Hours', '50.00')->id, 'billing_model' => 'fixed', 'quantity' => '1', 'unit_price' => '50'],
                ['item_id' => $item('Cloud Seat', '10.00')->id, 'billing_model' => 'per_unit', 'quantity' => '5', 'unit_price' => '10'],
            ],
            'addons' => [
                ['item_id' => $item('Priority Support', '30.00')->id, 'billing_model' => 'fixed', 'quantity' => '1', 'unit_price' => '30'],
                ['item_id' => $item('Data Migration', '100.00')->id, 'billing_model' => 'one_time', 'charge_kind' => 'installation', 'quantity' => '1', 'unit_price' => '100'],
            ],
        ])->assertCreated()->json('data');

        $this->onDay('2027-01-01');
    }

    private function onDay(string $day): void
    {
        $this->travelTo(CarbonImmutable::parse("{$day} 10:00", app(BusinessCalendar::class)->timezone($this->business)));
    }

    /**
     * $contact - Karim - on Gold at Dhaka from 1 January with both add-ons and 10% off, at their own billing address, a
     * draft or active; its first period invoiced by the hourly run.
     */
    private function subscribed(string $status, ?Contact $contact = null): array
    {
        $subscription = $this->postJson(self::SUBSCRIPTIONS, [
            'contact_id' => ($contact ?? $this->karim)->id, 'customer_plan_id' => $this->plan['id'], 'plan_version' => 1, 'location_id' => $this->dhaka->id,
            'start_date' => '2027-01-01', 'anchor_date' => '2027-01-01', 'lines' => [['quantity' => null], ['quantity' => '5']],
            'addons' => [['index' => 0, 'quantity' => null], ['index' => 1, 'quantity' => null]],
            'discount_type' => 'percent', 'discount_value' => '10', 'customer_reference' => 'PO-7731', 'notes' => 'Call Karim before each renewal',
            'billing_address' => ['line1' => '44 Motijheel C/A', 'city' => 'Dhaka', 'country' => 'BD'],
            'invoice_method' => 'issue', 'status' => $status, 'agreed' => true,
        ])->assertCreated()->json('data');

        $this->app['auth']->forgetGuards();
        $this->artisan('customer-subscriptions:invoice')->assertSuccessful();
        Sanctum::actingAs($this->user);

        return $subscription;
    }

    /** One who may see subscriptions under $permissions. */
    private function member(array $permissions): User
    {
        $member = User::factory()->create();
        $this->business->members()->create(['user_id' => $member->id, 'status' => 'active', 'location_access' => WorkspaceMember::ALL_LOCATIONS,
            'role_id' => $this->business->roles()->create(['name' => 'Role '.$member->id, 'permissions' => Permissions::expand($permissions)])->id]);

        return $member;
    }

    /** $day as the invoice's template writes it. */
    private function day(string $day): string
    {
        return CarbonImmutable::parse($day)->format($this->business->fresh()->date_format ?: 'd M Y');
    }

    private function money(string $amount): string
    {
        return 'USD '.number_format((float) $amount, 2);
    }

    /** Subscription $id ended: cancelled today. */
    private function cancelled(int $id): void
    {
        CustomerSubscription::query()->whereKey($id)->update(['status' => CustomerSubscription::CANCELLED, 'ended_at' => now(), 'next_invoice_date' => null]);
    }

    /** The page of the last PDF asked of Gotenberg. */
    private function sentHtml(): string
    {
        /** @var Request $request */
        [$request] = Http::recorded()->last();

        return (string) collect($request->data())->firstWhere('filename', 'index.html')['contents'];
    }

    private function logged(string $description): void
    {
        $this->assertTrue(ActivityLog::query()->where('description', $description)->where('user_id', $this->user->id)->exists(), "Not logged: {$description}");
    }

    public function test_a_subscriptions_confirmation_shows_what_it_bills_and_when_once_it_has_begun(): void
    {
        $draft = $this->subscribed('draft');
        $this->getJson(self::SUBSCRIPTIONS."/{$draft['id']}/pdf")->assertStatus(409)
            ->assertJsonPath('message', 'Activate it first: a draft has nothing to confirm yet.');
        $this->assertCount(0, Http::recorded());

        $gold = $this->subscribed('active');
        $name = "Subscription-{$gold['number']}.pdf";
        $pdf  = $this->get(self::SUBSCRIPTIONS."/{$gold['id']}/pdf")->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition', "inline; filename={$name}");
        $this->assertSame('%PDF-1.7 fake', $pdf->getContent());

        // Its customer at its own address; where it stands, how and when it is billed, its term; each line and add-on; each period after its discount, and the migration once.
        $html = $this->sentHtml();
        foreach ([
            'Subscription Confirmation', $gold['number'], 'Karim Rahman', '44 Motijheel C/A',
            'Active', 'Gold', 'Monthly in advance', '7 days', $this->day('2027-01-01').' - '.$this->day('2027-01-31'), 'Next Invoice', $this->day('2027-02-01'),
            '12 months: '.$this->day('2027-01-01').' - '.$this->day('2027-12-31'), 'Renews on '.$this->day('2028-01-01'), 'Your Reference', 'PO-7731',
            'Support Hours', 'Cloud Seat', '5 × '.$this->money('10'), 'Add-ons', 'Priority Support', 'Data Migration', 'Installation fee', $this->money('100').' once',
            'Subtotal', $this->money(bcadd($gold['amount'], $gold['discount_amount'], 2)), 'Discount (10%)', '−'.$this->money($gold['discount_amount']),
            'Each Period, Before Tax', $this->money($gold['amount']), 'Once, Before Tax', 'Amounts are before tax. Each invoice adds the taxes that apply.',
        ] as $shown) {
            $this->assertStringContainsString($shown, $html);
        }
        // Never the business's own notes, nor the customer's other address.
        $this->assertStringNotContainsString('Call Karim before each renewal', $html);
        $this->assertStringNotContainsString('12 Gulshan Avenue', $html);

        $this->get(self::SUBSCRIPTIONS."/{$gold['id']}/pdf?download=1")->assertOk()->assertHeader('Content-Disposition', "attachment; filename={$name}");

        // Gotenberg down: said so.
        $this->gotenbergDown = true;
        $this->getJson(self::SUBSCRIPTIONS."/{$gold['id']}/pdf")->assertStatus(503);
        $this->gotenbergDown = false;

        // Ended: said across it, with its day - nothing more to bill, nor a next invoice.
        $this->cancelled($gold['id']);
        $this->get(self::SUBSCRIPTIONS."/{$gold['id']}/pdf")->assertOk();
        $html = $this->sentHtml();
        $this->assertStringContainsString('Cancelled', $html);
        $this->assertStringContainsString('Ended', $html);
        $this->assertStringNotContainsString('Next Invoice', $html);
        $this->assertStringNotContainsString('Amounts are before tax.', $html);

        // One who may not see subscriptions: none of it.
        Sanctum::actingAs($this->member(['sales.invoices.view']));
        $this->getJson(self::SUBSCRIPTIONS."/{$gold['id']}/pdf")->assertForbidden();
    }

    public function test_a_subscriptions_confirmation_is_e_mailed_to_its_customer_with_its_pdf_by_one_who_may_send_invoices(): void
    {
        $gold   = $this->subscribed('active');
        $number = $gold['number'];

        // Settings → Email keeps its words, as it keeps each kind's.
        $this->getJson('/api/v1/business-settings/email')->assertOk()
            ->assertJsonPath('data.templates.subscription.subject', 'Subscription {document_number} from {business_name}');

        $draft = $this->getJson(self::SUBSCRIPTIONS."/{$gold['id']}/email-draft")->assertOk()
            ->assertJsonPath('data.to', 'karim@example.test')
            ->assertJsonPath('data.subject', "Subscription {$number} from Main Business")
            ->assertJsonPath('data.reminder', false)
            ->json('data');
        $this->assertStringContainsString('Dear Karim Rahman,', $draft['body']);
        $this->assertStringContainsString("the confirmation of your subscription {$number}: what it bills and when.", $draft['body']);

        // The business's own words: its start, its next invoice, each period's amount, and - once sent - its customer's portal.
        $templates                         = $this->getJson('/api/v1/business-settings/email')->json('data.templates');
        $templates['subscription']['body'] = 'Hello {contact_name}: {amount} a period from {document_date}, next billed on {due_date}.{document_link}';
        $this->putJson('/api/v1/business-settings/email', ['sender_name' => null, 'reply_to' => null, 'language' => 'en', 'templates' => $templates])->assertOk();
        $words = "Hello Karim Rahman: {$this->money($gold['amount'])} a period from {$this->day('2027-01-01')}, next billed on {$this->day('2027-02-01')}.";
        $this->getJson(self::SUBSCRIPTIONS."/{$gold['id']}/email-draft")->assertOk()->assertJsonPath('data.body', $words);
        $this->postJson(self::SUBSCRIPTIONS."/{$gold['id']}/portal-link")->assertOk();
        $this->getJson(self::SUBSCRIPTIONS."/{$gold['id']}/email-draft")->assertOk()
            ->assertJsonPath('data.body', $words.rtrim((string) config('app.url'), '/').'/portal/'.CustomerPortalLink::sole()->token);

        $send = ['to' => 'karim@example.test', 'cc' => ['accounts@karim.test'], 'subject' => 'Your subscription {document_number}', 'body' => $draft['body']];
        $this->postJson(self::SUBSCRIPTIONS."/{$gold['id']}/email", $send)->assertOk()
            ->assertJsonPath('message', "Email on its way: subscription {$number}'s confirmation.")
            ->assertJsonPath('data.id', $gold['id'])
            ->assertJsonCount(1, 'data.emails')
            ->assertJsonPath('data.emails.0.to', 'karim@example.test')
            ->assertJsonPath('data.emails.0.cc', ['accounts@karim.test'])
            ->assertJsonPath('data.emails.0.subject', "Your subscription {$number}")
            ->assertJsonPath('data.emails.0.status', 'sent')
            ->assertJsonPath('data.emails.0.sent_by', trim("{$this->user->first_name} {$this->user->last_name}"));

        // Sent from the queue with its confirmation, made as it went.
        $email = DocumentEmail::sole();
        $this->assertSame([CustomerSubscription::class, $gold['id'], DocumentEmail::SENT], [$email->emailable_type, $email->emailable_id, $email->status]);
        Mail::assertSent(DocumentMail::class, fn (DocumentMail $mail) => $mail->hasTo('karim@example.test') && $mail->hasCc('accounts@karim.test')
            && $mail->hasSubject("Your subscription {$number}") && str_contains($mail->body, 'Dear Karim Rahman,')
            && [$mail->filename, $mail->pdf] === ["Subscription-{$number}.pdf", '%PDF-1.7 fake']);
        $this->assertStringContainsString("Subscription {$number}", $this->sentHtml());
        $this->logged("Emailed subscription {$number}'s confirmation to karim@example.test");
        $this->getJson(self::SUBSCRIPTIONS."/{$gold['id']}")->assertOk()->assertJsonPath('data.emails.0.id', $email->id);

        // Where it goes and what it says, checked; a draft has nothing to confirm.
        $this->postJson(self::SUBSCRIPTIONS."/{$gold['id']}/email", ['to' => 'not an address', 'cc' => array_map(fn (int $n) => "cc{$n}@karim.test", range(1, 6)), 'subject' => "Two\nlines", 'body' => ''])
            ->assertUnprocessable()->assertJsonValidationErrors(['to', 'cc', 'subject', 'body']);
        $draftOne = $this->subscribed('draft');
        $this->getJson(self::SUBSCRIPTIONS."/{$draftOne['id']}/email-draft")->assertStatus(409);
        $this->postJson(self::SUBSCRIPTIONS."/{$draftOne['id']}/email", $send)->assertStatus(409)
            ->assertJsonPath('message', 'Activate it first: a draft has nothing to confirm yet.');
        $this->assertSame(1, DocumentEmail::query()->count());

        // One who sees subscriptions but may not send invoices: its PDF, not its e-mail.
        Sanctum::actingAs($this->member(['subscriptions.subscriptions.view']));
        $this->get(self::SUBSCRIPTIONS."/{$gold['id']}/pdf")->assertOk();
        $this->getJson(self::SUBSCRIPTIONS."/{$gold['id']}/email-draft")->assertForbidden();
        $this->postJson(self::SUBSCRIPTIONS."/{$gold['id']}/email", $send)->assertForbidden();
        $this->assertSame(1, DocumentEmail::query()->count());
    }

    public function test_a_customer_saves_their_subscriptions_confirmations_from_their_portal_and_no_one_elses(): void
    {
        $gold  = $this->subscribed('active');
        $draft = $this->subscribed('draft');
        $rahim = $this->business->contacts()->create(['name' => 'Rahim Uddin', 'role' => 'customer', 'email' => 'rahim@example.test', 'customer_payment_terms' => 7]);
        $his   = $this->subscribed('active', $rahim);

        $this->postJson(self::SUBSCRIPTIONS."/{$gold['id']}/portal-link")->assertOk();
        $token = CustomerPortalLink::sole()->token;
        $path  = "/portal/{$token}/subscriptions/{$gold['id']}/pdf";

        $this->get("/portal/{$token}")->assertOk()->assertSee($path, false)->assertSeeText('Confirmation (PDF)');

        $this->get($path)->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Content-Disposition', "attachment; filename=Subscription-{$gold['number']}.pdf")
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $html = $this->sentHtml();
        $this->assertStringContainsString('Subscription Confirmation', $html);
        $this->assertStringContainsString('44 Motijheel C/A', $html);

        // Not theirs, not begun, or none: as a link that no longer works.
        foreach ([$draft['id'], $his['id'], 999999] as $id) {
            $this->get("/portal/{$token}/subscriptions/{$id}/pdf")->assertStatus(410);
        }

        // Ended, it still opens - saying so; the link revoked, nothing does.
        $this->cancelled($gold['id']);
        $this->get($path)->assertOk();
        $this->assertStringContainsString('Cancelled', $this->sentHtml());
        $this->deleteJson(self::SUBSCRIPTIONS."/{$gold['id']}/portal-link")->assertOk();
        $this->get($path)->assertStatus(410);
    }
}
