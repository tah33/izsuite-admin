<?php

namespace Tests\Feature;

use App\Mail\MarketingCampaignMail;
use App\Models\Admin\Currency;
use App\Models\Admin\Language;
use App\Models\User\Contact;
use App\Models\User\FeedbackAnswer;
use App\Models\User\FeedbackRequest;
use App\Models\User\Item;
use App\Models\User\User;
use App\Models\User\Workspace;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\AsksForFeedback;
use Tests\Concerns\MakesSalesDocuments;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 21 Phase I2a: feedback in journeys (21.19) - a step that asks a contact
 * about what entered them, once, keeping to what they said about being asked;
 * the trigger Customer Feedback Request, whose steps remind them of it and
 * whose e-mails show it; the condition that they answered, and leaving once
 * they did.
 */
class MarketingFeedbackJourneysTest extends TestCase
{
    use AsksForFeedback;
    use MakesSalesDocuments;
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const JOURNEYS = '/api/v1/marketing/journeys';

    private User $user;

    private Workspace $business;

    private Item $mug;

    private int $karim;

    /** What it asks with, and the e-mail its e-mail steps send. */
    private int $template;

    private int $letter;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->seed(RoleSeeder::class);
        Currency::firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'symbol' => '$', 'is_default' => true, 'is_active' => true]);
        Language::firstOrCreate(['code' => 'en'], ['name' => 'English', 'native_name' => 'English', 'is_default' => true, 'is_active' => true]);
        $this->offerSalesLite();
        // Noon in Dhaka.
        $this->travelTo('2026-12-20 06:00:00');
        $this->user     = $this->signIn(User::factory()->create(['first_name' => 'Nadia', 'last_name' => 'Karim']));
        $this->business = $this->businessOf($this->user);
        $this->business->forceFill(['base_currency' => 'USD'])->save();
        $this->setUpSales();
        $this->turnMarketingOn();
        $this->mug      = $this->business->items()->create(['type' => 'physical', 'usage' => 'both', 'name' => 'Ceramic Mug', 'unit' => 'Piece', 'sale_price' => '8.00']);
        $this->karim    = $this->agreed('Karim Rahman');
        $this->template = $this->template();
        $this->letter   = $this->postJson('/api/v1/marketing/templates', [
            'name' => 'Letter', 'default_language' => 'en', 'status' => 'active', 'subject' => 'A word, {{first_name}}', 'content' => '<p>Hello {{first_name}}.</p>',
        ])->assertCreated()->json('data.id');
        $this->travel(1)->minutes();
    }

    /** A customer called $name who agreed to Newsletters by e-mail, and said nothing about being asked for feedback. */
    private function agreed(string $name): int
    {
        $id = $this->person($name);
        $this->said($id, 'Newsletters', 'given');

        return $id;
    }

    private function said(int $contact, string $purpose, string $status): void
    {
        DB::table('marketing_consents')->insert([
            'workspace_id' => $this->business->id, 'contact_id' => $contact, 'purpose_id' => $this->purpose($purpose), 'channel' => 'email', 'status' => $status,
            'source'       => 'web_form', 'recorded_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** $contact's invoice of one mug, issued now - at $location, where the business has any: its id. */
    private function sale(int $contact, ?int $location = null): int
    {
        return $this->issuedInvoice(['contact_id' => $contact, 'location_id' => $location, 'document_date' => today()->toDateString(), 'lines' => [['item_id' => $this->mug->id, 'name' => 'Ceramic Mug', 'quantity' => '1', 'unit_price' => '8.00']]]);
    }

    private function asks(?int $template = null): array
    {
        return ['kind' => 'feedback', 'feedback_template_id' => $template ?? $this->template];
    }

    private function remind(): array
    {
        return ['kind' => 'feedback'];
    }

    private function email(): array
    {
        return ['kind' => 'email', 'template_id' => $this->letter, 'consent_purpose_id' => $this->purpose('Newsletters')];
    }

    private function wait(int $days): array
    {
        return ['kind' => 'wait', 'wait_amount' => $days, 'wait_unit' => 'days'];
    }

    private function answeredIt(): array
    {
        return ['kind' => 'condition', 'condition' => 'answered'];
    }

    private function drafted(string $name, string $trigger, array $steps, array $more = []): int
    {
        return $this->postJson(self::JOURNEYS, ['name' => $name, 'trigger' => $trigger, 'steps' => $steps, ...$more])->assertCreated()->json('data.id');
    }

    /** Journey $name on $trigger, of $steps, made active now. */
    private function journey(string $name, string $trigger, array $steps, array $more = []): int
    {
        $id = $this->drafted($name, $trigger, $steps, $more);
        $this->postJson(self::JOURNEYS."/{$id}/activate")->assertOk();

        return $id;
    }

    /** The scheduler's run, with no one signed in - $days on, or a quarter of an hour. */
    private function runJourneys(int $days = 0): void
    {
        $days ? $this->travel($days)->days() : $this->travel(15)->minutes();
        $this->app['auth']->forgetGuards();
        $this->artisan('marketing:run-journeys')->assertSuccessful();
        Sanctum::actingAs($this->user);
    }

    /** Journey $id's enrolments: [contact => [status, the step they are at, why they left]]. */
    private function enrolments(int $id): array
    {
        return DB::table('marketing_journey_enrolments')->where('journey_id', $id)->orderBy('id')->get()
            ->mapWithKeys(fn ($row) => [(int) $row->contact_id => [$row->status, (int) $row->position, $row->exit_reason]])->all();
    }

    /** The subjects of the e-mails sent to $name, in order. */
    private function sentTo(string $name): array
    {
        return Mail::sent(MarketingCampaignMail::class, fn ($mail) => $mail->hasTo(strtolower($name).'@example.test'))->map(fn ($mail) => $mail->mailSubject)->values()->all();
    }

    private function requestTo(int $contact): ?FeedbackRequest
    {
        return FeedbackRequest::query()->where('contact_id', $contact)->orderByDesc('id')->first();
    }

    public function test_a_step_asks_about_the_sale_that_entered_its_contact_and_the_journey_goes_on(): void
    {
        $rina = $this->agreed('Rina Akter');
        $id   = $this->journey('After a Purchase', 'completed_purchase', [$this->asks(), $this->wait(3), $this->answeredIt(), $this->email()]);
        $this->travel(1)->minutes();
        $sale = $this->sale($this->karim);
        $this->sale($rina);
        $this->runJourneys();

        // Each about their own, by itself: no one asked them, and it says which journey did.
        $request = $this->requestTo($this->karim);
        $this->assertSame(['sale', 'invoice', $sale, 'Invoice INV-00001 of 20 Dec 2026', $this->template, 'journey', null, 'sent', 1], [
            $request->about, $request->subject_type, $request->subject_id, $request->subject_label, $request->template_id, $request->source, $request->created_by, $request->status, $request->sends,
        ]);
        $this->assertSame($id, $request->enrolment->journey_id);
        $this->assertSame([['How did we do, Karim?'], ['How did we do, Rina?']], [$this->sentTo('Karim'), $this->sentTo('Rina')]);
        $this->assertSame([$this->karim => ['active', 3, null], $rina => ['active', 3, null]], $this->enrolments($id));
        $list = $this->getJson(self::REQUESTS."?contact_id={$this->karim}")->assertOk();
        $this->assertSame([null, ['id' => $id, 'name' => 'After a Purchase']], [$list->json('data.0.asked_by'), $list->json('data.0.journey')]);

        // Karim answers without a name: it still counts as answered. Rina does not, and leaves.
        $link = '/feedback/'.substr(hash_hmac('sha256', "feedback-request:{$request->id}", (string) config('app.key')), 0, 48);
        $this->post($link, ['rating' => '5', 'anonymous' => '1'])->assertOk()->assertSee('Thank you');
        $this->runJourneys(3);
        $this->assertSame([$this->karim => ['completed', 5, null], $rina => ['exited', 3, 'condition_not_met']], $this->enrolments($id));
        $this->assertSame([['How did we do, Karim?', 'A word, Karim'], ['How did we do, Rina?']], [$this->sentTo('Karim'), $this->sentTo('Rina')]);

        // Its page counts what the step did.
        $journey = $this->getJson(self::JOURNEYS."/{$id}")->assertOk();
        $this->assertSame([['asked' => 2, 'answered' => 1], null, null, null], array_column($journey->json('data.steps'), 'feedback'));
        $this->assertSame(['name' => 'After a Sale', 'is_active' => true], $journey->json('data.steps.0.feedback_template'));
        $this->assertSame($this->template, $journey->json('data.steps.0.feedback_template_id'));
    }

    public function test_it_asks_about_what_entered_them_or_the_business_and_about_each_once(): void
    {
        $dhaka = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Dhaka', 'code' => 'DHK'])->id;
        $first = $this->journey('First Purchase', 'first_purchase', [$this->asks()]);
        $new   = $this->journey('Welcome', 'new_contact', [$this->wait(1), $this->asks()], ['location_id' => $dhaka]);
        $this->travel(1)->minutes();

        // Asked by hand about the sale already, and one cancelled since: neither is asked, and both go on.
        $sale = $this->sale($this->karim, $dhaka);
        $this->ask($this->template, $this->karim, ['about' => 'sale', 'subject_type' => 'invoice', 'subject_id' => $sale])->assertCreated();
        $bina = $this->agreed('Bina Roy');
        DB::table('sales_documents')->where('id', $this->sale($bina, $dhaka))->update(['status' => 'void']);
        $rina  = $this->agreed('Rina Akter');
        $rinas = $this->sale($rina, $dhaka);
        $this->runJourneys();
        $this->assertSame([$this->karim => ['completed', 2, null], $rina => ['completed', 2, null]], array_diff_key($this->enrolments($first), [$bina => true]));
        $this->assertSame([$sale, $rinas], FeedbackRequest::query()->orderBy('id')->pluck('subject_id')->all());
        $this->assertSame(1, FeedbackRequest::query()->where('contact_id', $this->karim)->count());

        // A new contact is asked about the business, at the journey's location.
        $this->runJourneys(1);
        $asked = $this->requestTo($rina);
        $this->assertSame(['business', null, null, $dhaka, $new], [$asked->about, $asked->subject_type, $asked->subject_id, $asked->location_id, $asked->enrolment->journey_id]);
        $this->assertSame(['completed', 3, null], $this->enrolments($new)[$bina]);
        $this->assertSame('business', $this->requestTo($bina)->about);

        // Asked about the business and still to answer, they are not asked about it by another journey too.
        $again = $this->journey('Welcome Again', 'new_contact', [$this->asks()]);
        $this->travel(1)->minutes();
        $dina = $this->agreed('Dina Das');
        $this->ask($this->template, $dina)->assertCreated();
        $this->runJourneys();
        $this->assertSame([$dina => ['completed', 2, null]], $this->enrolments($again));
        $this->assertSame(1, FeedbackRequest::query()->where('contact_id', $dina)->count());
    }

    public function test_one_not_to_be_asked_is_passed_by_and_none_goes_in_the_quiet_hours(): void
    {
        $id = $this->journey('Welcome', 'new_contact', [$this->asks(), $this->email()]);
        $this->travel(1)->minutes();
        $no = $this->agreed('Refa Noor');
        $this->said($no, 'Feedback and Surveys', 'refused');
        $yes = $this->agreed('Yusuf Ali');

        // Quiet until two in the afternoon in Dhaka: they wait - the one not to be asked too, for the e-mail after it.
        $quiet = ['daily_limit' => null, 'campaign_limit' => null, 'frequency_cap' => null, 'frequency_days' => null, 'quiet_from' => '11:00', 'quiet_until' => '14:00', 'countries' => [], 'retries' => 2];
        $this->putJson('/api/v1/business-settings/marketing/sending', $quiet)->assertOk();
        $this->runJourneys();
        $this->assertSame([['active', 1, null], ['active', 1, null]], array_values($this->enrolments($id)));
        $this->assertSame(['2026-12-20 08:00:00'], DB::table('marketing_journey_enrolments')->distinct()->pluck('next_run_at')->all());
        $this->assertSame(0, FeedbackRequest::query()->count());

        $this->travelTo('2026-12-20 08:00:00');
        $this->runJourneys();
        $this->assertSame([['completed', 3, null], ['completed', 3, null]], array_values($this->enrolments($id)));
        $this->assertSame([$yes], FeedbackRequest::query()->pluck('contact_id')->all());
        $this->assertSame([['A word, Refa'], ['How did we do, Yusuf?', 'A word, Yusuf']], [$this->sentTo('Refa'), $this->sentTo('Yusuf')]);

        // Past the frequency cap they are passed by; so is everyone once the template is off.
        $this->putJson('/api/v1/business-settings/marketing/sending', [...$quiet, 'quiet_from' => null, 'quiet_until' => null, 'frequency_cap' => 1, 'frequency_days' => 7])->assertOk();
        $this->postJson(self::JOURNEYS."/{$id}/complete")->assertOk();
        $capped = $this->journey('Letter First', 'new_contact', [$this->email(), $this->asks()]);
        $this->travel(1)->minutes();
        $cara = $this->agreed('Cara Das');
        $this->runJourneys();
        $this->assertSame([$cara => ['completed', 3, null]], $this->enrolments($capped));
        $this->assertNull($this->requestTo($cara));
        $this->putJson('/api/v1/business-settings/marketing/sending', [...$quiet, 'quiet_from' => null, 'quiet_until' => null])->assertOk();
        $this->putJson(self::TEMPLATES."/{$this->template}", $this->templateFields(['is_active' => false]))->assertOk();
        $dina = $this->agreed('Dina Das');
        $this->runJourneys();
        $this->assertSame(['completed', 3, null], $this->enrolments($capped)[$dina]);
        $this->assertNull($this->requestTo($dina));
    }

    public function test_a_journey_on_a_request_reminds_until_they_answer(): void
    {
        $rina = $this->agreed('Rina Akter');
        $id   = $this->journey('Reminders', 'feedback_request', [$this->wait(2), $this->remind(), $this->wait(2), $this->remind(), $this->wait(2), $this->remind()], ['exit_condition' => 'feedback', 'allow_reentry' => true]);
        $this->travel(1)->minutes();
        $link = $this->linkFor($this->template, $this->karim);
        $this->ask($this->template, $rina)->assertCreated();
        $this->runJourneys();
        $this->assertSame([$this->karim => ['active', 2, null], $rina => ['active', 2, null]], $this->enrolments($id));
        $listed = $this->getJson(self::JOURNEYS."/{$id}/enrolments")->assertOk();
        $this->assertEqualsCanonicalizing([$this->requestTo($this->karim)->id, $this->requestTo($rina)->id], array_column(array_column($listed->json('data'), 'subject'), 'id'));
        $this->assertSame(['feedback_request', 'The business'], [$listed->json('data.0.subject.type'), $listed->json('data.0.subject.label')]);

        // Two days on, the same request goes again, with the same link.
        $this->runJourneys(2);
        $this->assertSame(['How did we do, Karim?', 'Reminder: How did we do, Karim?'], $this->sentTo('Karim'));
        $this->assertSame([2, 2], FeedbackRequest::query()->orderBy('id')->pluck('sends')->all());
        $this->assertStringContainsString($link, Mail::sent(MarketingCampaignMail::class, fn ($mail) => $mail->hasTo('karim@example.test'))->last()->htmlBody);

        // Karim answers, and leaves as his next step comes; Rina is reminded again, and then no more: three times at most.
        $this->post($link, ['rating' => '4'])->assertOk()->assertSee('Thank you');
        $this->runJourneys(2);
        $this->assertSame([$this->karim => ['exited', 4, 'exit_condition'], $rina => ['active', 6, null]], $this->enrolments($id));
        $this->runJourneys(2);
        $this->assertSame(['completed', 7, null], $this->enrolments($id)[$rina]);
        $this->assertSame([2, 3], FeedbackRequest::query()->orderBy('id')->pluck('sends')->all());
        $this->assertCount(3, $this->sentTo('Rina'));

        // Sent again, a request does not enter them anew, though they may enter again: with another one, they do.
        $this->runJourneys();
        $this->assertSame(2, DB::table('marketing_journey_enrolments')->where('journey_id', $id)->count());
        $this->ask($this->template, $rina, ['about' => 'sale', 'subject_type' => 'invoice', 'subject_id' => $this->sale($rina)])->assertCreated();
        $this->runJourneys();
        $this->assertSame(3, DB::table('marketing_journey_enrolments')->where('journey_id', $id)->count());
    }

    public function test_a_reminder_waits_a_day_after_the_request_last_went_and_one_asked_by_a_journey_enters_another(): void
    {
        $remind = $this->journey('Remind at Once', 'feedback_request', [$this->remind()]);
        $this->journey('Welcome', 'new_contact', [$this->asks()]);
        $this->travel(1)->minutes();
        $dina = $this->agreed('Dina Das');
        $this->runJourneys();
        $sent = $this->requestTo($dina)->sent_at;
        $this->runJourneys();
        $this->assertSame([$dina => ['active', 1, null]], $this->enrolments($remind));
        $this->assertSame($sent->copy()->addDay()->toDateTimeString(), DB::table('marketing_journey_enrolments')->where('journey_id', $remind)->value('next_run_at'));
        $this->assertCount(1, $this->sentTo('Dina'));

        $this->runJourneys(1);
        $this->assertSame([$dina => ['completed', 2, null]], $this->enrolments($remind));
        $this->assertSame(['How did we do, Dina?', 'Reminder: How did we do, Dina?'], $this->sentTo('Dina'));
    }

    public function test_its_e_mails_show_the_request_while_it_takes_an_answer_and_they_leave_once_it_is_closed(): void
    {
        [$rina, $bina] = [$this->agreed('Rina Akter'), $this->agreed('Bina Roy')];
        $short         = $this->template(['name' => 'Short', 'valid_days' => 2]);
        $id            = $this->journey('About Your Feedback', 'feedback_request', [$this->email(), $this->wait(3), $this->email()]);
        $this->travel(1)->minutes();
        $link    = $this->linkFor($this->template, $this->karim, ['about' => 'sale', 'subject_type' => 'invoice', 'subject_id' => $this->sale($this->karim)]);
        $request = $this->ask($this->template, $rina)->assertCreated()->json('data.id');
        $this->ask($short, $bina)->assertCreated();
        $this->runJourneys();

        $letter = fn (string $name) => Mail::sent(MarketingCampaignMail::class, fn ($mail) => $mail->hasTo(strtolower($name).'@example.test') && str_starts_with($mail->mailSubject, 'A word'))->last()->htmlBody;
        $this->assertStringContainsString('Your feedback', $letter('Karim'));
        $this->assertStringContainsString('Invoice INV-00001 of 20 Dec 2026', $letter('Karim'));
        $this->assertStringContainsString($link, $letter('Karim'));
        $this->assertStringContainsString('The link works until 19 Jan 2027, for one answer.', $letter('Karim'));
        // Whoever has it answers as Karim: it is not among the links an e-mail's clicks are counted by, which are kept and shown.
        $this->assertStringContainsString('/m/o/', $letter('Karim'));
        $this->assertSame([null, null, null], DB::table('marketing_campaign_messages')->pluck('links')->all());
        $this->assertStringContainsString('The link works until 22 Dec 2026, for one answer.', $letter('Bina'));

        // Answered, the next e-mail shows it no more; one cancelled, or whose days are over, and they leave.
        $this->post($link, ['rating' => '4'])->assertOk();
        $this->postJson(self::REQUESTS."/{$request}/cancel")->assertOk();
        $this->runJourneys(3);
        $this->assertSame([$this->karim => ['completed', 4, null], $rina => ['exited', 3, 'feedback_closed'], $bina => ['exited', 3, 'feedback_closed']], $this->enrolments($id));
        $this->assertStringNotContainsString('Give Feedback', $letter('Karim'));
        $this->assertStringNotContainsString('Your feedback', $letter('Karim'));
    }

    public function test_what_a_feedback_step_needs_is_said(): void
    {
        $off     = $this->template(['name' => 'Off', 'is_active' => false]);
        $options = $this->getJson(self::JOURNEYS.'/options')->assertOk();
        $this->assertContains('feedback_request', $options->json('data.triggers'));
        $this->assertSame([['id' => $this->template, 'name' => 'After a Sale']], $options->json('data.feedback_templates'));

        $refused = fn (string $trigger, array $steps, array $errors) => $this->postJson(self::JOURNEYS, ['name' => 'Ask', 'trigger' => $trigger, 'steps' => $steps])->assertUnprocessable()->assertJsonValidationErrors($errors);
        foreach ([999999, $off] as $template) {
            $refused('new_contact', [$this->asks($template)], ['steps.0.feedback_template_id' => 'Choose one of your feedback templates that is on.']);
        }
        $refused('new_contact', [$this->email(), $this->wait(1), $this->answeredIt()], ['steps.2.condition' => 'Put an Ask for Feedback step before it, or choose the trigger Customer Feedback Request.']);
        $refused('new_contact', [$this->wait(1), $this->asks(), $this->answeredIt()], ['steps.2.condition' => 'Put a wait between it and the request for feedback, for them to answer first.']);
        $refused('feedback_request', [$this->answeredIt()], ['steps.0.condition' => 'Put a wait between it and the request for feedback, for them to answer first.']);

        // A draft may wait for its template; made active, it needs one that is on, and something asked for a feedback exit.
        $id       = $this->drafted('Ask', 'new_contact', [['kind' => 'feedback']]);
        $activate = fn () => $this->postJson(self::JOURNEYS."/{$id}/activate");
        $activate()->assertUnprocessable()->assertJsonValidationErrors(['steps.0.feedback_template_id' => 'Choose its feedback template first.']);
        $this->putJson(self::JOURNEYS."/{$id}", ['steps' => [$this->email()], 'exit_condition' => 'feedback'])->assertOk();
        $activate()->assertUnprocessable()->assertJsonValidationErrors(['exit_condition' => 'Nothing in it asks for feedback: add an Ask for Feedback step, or choose another way to leave.']);
        $this->putJson(self::JOURNEYS."/{$id}", ['steps' => [$this->asks()]])->assertOk();
        $this->putJson(self::TEMPLATES."/{$this->template}", $this->templateFields(['is_active' => false]))->assertOk();
        $activate()->assertUnprocessable()->assertJsonValidationErrors(['steps.0.feedback_template_id' => 'Its feedback template, After a Sale, is turned off: turn it on, or choose another.']);
        $this->putJson(self::TEMPLATES."/{$this->template}", $this->templateFields())->assertOk();

        // A template a journey asks with stays until the journey is archived. Its asking is e-mail enough.
        $this->deleteJson(self::TEMPLATES."/{$this->template}")->assertStatus(409)
            ->assertJsonPath('message', 'The journey "Ask" asks with it. Take it out of there first, or turn the template off instead.');
        $activate()->assertOk();
        $this->postJson(self::JOURNEYS."/{$id}/complete")->assertOk();
        $this->postJson(self::JOURNEYS."/{$id}/archive")->assertOk();
        $this->deleteJson(self::TEMPLATES."/{$this->template}")->assertOk();
        $this->getJson(self::JOURNEYS."/{$id}")->assertOk()->assertJsonPath('data.steps.0.feedback_template_id', null)->assertJsonPath('data.steps.0.feedback_template', null);

        // On a request, the step sends that one again: it takes no template, and a wait lets them answer first.
        $remind = $this->drafted('Remind', 'feedback_request', [$this->wait(1), $this->asks($off), $this->answeredIt()], ['exit_condition' => 'feedback']);
        $this->getJson(self::JOURNEYS."/{$remind}")->assertJsonPath('data.steps.1.feedback_template_id', null);
        $this->postJson(self::JOURNEYS."/{$remind}/activate")->assertOk();
        $this->assertSame(0, FeedbackAnswer::query()->count());
        $this->assertSame(0, Contact::query()->where('name', 'Off')->count());
    }
}
