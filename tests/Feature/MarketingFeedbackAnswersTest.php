<?php

namespace Tests\Feature;

use App\Models\Admin\Currency;
use App\Models\Shared\ActivityLog;
use App\Models\Shared\UserNotification;
use App\Models\User\FeedbackAnswer;
use App\Models\User\FeedbackRequest;
use App\Models\User\Item;
use App\Models\User\User;
use App\Models\User\Workspace;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\AsksForFeedback;
use Tests\Concerns\MakesSalesDocuments;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 21 Phase I1a: the page a request's link opens and the feedback given on
 * it (21.29) - once, with a name or without, bad feedback told to those who
 * see it - the list, one in full, its scores, and following one up.
 */
class MarketingFeedbackAnswersTest extends TestCase
{
    use AsksForFeedback;
    use MakesSalesDocuments;
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private User $user;

    private Workspace $business;

    private Item $mug;

    private int $karim;

    private int $template;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->seed(RoleSeeder::class);
        Currency::firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'symbol' => '$', 'is_default' => true, 'is_active' => true]);
        $this->offerSalesLite();
        // Half past eleven at night in Dhaka.
        $this->travelTo('2026-12-22 17:30:00');
        $this->user     = $this->signIn(User::factory()->create(['first_name' => 'Nadia', 'last_name' => 'Karim']));
        $this->business = $this->businessOf($this->user);
        $this->business->forceFill(['base_currency' => 'USD'])->save();
        $this->setUpSales();
        $this->turnMarketingOn();
        $this->mug      = $this->business->items()->create(['type' => 'physical', 'usage' => 'both', 'name' => 'Ceramic Mug', 'unit' => 'Piece', 'sale_price' => '8.00']);
        $this->karim    = $this->person('Karim Rahman');
        $this->template = $this->template();
    }

    /** $contact's invoice of one mug, and what a request about it says. */
    private function sale(int $contact, array $fields = []): array
    {
        $id = $this->issuedInvoice(['contact_id' => $contact, 'document_date' => '2026-12-20', 'lines' => [['item_id' => $this->mug->id, 'name' => 'Ceramic Mug', 'quantity' => '1', 'unit_price' => '8.00']], ...$fields]);

        return ['about' => 'sale', 'subject_type' => 'invoice', 'subject_id' => $id];
    }

    /** $contact asked about $about, and their answer: its id. */
    private function answered(int $contact, array $answer, array $about = ['about' => 'business'], ?int $template = null): int
    {
        $this->post($this->linkFor($template ?? $this->template, $contact, $about), $answer)->assertOk()->assertSee('Thank you');

        return FeedbackAnswer::query()->max('id');
    }

    public function test_the_page_asks_what_the_template_asks_and_takes_one_answer(): void
    {
        $sale = $this->sale($this->karim);
        $link = $this->linkFor($this->template, $this->karim, $sale);

        // Opened, it answers nothing - a mail scanner opens links too - and no one else finds or frames it.
        $page = $this->get($link)->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertSee('Rahman Shop would like your feedback on:')->assertSee('Invoice INV-00001 of 20 Dec 2026')
            ->assertSee('How would you rate it?')->assertSee('How satisfied were you?')->assertSee('How likely are you to recommend Rahman Shop to a friend?')
            ->assertSee('What would you like to tell us?')->assertSee('May we contact you about it?')->assertSee('Leave out my name')->assertSee('name="_token"', false)
            ->assertSee('kept without your name or which sale it is about. Rahman Shop sees that you answered, but not which answer is yours');
        $this->assertStringContainsString("frame-ancestors 'none'", $page->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString("default-src 'none'", $page->headers->get('Content-Security-Policy'));
        $this->assertStringNotContainsString('<script', $page->getContent());
        $this->assertSame(0, FeedbackAnswer::query()->count());

        // Nothing answered, or what cannot be: back to the page, saying so, with what they typed.
        $this->post($link, [])->assertRedirect($link)->assertSessionHasErrors(['answers' => 'Answer at least one question.']);
        $this->post($link, ['comment' => '   ', 'may_contact' => '1'])->assertRedirect($link)->assertSessionHasErrors(['answers']);
        $this->post($link, ['rating' => 6, 'nps' => 11, 'comment' => 'Quick'])->assertRedirect($link)->assertSessionHasErrors(['rating' => 'Choose from 1 to 5 stars.', 'nps' => 'Choose from 0 to 10.']);
        $this->followingRedirects()->post($link, ['comment' => str_repeat('a', 2001)])->assertOk()->assertSee('A comment can be at most 2000 characters.');
        $this->assertSame(0, FeedbackAnswer::query()->count());

        // A line's end counts as one character, as the page counts it.
        $this->post($link, ['rating' => '9', 'comment' => str_repeat("a\r\n", 1000)])->assertSessionHasErrors(['rating'])->assertSessionDoesntHaveErrors(['comment']);

        $this->post($link, ['rating' => '4', 'csat' => '5', 'nps' => '9', 'comment' => ' Quick & <b>kind</b> ', 'may_contact' => '1'])->assertOk()
            ->assertSee('Thank you')->assertSee('Your feedback helps us do better.')->assertDontSee('How would you rate it?');
        $answer = FeedbackAnswer::query()->sole();
        $this->assertSame([4, 5, 9, 'Quick & <b>kind</b>', true, 'positive', '2026-12-22', $this->karim, false], [$answer->rating, $answer->csat, $answer->nps, $answer->comment, $answer->may_contact, $answer->mood, $answer->answered_on->toDateString(), $answer->contact_id, $answer->is_anonymous]);
        $this->assertTrue(ActivityLog::query()->where('description', 'Karim Rahman gave feedback on invoice INV-00001 of 20 Dec 2026: 4 of 5 stars, Very Satisfied, 9 of 10 to recommend')->exists());

        // Once: opened or sent again it says so, and changes nothing.
        $this->get($link)->assertOk()->assertSee('You answered it already')->assertDontSee('How would you rate it?');
        $this->post($link, ['rating' => '1'])->assertOk()->assertSee('You answered it already');
        $this->assertSame(4, FeedbackAnswer::query()->sole()->rating);

        // Its request says when, and is neither sent again nor cancelled; a sale answered about is not asked about again.
        $request = FeedbackRequest::query()->sole();
        $this->assertSame(['answered', '2026-12-22 17:30:00'], [$request->status, $request->answered_at->toDateTimeString()]);
        $this->postJson(self::REQUESTS."/{$request->id}/send-again")->assertStatus(409)->assertJsonPath('message', 'It is answered already.');
        $this->postJson(self::REQUESTS."/{$request->id}/cancel")->assertStatus(409)->assertJsonPath('message', 'It is answered already.');
        $this->ask($this->template, $this->karim, $sale)->assertStatus(409)->assertJsonPath('message', 'Karim Rahman answered about it already.');

        // In full, for the business.
        $this->getJson(self::FEEDBACK."/{$answer->id}")->assertOk()
            ->assertJsonPath('data.contact', ['id' => $this->karim, 'name' => 'Karim Rahman', 'email' => 'karim@example.test', 'phone' => null])
            ->assertJsonPath('data.subject', ['type' => 'invoice', 'id' => $sale['subject_id'], 'label' => 'Invoice INV-00001 of 20 Dec 2026'])
            ->assertJsonPath('data.comment', 'Quick & <b>kind</b>')->assertJsonPath('data.wants_follow_up', true)->assertJsonPath('data.followed_up_at', null);
    }

    public function test_only_what_the_template_asks_is_taken_and_a_link_that_ended_says_so(): void
    {
        $short = $this->template(['name' => 'Short', 'questions' => ['comment', 'nps'], 'allow_anonymous' => false, 'thanks' => 'You are kind to write.']);
        // Its questions in the page's order, whatever order they were sent in.
        $this->getJson(self::TEMPLATES."/{$short}")->assertJsonPath('data.questions', ['nps', 'comment']);
        $link = $this->linkFor($short, $this->karim);
        $this->get($link)->assertOk()->assertSee('Rahman Shop would like your feedback.')->assertDontSee('How would you rate it?')->assertDontSee('May we contact you about it?')->assertDontSee('Leave out my name');

        // A rating it does not ask for is no answer; nor may they leave their name out.
        $this->post($link, ['rating' => '5'])->assertSessionHasErrors(['answers']);
        $this->post($link, ['rating' => '5', 'nps' => '0', 'may_contact' => '1', 'anonymous' => '1'])->assertOk()->assertSee('You are kind to write.');
        $answer = FeedbackAnswer::query()->sole();
        $this->assertSame([null, 0, null, false, $this->karim, 'negative'], [$answer->rating, $answer->nps, $answer->may_contact, $answer->is_anonymous, $answer->contact_id, $answer->mood]);

        // A supplier is no customer, and their e-mail does not call them one.
        $this->ask($short, $this->person('Omar Faruk', ['role' => 'supplier']))->assertCreated();
        $this->assertStringContainsString('because you are a contact of Rahman Shop.', $this->lastMail()->htmlBody);

        // The business may be asked about anew; a comment alone has no mood.
        $this->answered($this->karim, ['comment' => 'All fine.'], template: $short);
        $this->assertNull(FeedbackAnswer::query()->latest('id')->first()->mood);

        // A link never made, or cancelled: the same page for each. Marketing turned off, those sent still answer.
        $this->get('/feedback/'.str_repeat('a', 48))->assertStatus(410)->assertSee('This page is no longer available');
        $this->post('/feedback/'.str_repeat('a', 48), ['nps' => 5])->assertStatus(410);
        $this->get('/feedback/short')->assertNotFound();
        $rina = $this->person('Rina Akter');
        $id   = $this->ask($short, $rina)->json('data.id');
        $gone = $this->link();
        $this->postJson(self::REQUESTS."/{$id}/cancel")->assertOk();
        $this->get($gone)->assertStatus(410);
        $this->post($gone, ['nps' => 5])->assertStatus(410);
        $still = $this->linkFor($short, $rina);
        $this->postJson('/api/v1/apps/marketing/deactivate')->assertOk();
        $this->post($still, ['nps' => '9'])->assertOk();
        $this->getJson(self::FEEDBACK)->assertOk()->assertJsonPath('pagination.total', 3);
        $this->putJson(self::FEEDBACK."/{$answer->id}/follow-up", ['done' => true])->assertForbidden();
    }

    public function test_an_answer_without_a_name_keeps_nothing_of_whose_it_is(): void
    {
        $link    = $this->linkFor($this->template, $this->karim, $this->sale($this->karim));
        $touched = FeedbackRequest::query()->sole()->updated_at->toDateTimeString();
        $logged  = ActivityLog::query()->count();
        $this->travel(10)->minutes();
        $this->post($link, ['rating' => '1', 'comment' => 'Cracked.', 'may_contact' => '1', 'anonymous' => '1'])->assertOk()->assertSee('Thank you');

        // Not who, which sale, nor when - only the day, that it was about a sale, and what they said.
        $answer = FeedbackAnswer::query()->sole();
        $this->assertSame([true, null, null, 'sale', null, null, null, null], [$answer->is_anonymous, $answer->contact_id, $answer->request_id, $answer->about, $answer->subject_type, $answer->subject_id, $answer->subject_label, $answer->may_contact]);
        $this->assertSame(['2026-12-22 00:00:00', '2026-12-22 00:00:00'], [$answer->created_at->toDateTimeString(), $answer->updated_at->toDateTimeString()]);
        $request = FeedbackRequest::query()->sole();
        $this->assertSame(['answered', null, $touched], [$request->status, $request->answered_at, $request->updated_at->toDateTimeString()]);
        $this->assertSame($logged, ActivityLog::query()->count());
        $this->getJson(self::FEEDBACK)->assertOk()->assertJsonPath('data.0.contact', null)->assertJsonPath('data.0.is_anonymous', true)->assertJsonPath('data.0.subject', null)->assertJsonPath('data.0.wants_follow_up', false);
        $this->assertStringNotContainsString('Karim', $this->getJson(self::FEEDBACK."/{$answer->id}")->assertOk()->getContent());
        $this->get($link)->assertSee('You answered it already');

        // About an item, the item stays - it is what the feedback is on - and the page does not say otherwise.
        $link = $this->linkFor($this->template, $this->karim, ['about' => 'product', 'subject_type' => 'item', 'subject_id' => $this->mug->id]);
        $this->get($link)->assertSee('Your answer is then kept without your name. Rahman Shop sees that you answered');
        $this->post($link, ['rating' => '5', 'anonymous' => '1'])->assertOk();
        $second = FeedbackAnswer::query()->latest('id')->first();
        $this->assertSame([null, 'item', $this->mug->id, 'Ceramic Mug'], [$second->contact_id, $second->subject_type, $second->subject_id, $second->subject_label]);
    }

    public function test_bad_feedback_is_told_to_those_who_see_it_and_followed_up(): void
    {
        $dhaka  = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Dhaka', 'code' => 'DHK'])->id;
        $khulna = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Khulna', 'code' => 'KHL'])->id;
        [$sam, $tina, $omar] = [$this->member(['marketing.feedback.ask'], [$dhaka]), $this->member(['marketing.feedback.view'], [$khulna]), $this->member(['marketing.marketing.view'])];

        $good = $this->answered($this->karim, ['rating' => '5'], $this->sale($this->karim, ['location_id' => $dhaka]));
        $told = fn () => UserNotification::query()->where('trigger', 'feedback.negative')->orderBy('id')->get();
        $this->assertCount(0, $told());
        $bad = $this->answered($this->karim, ['rating' => '2', 'csat' => '1', 'nps' => '6', 'comment' => 'The mug came cracked.'], $this->sale($this->karim, ['location_id' => $dhaka]));

        // At its location, to those who see feedback: Sam, not Tina at another nor Omar without it.
        $this->assertSame([$sam->id], $told()->pluck('user_id')->all());
        $notice = $told()->first();
        $this->assertSame('Negative feedback from Karim Rahman', $notice->title);
        $this->assertSame('Invoice INV-00002 of 20 Dec 2026 - 2 of 5 stars, Very Unsatisfied, 6 of 10 to recommend - "The mug came cracked."', $notice->body);
        $this->assertSame("/marketing/feedback/{$bad}", $notice->link);

        // It waits for someone, though they did not say they may be contacted; one who said no does not.
        Sanctum::actingAs($sam);
        $this->getJson(self::FEEDBACK.'?follow_up=waiting')->assertOk()->assertJsonPath('pagination.total', 1)->assertJsonPath('data.0.id', $bad)->assertJsonPath('data.0.wants_follow_up', true)->assertJsonPath('data.0.location', 'Dhaka');
        $this->putJson(self::FEEDBACK."/{$bad}/follow-up", ['note' => 'No'])->assertUnprocessable()->assertJsonValidationErrors(['done']);
        $this->putJson(self::FEEDBACK."/{$bad}/follow-up", ['done' => true, 'note' => ' Sent a new mug. '])->assertOk()->assertJsonPath('message', 'Marked as followed up.')
            ->assertJsonPath('data.follow_up_note', 'Sent a new mug.')->assertJsonPath('data.followed_up_by', $sam->name)->assertJsonPath('data.wants_follow_up', false);
        $this->assertTrue(ActivityLog::query()->where('description', 'Followed up the feedback of Karim Rahman')->exists());
        $this->getJson(self::FEEDBACK.'?follow_up=waiting')->assertJsonPath('pagination.total', 0);
        $this->getJson(self::FEEDBACK.'?follow_up=done')->assertJsonPath('pagination.total', 1)->assertJsonPath('data.0.followed_up', true);

        // Its note changed by someone else, who followed it up stays; looked at again, neither.
        Sanctum::actingAs($this->user);
        $this->travel(1)->days();
        $this->putJson(self::FEEDBACK."/{$bad}/follow-up", ['done' => true, 'note' => 'Sent two.'])->assertOk()->assertJsonPath('data.followed_up_by', $sam->name)->assertJsonPath('data.follow_up_note', 'Sent two.');
        $this->putJson(self::FEEDBACK."/{$bad}/follow-up", ['done' => false])->assertOk()->assertJsonPath('message', 'Marked as not followed up.')->assertJsonPath('data.followed_up_at', null)->assertJsonPath('data.follow_up_note', null);

        // Another location's is neither seen nor changed, and seeing it is not changing it.
        Sanctum::actingAs($tina);
        $this->getJson(self::FEEDBACK)->assertOk()->assertJsonPath('pagination.total', 0);
        $this->getJson(self::FEEDBACK."/{$good}")->assertForbidden();
        $this->getJson(self::FEEDBACK.'/summary')->assertOk()->assertJsonPath('data.answers', 0)->assertJsonPath('data.sent', 0);
        $this->assertSame([['id' => $khulna, 'name' => 'Khulna']], $this->getJson(self::FEEDBACK.'/options')->assertOk()->json('data.locations'));
        Sanctum::actingAs($this->member(['marketing.feedback.view']));
        $this->getJson(self::FEEDBACK."/{$good}")->assertOk();
        $this->putJson(self::FEEDBACK."/{$bad}/follow-up", ['done' => true])->assertForbidden();
        Sanctum::actingAs($omar);
        $this->getJson(self::FEEDBACK)->assertForbidden();

        // One without a name says so, and names no sale.
        Sanctum::actingAs($this->user);
        $this->answered($this->karim, ['nps' => '3', 'anonymous' => '1'], $this->sale($this->karim, ['location_id' => $dhaka]));
        $notice = $told()->last();
        $this->assertSame(['Negative feedback from someone who left out their name', 'A sale - 3 of 10 to recommend'], [$notice->title, $notice->body]);
    }

    public function test_the_scores_the_response_rate_and_the_list_follow_their_filters(): void
    {
        $this->getJson(self::FEEDBACK.'/summary')->assertOk()->assertJsonPath('data', [
            'answers' => 0, 'anonymous' => 0, 'moods' => ['positive' => 0, 'neutral' => 0, 'negative' => 0], 'to_follow_up' => 0, 'sent' => 0, 'answered' => 0, 'response_rate' => null,
            'rating' => ['average' => null, 'count' => 0, 'stars' => [0, 0, 0, 0, 0]], 'csat' => ['score' => null, 'count' => 0],
            'nps'    => ['score' => null, 'count' => 0, 'promoters' => 0, 'passives' => 0, 'detractors' => 0],
        ]);

        $second = $this->template(['name' => 'Second']);
        foreach ([
            ['Rina Akter', ['rating' => '5', 'csat' => '5', 'nps' => '10', 'comment' => 'Lovely mugs']],
            ['Tina Das', ['rating' => '4', 'csat' => '3', 'nps' => '8']],
            ['Mina Khan', ['rating' => '2', 'nps' => '6', 'may_contact' => '0']],
            ['Omar Faruk', ['nps' => '9', 'anonymous' => '1']],
        ] as [$name, $answer]) {
            $this->answered($this->person($name), $answer);
        }
        $this->ask($this->template, $this->karim)->assertCreated();
        // The day after, with the other template.
        $this->travelTo('2026-12-23 06:00:00');
        $this->answered($this->person('Salma Begum'), ['csat' => '4', 'may_contact' => '1'], template: $second);

        $this->getJson(self::FEEDBACK.'/summary')->assertOk()->assertJsonPath('data', [
            'answers' => 5, 'anonymous' => 1, 'moods' => ['positive' => 3, 'neutral' => 1, 'negative' => 1], 'to_follow_up' => 1,
            // Five of six answered: 83%.
            'sent' => 6, 'answered' => 5, 'response_rate' => 83,
            // (5 + 4 + 2) / 3; two of three satisfied; two promoters less one detractor of four.
            'rating' => ['average' => '3.7', 'count' => 3, 'stars' => [0, 1, 0, 1, 1]], 'csat' => ['score' => 67, 'count' => 3],
            'nps'    => ['score' => 25, 'count' => 4, 'promoters' => 2, 'passives' => 1, 'detractors' => 1],
        ]);

        // By day - the business's own: half past eleven at night there is still the 22nd - and by template.
        $day = $this->getJson(self::FEEDBACK.'/summary?from=2026-12-23&to=2026-12-23')->assertOk()->json('data');
        $this->assertSame([1, 1, 1, 100], [$day['answers'], $day['sent'], $day['answered'], $day['response_rate']]);
        $day = $this->getJson(self::FEEDBACK."/summary?to=2026-12-22&template_id={$this->template}")->assertOk()->json('data');
        $this->assertSame([4, 5, 4, 80], [$day['answers'], $day['sent'], $day['answered'], $day['response_rate']]);
        $this->getJson(self::FEEDBACK.'/summary?from=2026-12-23&to=2026-12-22')->assertUnprocessable()->assertJsonPath('errors.to.0', 'The last day cannot be before the first.');

        // The list, the latest first, narrowed the same way and by its words.
        $this->getJson(self::FEEDBACK)->assertOk()->assertJsonPath('data.0.contact.name', 'Salma Begum')->assertJsonPath('data.0.template', 'Second')->assertJsonPath('data.0.answered_on', '2026-12-23');
        foreach (['mood=negative' => 1, 'mood=positive' => 3, 'from=2026-12-23' => 1, 'to=2026-12-22' => 4, "template_id={$second}" => 1, 'about=business' => 5, 'about=sale' => 0, 'search=lovely' => 1, 'search=mina' => 1, 'follow_up=waiting' => 1] as $query => $count) {
            $this->assertSame($count, $this->getJson(self::FEEDBACK."?{$query}")->assertOk()->json('pagination.total'), $query);
        }
        $this->getJson(self::FEEDBACK.'?mood=cross')->assertUnprocessable();
        $this->assertSame(['After a Sale', 'Second'], array_column($this->getJson(self::FEEDBACK.'/options')->json('data.templates'), 'name'));

        // Another business sees none of it.
        $this->signIn();
        $this->getJson(self::FEEDBACK)->assertForbidden();
    }

    public function test_feedback_follows_its_contact_and_keeps_what_it_needs(): void
    {
        $answer = $this->answered($this->karim, ['rating' => '3']);
        $rina   = $this->person('Rina Akter');
        $asked  = $this->ask($this->template, $rina)->json('data.id');

        // Neither one asked nor one who answered is deleted, nor the purpose, nor the template.
        foreach ([$this->karim, $rina] as $contact) {
            $this->deleteJson("/api/v1/contacts/{$contact}")->assertStatus(409)->assertJsonPath('message', 'This contact was asked for feedback, so it cannot be deleted. Deactivate it instead.');
        }
        $this->deleteJson("/api/v1/business-settings/marketing/purposes/{$this->purpose()}")->assertStatus(409);
        $own = $this->postJson('/api/v1/business-settings/marketing/purposes', ['name' => 'After Sales Care'])->assertCreated()->json('data.id');
        $this->template(['name' => 'Care', 'purpose_id' => $own]);
        $this->deleteJson("/api/v1/business-settings/marketing/purposes/{$own}")->assertStatus(409)->assertJsonPath('message', 'A feedback template keeps to this purpose, so it stays. Switch it off instead.');
        $this->deleteJson(self::TEMPLATES."/{$this->template}")->assertStatus(409)->assertJsonPath('message', 'Customers were asked with it, so it stays. Turn it off instead.');

        // Merged, their feedback goes with them.
        $salma = $this->person('Salma Begum');
        $preview = $this->getJson("/api/v1/contacts/{$salma}/merge?merged_id={$this->karim}");
        $preview->assertOk()->assertJsonPath('data.moving.feedback_requests', 1);
        $this->postJson("/api/v1/contacts/{$salma}/merge", ['merged_id' => $this->karim])->assertOk();
        $this->assertSame($salma, FeedbackAnswer::query()->findOrFail($answer)->contact_id);
        $this->assertSame([$salma, $rina], FeedbackRequest::query()->orderBy('id')->pluck('contact_id')->all());
        $this->assertSame($asked, FeedbackRequest::query()->max('id'));
    }
}
