<?php

namespace Tests\Feature;

use App\Jobs\SendFeedbackRequest;
use App\Mail\MarketingCampaignMail;
use App\Models\Admin\Currency;
use App\Models\Shared\ActivityLog;
use App\Models\User\Contact;
use App\Models\User\FeedbackRequest;
use App\Models\User\Item;
use App\Models\User\MarketingConsent;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\FeedbackRequestRepository;
use App\Services\Api\Marketing\FeedbackDelivery;
use App\Support\FeatureCatalog;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\AsksForFeedback;
use Tests\Concerns\HoldsFeaturesBack;
use Tests\Concerns\MakesSalesDocuments;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 21 Phase I1a: customers asked for feedback (21.29) - with a template,
 * about an invoice, an item or the business - by an e-mail with a link; only
 * those who may be e-mailed, as they are asked and as it goes; once while a
 * request is open; sent again, cancelled, and seen at a member's locations.
 */
class MarketingFeedbackRequestsTest extends TestCase
{
    use AsksForFeedback;
    use HoldsFeaturesBack;
    use MakesSalesDocuments;
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private User $user;

    private Workspace $business;

    private Item $mug;

    private Item $repair;

    private int $karim;

    private int $template;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->seed(RoleSeeder::class);
        Currency::firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'symbol' => '$', 'is_default' => true, 'is_active' => true]);
        $this->offerSalesLite();
        $this->travelTo('2026-12-22 06:00:00');
        $this->user     = $this->signIn(User::factory()->create(['first_name' => 'Nadia', 'last_name' => 'Karim']));
        $this->business = $this->businessOf($this->user);
        $this->business->forceFill(['base_currency' => 'USD'])->save();
        $this->setUpSales();
        $this->turnMarketingOn();
        $this->mug      = $this->business->items()->create(['type' => 'physical', 'usage' => 'both', 'name' => 'Ceramic Mug', 'unit' => 'Piece', 'sale_price' => '8.00']);
        $this->repair   = $this->business->items()->create(['type' => 'service', 'usage' => 'both', 'name' => 'Mug Repair', 'unit' => 'Hour', 'sale_price' => '20.00']);
        $this->karim    = $this->person('Karim Rahman');
        $this->template = $this->template();
    }

    /** An invoice to $contact for a mug and its repair, issued. */
    private function sold(int $contact, array $fields = []): int
    {
        return $this->issuedInvoice(['contact_id' => $contact, 'document_date' => '2026-12-20', 'lines' => [
            ['item_id' => $this->mug->id, 'name' => 'Ceramic Mug', 'quantity' => '1', 'unit_price' => '8.00'],
            ['item_id' => $this->repair->id, 'name' => 'Mug Repair', 'quantity' => '1', 'unit_price' => '20.00'],
        ], ...$fields]);
    }

    private function said(int $contact, string $status, array $fields = []): void
    {
        $this->postJson("/api/v1/marketing/contacts/{$contact}/consents", ['purpose_id' => $this->purpose(), 'channel' => 'email', 'status' => $status, 'source' => 'web_form', ...$fields])->assertCreated();
    }

    /** Why $contact is not to be asked, as the first template's offer says it. */
    private function refused(int $contact): ?string
    {
        return $this->getJson("/api/v1/marketing/contacts/{$contact}/feedback-options")->assertOk()->json('data.templates.0.refused');
    }

    public function test_a_customer_is_asked_about_what_they_bought_and_gets_a_link(): void
    {
        $invoice = $this->sold($this->karim);
        $sale    = ['about' => 'sale', 'subject_type' => 'invoice', 'subject_id' => $invoice];

        // What they can be asked with, and about: the kinds they have, nothing else.
        $this->getJson("/api/v1/marketing/contacts/{$this->karim}/feedback-options")->assertOk()
            ->assertJsonPath('data.contact', ['id' => $this->karim, 'name' => 'Karim Rahman', 'email' => 'karim@example.test'])
            ->assertJsonPath('data.templates', [['id' => $this->template, 'name' => 'After a Sale', 'refused' => null]])
            ->assertJsonPath('data.subjects', [
                'sale'    => [['type' => 'invoice', 'id' => $invoice, 'label' => 'Invoice INV-00001 of 20 Dec 2026']],
                'product' => [['type' => 'item', 'id' => $this->mug->id, 'label' => 'Ceramic Mug']],
                'service' => [['type' => 'item', 'id' => $this->repair->id, 'label' => 'Mug Repair']],
            ]);
        $this->assertSame('{}', json_encode($this->getJson('/api/v1/marketing/contacts/'.$this->person('Rina Akter').'/feedback-options')->assertOk()->getData()->data->subjects));

        $this->ask($this->template, $this->karim, $sale)->assertCreated()
            ->assertJsonPath('message', 'The request to Karim Rahman is on its way.')
            ->assertJsonPath('data.status', 'queued')->assertJsonPath('data.subject', 'Invoice INV-00001 of 20 Dec 2026')->assertJsonPath('data.can_send_again', false)->assertJsonPath('data.can_cancel', true)
            ->assertJsonMissingPath('data.token_hash');
        $this->assertTrue(ActivityLog::query()->where('description', 'Asked Karim Rahman for feedback on invoice INV-00001 of 20 Dec 2026')->exists());

        // The e-mail: the template's words, what it is about, the link and its last day, and a way to unsubscribe.
        $mail = $this->lastMail();
        $this->assertTrue($mail->hasTo('karim@example.test'));
        $this->assertSame('How did we do, Karim?', $mail->mailSubject);
        $this->assertSame('Rahman Shop', $mail->senderName);
        $this->assertMatchesRegularExpression('~/email/unsubscribe/[A-Za-z0-9]{48}$~', (string) $mail->unsubscribe);
        foreach (['Hello Karim,', "Thank you for invoice INV-00001 of 20 Dec 2026.<br />\nWould you tell Rahman Shop how it went?", 'Give Feedback', 'The link works until 21 Jan 2027, for one answer.', 'You get this e-mail because you are a customer of Rahman Shop.', 'Road 1'] as $words) {
            $this->assertStringContainsString($words, $mail->htmlBody);
        }

        // Sent, its link kept only as a hash, working to the end of its last day here.
        $request = FeedbackRequest::query()->sole();
        $this->assertSame(['sent', 1, '2027-01-21 17:59:59'], [$request->status, $request->sends, $request->expires_at->toDateTimeString()]);
        $this->assertSame(hash('sha256', basename($this->link())), $request->token_hash);
        $this->getJson(self::REQUESTS)->assertOk()->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.status', 'sent')->assertJsonPath('data.0.contact.name', 'Karim Rahman')->assertJsonPath('data.0.address', 'karim@example.test')
            ->assertJsonPath('data.0.template', 'After a Sale')->assertJsonPath('data.0.asked_by', $this->user->name)->assertJsonPath('data.0.can_send_again', true);

        // Not asked about it again while they can answer, whatever the template - but about the mug, or the business, they are.
        $other = $this->template(['name' => 'Second', 'allow_anonymous' => false]);
        $this->ask($other, $this->karim, $sale)->assertStatus(409)->assertJsonPath('message', 'Karim Rahman was asked about it already, and can still answer. Send that request again, or cancel it first.');
        $this->ask($other, $this->karim, ['about' => 'product', 'subject_type' => 'item', 'subject_id' => $this->mug->id])->assertCreated()->assertJsonPath('data.subject', 'Ceramic Mug');
        $this->assertStringContainsString('Thank you for Ceramic Mug.', $this->lastMail()->htmlBody);
        $this->ask($other, $this->karim)->assertCreated()->assertJsonPath('data.subject', null)->assertJsonPath('data.about', 'business');
        $this->assertStringContainsString('Thank you for Rahman Shop.', $this->lastMail()->htmlBody);
        $this->ask($this->template, $this->karim)->assertStatus(409);
        Mail::assertSentCount(3);
    }

    public function test_only_what_is_theirs_and_can_be_asked_is_asked(): void
    {
        $rina  = $this->person('Rina Akter');
        $theirs = $this->sold($rina);
        $draft = $this->draft('invoices', ['contact_id' => $this->karim, 'document_date' => '2026-12-20']);

        foreach ([
            [['about' => 'sale', 'subject_type' => 'invoice', 'subject_id' => $theirs], 'Choose which sale it is about.'],
            [['about' => 'sale', 'subject_type' => 'invoice', 'subject_id' => $draft], 'Choose which sale it is about.'],
            [['about' => 'sale'], 'Choose which sale it is about.'],
            // A mug is a product, not a service, and neither is a sale.
            [['about' => 'service', 'subject_type' => 'item', 'subject_id' => $this->mug->id], 'Choose which service it is about.'],
            [['about' => 'product', 'subject_type' => 'invoice', 'subject_id' => $theirs], 'Choose which product it is about.'],
            // An app that is off has nothing to ask about.
            [['about' => 'subscription', 'subject_type' => 'subscription', 'subject_id' => 1], 'Choose which subscription it is about.'],
            [['about' => 'delivery', 'subject_type' => 'shipment', 'subject_id' => 1], 'Choose which delivery it is about.'],
        ] as [$about, $why]) {
            $this->ask($this->template, $this->karim, $about)->assertUnprocessable()->assertJsonPath('errors.subject_id.0', $why);
        }

        $this->postJson(self::REQUESTS, [])->assertUnprocessable()->assertJsonValidationErrors(['template_id' => 'Choose a feedback template.', 'contact_id' => 'Choose who to ask.', 'about' => 'Choose what it is about.']);
        $this->ask($this->template, $this->karim, ['about' => 'support_case'])->assertUnprocessable()->assertJsonValidationErrors(['about']);

        // Of this business alone, with a template that is on.
        $elsewhere = $this->businessOf(User::factory()->create())->contacts()->create(['name' => 'Omar Faruk', 'role' => 'customer', 'email' => 'omar@example.test'])->id;
        $this->ask($this->template, $elsewhere)->assertUnprocessable()->assertJsonPath('errors.contact_id.0', 'Choose one of your contacts.');
        $this->getJson("/api/v1/marketing/contacts/{$elsewhere}/feedback-options")->assertNotFound();
        $off = $this->template(['name' => 'Off', 'is_active' => false]);
        $this->ask($off, $this->karim)->assertUnprocessable()->assertJsonPath('errors.template_id.0', 'Choose one of your feedback templates that is on.');
        $this->ask(999, $this->karim)->assertUnprocessable()->assertJsonValidationErrors(['template_id']);
        Mail::assertNothingSent();
        $this->assertSame(0, FeedbackRequest::query()->count());

        // Marketing off: nothing is asked, and what was is still read.
        $this->postJson('/api/v1/apps/marketing/deactivate')->assertOk();
        $this->ask($this->template, $this->karim)->assertForbidden();
        $this->getJson(self::REQUESTS)->assertOk();
    }

    public function test_what_they_said_about_e_mails_is_kept_to_as_they_are_asked(): void
    {
        // Nobody without an address, deactivated, on the suppression list, or who said no.
        $this->assertSame('Sumi Das has no e-mail address.', $this->refused($sumi = $this->person('Sumi Das', ['email' => null])));
        $this->ask($this->template, $sumi)->assertUnprocessable()->assertJsonPath('errors.contact_id.0', 'Sumi Das has no e-mail address.');
        $this->assertSame('Omar Faruk is deactivated.', $this->refused($this->person('Omar Faruk', ['is_active' => false])));

        $rina = $this->person('Rina Akter');
        $this->postJson('/api/v1/business-settings/marketing/suppressions', ['channel' => 'email', 'address' => 'RINA@example.test', 'reason' => 'complaint'])->assertCreated();
        $this->assertSame('Rina Akter is on the suppression list for e-mail.', $this->refused($rina));

        // Karim has not said: asked, unless the template asks only those who agreed.
        $this->assertNull($this->refused($this->karim));
        $this->putJson(self::TEMPLATES."/{$this->template}", $this->templateFields(['agreed_only' => true]))->assertOk();
        $this->assertSame('Karim Rahman has not agreed to Feedback and Surveys by e-mail, which this template asks for.', $this->refused($this->karim));
        $this->said($this->karim, 'given', ['expires_on' => '2026-12-31']);
        $this->assertNull($this->refused($this->karim));

        // Said for this purpose alone, until the day it ends; one still to confirm it is not asked, nor one who took it back.
        $consent = MarketingConsent::query()->where('contact_id', $this->karim)->sole();
        $this->travelTo('2027-01-02 06:00:00');
        $this->assertSame("Karim Rahman's consent to Feedback and Surveys by e-mail has expired.", $this->refused($this->karim));
        $this->putJson(self::TEMPLATES."/{$this->template}", $this->templateFields())->assertOk();
        $this->assertNull($this->refused($this->karim));
        $consent->forceFill(['status' => 'pending'])->save();
        $this->assertSame('Karim Rahman has not confirmed Feedback and Surveys by e-mail yet.', $this->refused($this->karim));
        $consent->forceFill(['status' => 'given', 'expires_on' => null])->save();
        $this->postJson("/api/v1/marketing/contacts/{$this->karim}/consents/{$consent->id}/withdraw", ['reason' => 'Asked us to'])->assertOk();
        $this->assertSame('Karim Rahman withdrew their consent to Feedback and Surveys by e-mail.', $this->refused($this->karim));
        $mina = $this->person('Mina Khan');
        $this->said($mina, 'refused');
        $this->assertSame('Mina Khan said no to Feedback and Surveys by e-mail.', $this->refused($mina));
        $this->ask($this->template, $mina)->assertUnprocessable();
        Mail::assertNothingSent();
    }

    public function test_it_is_looked_at_again_as_the_e_mail_goes(): void
    {
        Queue::fake();
        $deliver = fn (int $id) => app(FeedbackDelivery::class)->deliver($id);
        $status  = fn (int $id) => $this->getJson(self::REQUESTS)->json('data.'.collect($this->getJson(self::REQUESTS)->json('data'))->search(fn (array $row) => $row['id'] === $id));

        $first = $this->ask($this->template, $this->karim)->assertCreated()->json('data.id');
        Queue::assertPushed(SendFeedbackRequest::class, fn (SendFeedbackRequest $job) => $job->requestId === $first);

        // Unsubscribed since: not sent, saying why; taken off the list, sent.
        $this->postJson('/api/v1/business-settings/marketing/suppressions', ['channel' => 'email', 'address' => 'karim@example.test', 'reason' => 'complaint'])->assertCreated();
        $deliver($first);
        Mail::assertNothingSent();
        $this->assertSame(['not_sent', 'Karim Rahman is on the suppression list for e-mail.', true, false], [$status($first)['status'], $status($first)['reason'], $status($first)['can_send_again'], $status($first)['can_cancel']]);
        $this->postJson(self::REQUESTS."/{$first}/send-again")->assertStatus(409)->assertJsonPath('message', 'Karim Rahman is on the suppression list for e-mail.');
        $entry = $this->getJson('/api/v1/business-settings/marketing/suppressions')->json('data.0.id');
        $this->postJson("/api/v1/business-settings/marketing/suppressions/{$entry}/remove", ['reason' => 'Asked us to write again'])->assertOk();
        $this->postJson(self::REQUESTS."/{$first}/send-again")->assertOk()->assertJsonPath('message', 'The request to Karim Rahman is on its way again.')->assertJsonPath('data.reason', null);
        $this->postJson(self::REQUESTS."/{$first}/send-again")->assertStatus(409)->assertJsonPath('message', 'It is on its way.');
        $deliver($first);
        // It never went before, so it is no reminder.
        $this->assertSame('How did we do, Karim?', $this->lastMail()->mailSubject);
        $this->assertSame('sent', $status($first)['status']);
        // The queue's job run twice sends it once.
        $deliver($first);
        Mail::assertSentCount(1);

        // A reminder that does not go leaves it sent, its first e-mail's link working, and says why.
        $link = $this->link();
        $this->travel(2)->days();
        $this->postJson(self::REQUESTS."/{$first}/send-again")->assertOk();
        (new SendFeedbackRequest($first))->failed(null);
        $this->assertSame(['sent', 'Its reminder was not sent: The mail service did not take it.', 1, true], [$status($first)['status'], $status($first)['reason'], $status($first)['sends'], $status($first)['can_send_again']]);
        $this->get($link)->assertOk()->assertSee('How would you rate it?');

        // Cancelled in the second its e-mail goes, it stays cancelled - counted as sent.
        $this->postJson(self::REQUESTS."/{$first}/send-again")->assertOk();
        $going = app(FeedbackRequestRepository::class)->findToSend($first);
        $this->postJson(self::REQUESTS."/{$first}/cancel")->assertOk();
        app(FeedbackRequestRepository::class)->markSent($going);
        $this->assertSame(['cancelled', 2], [$status($first)['status'], $status($first)['sends']]);
        $this->get($link)->assertStatus(410);

        // Cancelled, or Marketing turned off, before it goes: not sent; the mail service failing for good, said.
        $rina = $this->ask($this->template, $this->person('Rina Akter'))->json('data.id');
        $this->postJson(self::REQUESTS."/{$rina}/cancel")->assertOk()->assertJsonPath('message', 'Request cancelled.')->assertJsonPath('data.status', 'cancelled');
        $deliver($rina);
        $tina = $this->ask($this->template, $this->person('Tina Das'))->json('data.id');
        (new SendFeedbackRequest($tina))->failed(null);
        $this->assertSame(['not_sent', 'The mail service did not take it.'], [$status($tina)['status'], $status($tina)['reason']]);
        $mina = $this->ask($this->template, $this->person('Mina Khan'))->json('data.id');
        $this->postJson('/api/v1/apps/marketing/deactivate')->assertOk();
        $deliver($mina);
        $this->assertSame('Marketing was turned off before it went.', $status($mina)['reason']);
        $deliver(999);
        Mail::assertSentCount(1);
    }

    public function test_held_back_by_izsuite_none_goes_out_and_one_sent_already_is_still_answered(): void
    {
        $this->ask($this->template, $this->karim)->assertCreated();
        $link = $this->link();
        Queue::fake();
        $rina = $this->ask($this->template, $this->person('Rina Akter'))->assertCreated()->json('data.id');

        $this->holdBack(FeatureCatalog::FEEDBACK);
        app(FeedbackDelivery::class)->deliver($rina);
        Mail::assertSentCount(1);
        $this->ask($this->template, $this->person('Mina Khan'))->assertForbidden()->assertJsonPath('message', FeatureCatalog::CLOSED);
        foreach ([self::REQUESTS, self::TEMPLATES, "/api/v1/marketing/contacts/{$this->karim}/feedback-options"] as $page) {
            $this->getJson($page)->assertForbidden()->assertJsonPath('message', FeatureCatalog::CLOSED);
        }
        $this->get($link)->assertOk()->assertSee('How would you rate it?');

        // On again: the one that did not go says why, and is sent.
        $this->giveBack(FeatureCatalog::FEEDBACK);
        $waiting = collect($this->getJson(self::REQUESTS)->assertOk()->json('data'))->firstWhere('id', $rina);
        $this->assertSame(['not_sent', 'Feedback was not available for your business when it was to go.', true], [$waiting['status'], $waiting['reason'], $waiting['can_send_again']]);
        $this->postJson(self::REQUESTS."/{$rina}/send-again")->assertOk();
        app(FeedbackDelivery::class)->deliver($rina);
        Mail::assertSentCount(2);
    }

    public function test_a_request_is_sent_again_a_day_later_three_times_at_most_or_cancelled(): void
    {
        $id   = $this->ask($this->template, $this->karim)->assertCreated()->json('data.id');
        $link = $this->link();

        $this->postJson(self::REQUESTS."/{$id}/send-again")->assertStatus(409)->assertJsonPath('message', 'It went less than a day ago: send it again tomorrow.');
        $this->travelTo('2026-12-23 07:00:00');
        $this->postJson(self::REQUESTS."/{$id}/send-again")->assertOk();
        // A reminder, with the same link, its days starting again.
        $this->assertSame('Reminder: How did we do, Karim?', $this->lastMail()->mailSubject);
        $this->assertSame($link, $this->link());
        $this->assertStringContainsString('until 22 Jan 2027', $this->lastMail()->htmlBody);
        $this->assertTrue(ActivityLog::query()->where('description', 'Asked Karim Rahman again for feedback on the business')->exists());

        // Its days over, it reads Expired and takes no answer - and can still be sent once more; then no more.
        $this->travelTo('2027-02-01 06:00:00');
        $this->getJson(self::REQUESTS)->assertJsonPath('data.0.status', 'expired')->assertJsonPath('data.0.can_cancel', false)->assertJsonPath('data.0.can_send_again', true);
        $this->getJson(self::REQUESTS.'?status=expired')->assertJsonPath('pagination.total', 1);
        $this->getJson(self::REQUESTS.'?status=sent')->assertJsonPath('pagination.total', 0);
        $this->get($link)->assertStatus(410);
        $this->postJson(self::REQUESTS."/{$id}/cancel")->assertStatus(409)->assertJsonPath('message', 'Its days are over: it takes no answer.');
        // With its template off, not; nor once they were asked anew about the same thing.
        $this->putJson(self::TEMPLATES."/{$this->template}", $this->templateFields(['is_active' => false]))->assertOk();
        $this->postJson(self::REQUESTS."/{$id}/send-again")->assertStatus(409)->assertJsonPath('message', 'Its template is turned off.');
        $this->putJson(self::TEMPLATES."/{$this->template}", $this->templateFields())->assertOk();
        $anew = $this->ask($this->template, $this->karim)->assertCreated()->json('data.id');
        $this->postJson(self::REQUESTS."/{$id}/send-again")->assertStatus(409)->assertJsonPath('message', 'Karim Rahman was asked about it already, and can still answer. Send that request again, or cancel it first.');
        $this->postJson(self::REQUESTS."/{$anew}/cancel")->assertOk();
        $this->postJson(self::REQUESTS."/{$anew}/cancel")->assertStatus(409)->assertJsonPath('message', 'It is cancelled already.');
        $this->postJson(self::REQUESTS."/{$anew}/send-again")->assertStatus(409)->assertJsonPath('message', 'It was cancelled: ask them anew.');
        $this->postJson(self::REQUESTS."/{$id}/send-again")->assertOk();
        $this->get($link)->assertOk();
        $this->travelTo('2027-02-03 06:00:00');
        $this->getJson(self::REQUESTS.'?status=sent')->assertJsonPath('data.0.sends', 3)->assertJsonPath('data.0.can_send_again', false);
        $this->postJson(self::REQUESTS."/{$id}/send-again")->assertStatus(409)->assertJsonPath('message', 'It went 3 times already.');

        // Cancelled, its link works no more.
        $this->postJson(self::REQUESTS."/{$id}/cancel")->assertOk();
        $this->get($link)->assertStatus(410);
        $this->assertTrue(ActivityLog::query()->where('description', 'Cancelled the request to Karim Rahman for feedback on the business')->exists());
    }

    public function test_a_member_asks_and_sees_at_their_locations_alone(): void
    {
        $dhaka   = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Dhaka', 'code' => 'DHK'])->id;
        $khulna  = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Khulna', 'code' => 'KHL'])->id;
        $here    = $this->sold($this->karim, ['location_id' => $dhaka]);
        $there   = $this->sold($this->karim, ['location_id' => $khulna]);
        $asked   = $this->ask($this->template, $this->karim, ['about' => 'sale', 'subject_type' => 'invoice', 'subject_id' => $there])->assertCreated()->json('data.id');
        $general = $this->ask($this->template, $this->karim)->assertCreated()->json('data.id');

        $sam = $this->member(['marketing.feedback.ask', 'sales.invoices.view', 'items.view'], [$dhaka]);
        Sanctum::actingAs($sam);
        $offer = $this->getJson("/api/v1/marketing/contacts/{$this->karim}/feedback-options")->assertOk();
        $this->assertSame([$here], array_column($offer->json('data.subjects.sale'), 'id'));
        $this->ask($this->template, $this->karim, ['about' => 'sale', 'subject_type' => 'invoice', 'subject_id' => $there])->assertUnprocessable();
        // Those asked elsewhere, or about the business as a whole, are not theirs to see or change.
        $this->getJson(self::REQUESTS)->assertOk()->assertJsonPath('pagination.total', 0);
        $this->postJson(self::REQUESTS."/{$asked}/cancel")->assertForbidden();
        $this->postJson(self::REQUESTS."/{$general}/cancel")->assertForbidden();
        // Their own, about an item - at no location - is at theirs.
        $own = $this->ask($this->template, $this->karim, ['about' => 'product', 'subject_type' => 'item', 'subject_id' => $this->mug->id])->assertCreated()->json('data.id');
        $this->assertSame($dhaka, FeedbackRequest::query()->findOrFail($own)->location_id);
        $this->getJson(self::REQUESTS)->assertJsonPath('pagination.total', 1);

        // Without Sales or Items they ask about the business alone; without Ask for Feedback, only see.
        Sanctum::actingAs($this->member(['marketing.feedback.ask']));
        $this->assertSame([], $this->getJson("/api/v1/marketing/contacts/{$this->karim}/feedback-options")->assertOk()->json('data.subjects'));
        Sanctum::actingAs($this->member(['marketing.feedback.view']));
        $this->getJson(self::REQUESTS)->assertOk()->assertJsonPath('pagination.total', 3);
        $this->getJson("/api/v1/marketing/contacts/{$this->karim}/feedback-options")->assertForbidden();
        $this->ask($this->template, $this->karim)->assertForbidden();
        Sanctum::actingAs($this->member(['marketing.marketing.view']));
        $this->getJson(self::REQUESTS)->assertForbidden();

        // Narrowed by contact, what it is about, template and words.
        Sanctum::actingAs($this->user);
        $rina = $this->person('Rina Akter');
        $this->ask($this->template(['name' => 'Second']), $rina)->assertCreated();
        foreach (["contact_id={$rina}" => 1, 'about=sale' => 1, "template_id={$this->template}" => 3, 'search=RINA@' => 1, 'search=INV-00002' => 1, 'search=karim' => 3, 'status=answered' => 0] as $query => $count) {
            $this->assertSame($count, $this->getJson(self::REQUESTS."?{$query}")->assertOk()->json('pagination.total'), $query);
        }
        $this->getJson(self::REQUESTS.'?status=lost')->assertUnprocessable();
        $this->assertSame(1, Contact::query()->whereKey($rina)->count());
    }
}
