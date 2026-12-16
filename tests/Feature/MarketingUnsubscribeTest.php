<?php

namespace Tests\Feature;

use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
use App\Models\User\Contact;
use App\Models\User\CrmOption;
use App\Models\User\MarketingConsent;
use App\Models\User\MarketingSuppression;
use App\Models\User\MarketingUnsubscribeLink;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Services\Api\Marketing\MarketingUnsubscribeLinks;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 21 Phase A2b: the unsubscribe link in each marketing e-mail - its
 * page asking first, then the address on the suppression list as
 * Unsubscribed and every consent given by e-mail standing for a contact with
 * it withdrawn (section 21.6: "Opt-out is applied immediately") - Marketing
 * on or off.
 */
class MarketingUnsubscribeTest extends TestCase
{
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private User $user;

    private Workspace $business;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->offerSalesLite();
        Application::create(['app_key' => 'marketing', 'name' => 'Marketing', 'family_key' => 'marketing', 'edition' => 'full', 'category_id' => Application::sole()->category_id, 'sort_order' => 60, 'is_active' => true, 'status' => 'available'])
            ->packages()->attach(Package::pluck('id'));

        $this->travelTo(Carbon::parse('2026-11-20 06:00:00', 'UTC'));
        $this->user     = $this->signIn();
        $this->business = $this->businessOf($this->user);
        $this->business->businessSetting()->create([
            'user_id' => $this->user->id, 'business_name' => 'Main Business', 'language' => 'en', 'country' => 'BD', 'state' => 'Dhaka',
            'city'    => 'Dhaka', 'zip_code' => '1207', 'address_line_1' => 'Road 1', 'timezone' => 'Asia/Dhaka', 'stock_accounting_method' => 'fifo',
        ]);
        $this->postJson('/api/v1/apps/marketing/activate')->assertOk();
        $this->getJson('/api/v1/business-settings/marketing/purposes')->assertOk();
    }

    private function contact(string $name, array $details = []): int
    {
        return Contact::query()->create(['workspace_id' => $this->business->id, 'contact_type' => 'individual', 'role' => 'customer', 'name' => $name, 'is_active' => true, ...$details])->id;
    }

    private function given(int $contact, string $channel, string $purpose = 'Newsletters'): void
    {
        $id = CrmOption::query()->where('workspace_id', $this->business->id)->where('kind', 'consent_purpose')->where('name', $purpose)->value('id');
        $this->postJson("/api/v1/marketing/contacts/{$contact}/consents", ['purpose_id' => $id, 'channel' => $channel, 'status' => 'given', 'source' => 'web_form'])->assertCreated();
    }

    /** Contact $id's status on each channel, as their card shows it: [channel => status]. */
    private function statuses(int $id): array
    {
        return collect($this->getJson("/api/v1/marketing/contacts/{$id}/consents")->assertOk()->json('data.statuses'))->pluck('status', 'channel')->all();
    }

    /** A link for an e-mail to $address, as the cart recovery e-mail makes it: its path. */
    private function link(string $address, ?int $contact): string
    {
        $url = app(MarketingUnsubscribeLinks::class)->make($this->business, $address, $contact, 'Main Business', 'cart_recovery');
        $this->assertMatchesRegularExpression('~^'.preg_quote(rtrim((string) config('app.url'), '/'), '~').'/email/unsubscribe/[A-Za-z0-9]{48}$~', $url);

        return (string) parse_url($url, PHP_URL_PATH);
    }

    /** The consents of contact $id on $channel: [purpose => status]. */
    private function answers(int $id, string $channel): array
    {
        return MarketingConsent::query()->where('contact_id', $id)->where('channel', $channel)->with('purpose')->get()->mapWithKeys(fn (MarketingConsent $consent) => [$consent->purpose->name => $consent->status])->sortKeys()->all();
    }

    public function test_the_link_asks_first_then_unsubscribes_the_address_and_withdraws_its_consent(): void
    {
        $karim = $this->contact('Karim Rahman', ['email' => ' Karim@Example.test']);
        $again = $this->contact('K. Rahman', ['email' => 'karim@example.test']);
        $nadia = $this->contact('Nadia Islam', ['email' => 'nadia@example.test']);
        $this->given($karim, 'email');
        $this->given($karim, 'email', 'Promotions and Offers');
        $this->given($karim, 'sms');
        $this->given($again, 'email');
        $this->given($nadia, 'email');
        $path = $this->link('Karim@Example.test', $karim);

        // Opened - by them, or a mail scanner: it asks, and changes nothing.
        $this->get($path)->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow')->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertSee("Unsubscribe from Main Business's e-mails?", false)->assertSee('k••••@example.test')->assertDontSee('karim@example.test')
            ->assertSee('action="'.$path.'"', false);
        $this->assertSame(0, MarketingSuppression::query()->count());
        $this->assertSame('subscribed', $this->statuses($karim)['email']);

        // Asked: on the list, and every consent given by e-mail for that address withdrawn - SMS's and others' kept.
        $this->post($path)->assertOk()->assertSee('You are unsubscribed')->assertSee('gets no more news and offers by e-mail from Main Business.');
        $entry = MarketingSuppression::query()->sole();
        $this->assertSame(['email', 'karim@example.test', $karim, 'unsubscribed', null, 'Unsubscribed through the link in the cart recovery e-mail from Main Business'], [$entry->channel, $entry->address, $entry->contact_id, $entry->reason, $entry->added_by, $entry->note]);
        $this->assertSame(['Newsletters' => 'withdrawn', 'Promotions and Offers' => 'withdrawn'], $this->answers($karim, 'email'));
        $this->assertSame(['Newsletters' => 'given'], $this->answers($karim, 'sms'));
        $this->assertSame(['Newsletters' => 'withdrawn'], $this->answers($again, 'email'));
        $this->assertSame(['Newsletters' => 'given'], $this->answers($nadia, 'email'));
        $withdrawn = MarketingConsent::query()->where('contact_id', $karim)->where('channel', 'email')->first();
        $this->assertSame([null, 'Unsubscribed through the link in the cart recovery e-mail from Main Business'], [$withdrawn->withdrawn_by, $withdrawn->withdrawal_note]);
        $this->assertSame(['email' => 'unsubscribed', 'sms' => 'subscribed'], array_intersect_key($this->statuses($karim), ['email' => 1, 'sms' => 1]));
        $this->assertTrue(ActivityLog::query()->where('description', 'karim@example.test unsubscribed from marketing by e-mail through the link in the cart recovery e-mail from Main Business: added to the suppression list')->exists());
        $this->assertTrue(ActivityLog::query()->where('description', 'Recorded marketing consent withdrawn for Promotions and Offers, Newsletters by e-mail: Karim Rahman unsubscribed through the link in the cart recovery e-mail from Main Business')->exists());
        $this->assertNotNull(MarketingUnsubscribeLink::query()->sole()->used_at);

        // Again: done already, nothing added; opened, it says so.
        $this->post($path)->assertOk()->assertSee('You were unsubscribed already');
        $this->get($path)->assertOk()->assertSee('You are unsubscribed')->assertDontSee('<form', false);
        $this->assertSame(1, MarketingSuppression::query()->count());

        // A token never made: the page saying so; one of another shape is no page at all.
        $this->get('/email/unsubscribe/'.str_repeat('a', 48))->assertStatus(410)->assertSee('This page is no longer available');
        $this->post('/email/unsubscribe/'.str_repeat('a', 48))->assertStatus(410);
        $this->get('/email/unsubscribe/short')->assertNotFound();
    }

    public function test_marketing_off_an_address_suppressed_already_and_a_merged_contact(): void
    {
        $karim = $this->contact('Karim Rahman', ['email' => 'karim@example.test']);
        $kept  = $this->contact('Karim R.', ['email' => 'karim.r@example.test']);
        $this->given($karim, 'email');
        $this->given($kept, 'email');
        $path = $this->link('karim@example.test', $karim);
        $this->postJson('/api/v1/business-settings/marketing/suppressions', ['channel' => 'email', 'address' => 'karim@example.test', 'reason' => 'complaint'])->assertCreated();

        // Merged into Karim R.: the link is his now.
        $this->postJson("/api/v1/contacts/{$kept}/merge", ['merged_id' => $karim])->assertOk();
        $this->postJson('/api/v1/apps/marketing/deactivate')->assertOk();

        // On the list already for a complaint: it says they are unsubscribed, and adds nothing - but their consent is withdrawn.
        $this->get($path)->assertOk()->assertSee('You are unsubscribed');
        $this->post($path)->assertOk()->assertSee('You are unsubscribed');
        $this->assertSame(['complaint'], MarketingSuppression::query()->pluck('reason')->all());
        $this->assertSame(['Newsletters' => 'withdrawn'], $this->answers($kept, 'email'));
        $this->assertTrue(ActivityLog::query()->where('description', 'like', 'Recorded marketing consent withdrawn for Newsletters by e-mail: Karim R. unsubscribed through the link%')->exists());
    }
}
