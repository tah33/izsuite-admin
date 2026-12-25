<?php

namespace Tests\Feature;

use App\Models\Shared\ActivityLog;
use App\Models\Shared\UserNotification;
use App\Models\User\FeedbackAnswer;
use App\Models\User\FeedbackLink;
use App\Models\User\FeedbackTemplate;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Support\FeatureCatalog;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\AsksForFeedback;
use Tests\Concerns\HoldsFeaturesBack;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 21 Phase I2a: feedback templates' own links (21.29) - kept in Settings,
 * each with an address for a receipt or a QR code at the counter - and their
 * page, answered by whoever opens it: with a name or without, once a browser
 * a day, while the link, its template and Marketing are on; and those answers
 * in the list, the scores and the follow-ups.
 */
class MarketingFeedbackLinksTest extends TestCase
{
    use AsksForFeedback;
    use HoldsFeaturesBack;
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const LINKS = '/api/v1/business-settings/marketing/feedback-links';

    private User $user;

    private Workspace $business;

    private int $template;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->seed(RoleSeeder::class);
        $this->offerSalesLite();
        $this->offerPlansWithRoom();
        // Half past eleven at night in Dhaka.
        $this->travelTo('2026-12-22 17:30:00');
        $this->user     = $this->signIn(User::factory()->create(['first_name' => 'Nadia', 'last_name' => 'Karim']));
        $this->business = $this->businessOf($this->user);
        $this->turnMarketingOn();
        $this->template = $this->template();
    }

    private function location(string $name): int
    {
        return $this->business->locations()->create(['user_id' => $this->user->id, 'name' => $name, 'code' => strtoupper(substr($name, 0, 3))])->id;
    }

    /** What the form sends for a link at the counter, for the whole business - but for $fields. */
    private function linkFields(array $fields = []): array
    {
        return ['name' => 'At the counter', 'template_id' => $this->template, 'location_id' => null, 'is_active' => true, ...$fields];
    }

    /** A link added: its id, and its page's path. */
    private function added(array $fields = []): array
    {
        $link = $this->postJson(self::LINKS, $this->linkFields($fields))->assertCreated()->json('data');

        return [$link['id'], str_replace(rtrim((string) config('app.url'), '/'), '', $link['address'])];
    }

    /** $answer given on the page at $path, by someone else each time: a browser that has not been there. */
    private function given(string $path, array $answer): FeedbackAnswer
    {
        $this->post($path, $answer)->assertOk()->assertSee('Thank you')->assertCookie('feedback_'.basename($path), '1');

        return FeedbackAnswer::query()->orderByDesc('id')->first();
    }

    public function test_a_link_is_added_changed_turned_off_and_deleted_unless_answered(): void
    {
        $dhaka = $this->location('Dhaka');
        $link  = $this->postJson(self::LINKS, $this->linkFields(['name' => ' At the counter ', 'location_id' => $dhaka]))->assertCreated()
            ->assertJsonPath('message', 'Feedback link added.')->assertJsonPath('data.name', 'At the counter')
            ->assertJsonPath('data.template', ['id' => $this->template, 'name' => 'After a Sale', 'is_active' => true])
            ->assertJsonPath('data.location', ['id' => $dhaka, 'name' => 'Dhaka'])->assertJsonPath('data.is_active', true)->assertJsonPath('data.answers_count', 0)->json('data');
        $code = FeedbackLink::query()->sole()->code;
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{16}$/', $code);
        $this->assertSame(rtrim((string) config('app.url'), '/')."/feedback/l/{$code}", $link['address']);
        $this->assertTrue(ActivityLog::query()->where('description', 'Added the feedback link "At the counter"')->exists());

        // Its address stays whatever else changes: it may be printed.
        $this->putJson(self::LINKS."/{$link['id']}", $this->linkFields(['name' => 'On the receipt', 'is_active' => false]))->assertOk()
            ->assertJsonPath('message', 'Feedback link saved.')->assertJsonPath('data.address', $link['address'])->assertJsonPath('data.location', null)->assertJsonPath('data.is_active', false);
        $this->assertTrue(ActivityLog::query()->where('description', 'Updated the feedback link "On the receipt"')->exists());

        // By name, those turned off last.
        [$zebra, $path] = $this->added(['name' => 'Zebra crossing']);
        $this->assertSame(['Zebra crossing', 'On the receipt'], array_column($this->getJson(self::LINKS)->assertOk()->json('data'), 'name'));

        // A template a link asks with stays; so does a link that feedback came through.
        $this->deleteJson(self::TEMPLATES."/{$this->template}")->assertStatus(409)
            ->assertJsonPath('message', 'Its link "On the receipt" asks with it. Delete that link first, or turn the template off instead.');
        $this->given($path, ['rating' => '5']);
        $this->assertSame(1, $this->getJson(self::LINKS)->json('data.0.answers_count'));
        $this->deleteJson(self::LINKS."/{$zebra}")->assertStatus(409)->assertJsonPath('message', 'Feedback came through it, so it stays. Turn it off instead.');
        $this->deleteJson(self::LINKS."/{$link['id']}")->assertOk()->assertJsonPath('message', 'Feedback link deleted.');
        $this->assertTrue(ActivityLog::query()->where('description', 'Deleted the feedback link "On the receipt"')->exists());
        $this->get("/feedback/l/{$code}")->assertStatus(410);
        $this->deleteJson(self::LINKS."/{$link['id']}")->assertNotFound();
        $this->deleteJson(self::TEMPLATES."/{$this->template}")->assertStatus(409)->assertJsonPath('message', 'Customers were asked with it, so it stays. Turn it off instead.');
    }

    public function test_what_a_link_needs_is_said(): void
    {
        $this->postJson(self::LINKS, [])->assertUnprocessable()->assertJsonValidationErrors([
            'name' => 'Say where the link goes, such as "At the counter".', 'template_id' => 'Choose the feedback template it asks with.', 'is_active',
        ]);

        [$id]   = $this->added();
        $off    = $this->template(['name' => 'Off', 'is_active' => false]);
        $dhaka  = $this->location('Dhaka');
        $closed = $this->location('Khulna');
        $this->business->locations()->whereKey($closed)->update(['is_active' => false]);

        foreach ([
            [['name' => 'AT THE counter'], 'name', 'Another feedback link is called AT THE counter.'],
            [['name' => str_repeat('a', 101)], 'name', 'A link\'s name can be at most 100 characters.'],
            [['template_id' => 999], 'template_id', 'Choose one of your feedback templates that is on.'],
            [['template_id' => $off], 'template_id', 'Choose one of your feedback templates that is on.'],
            [['location_id' => 999], 'location_id', 'Choose one of your locations that is switched on.'],
            [['location_id' => $closed], 'location_id', 'Choose one of your locations that is switched on.'],
        ] as [$fields, $field, $why]) {
            $this->postJson(self::LINKS, $this->linkFields(['name' => 'Another', ...$fields]))->assertUnprocessable()->assertJsonValidationErrors([$field => $why]);
        }

        // Its own name is its to keep; a template and a location turned off since stay with the link that has them.
        $this->putJson(self::LINKS."/{$id}", $this->linkFields(['location_id' => $dhaka]))->assertOk();
        $this->business->locations()->whereKey($dhaka)->update(['is_active' => false]);
        FeedbackTemplate::query()->whereKey($this->template)->update(['is_active' => false]);
        $this->putJson(self::LINKS."/{$id}", $this->linkFields(['name' => 'By the door', 'location_id' => $dhaka]))->assertOk()->assertJsonPath('data.template.is_active', false);
        FeedbackTemplate::query()->whereKey($this->template)->update(['is_active' => true]);

        // Up to fifty.
        foreach (range(2, FeedbackLink::MAX_LINKS) as $n) {
            FeedbackLink::query()->create([...$this->linkFields(['name' => "Link {$n}"]), 'workspace_id' => $this->business->id, 'code' => str_pad((string) $n, 16, 'x')]);
        }
        $this->postJson(self::LINKS, $this->linkFields(['name' => 'One more']))->assertUnprocessable()
            ->assertJsonPath('errors.name.0', 'A business has up to 50 feedback links: delete one no one used first.');
    }

    public function test_whoever_opens_it_gives_feedback_with_a_name_or_without(): void
    {
        $dhaka       = $this->location('Dhaka');
        [$id, $path] = $this->added(['location_id' => $dhaka]);
        $sam         = $this->member(['marketing.feedback.view'], [$dhaka]);
        $this->member(['marketing.feedback.view'], [$this->location('Khulna')]);
        $this->app['auth']->forgetGuards();

        // The template's questions, about the business - and who they are, if they say.
        $page = $this->get($path)->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow')->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertSee('Rahman Shop would like your feedback.')->assertSee('How would you rate it?')->assertSee('What would you like to tell us?')
            ->assertSee('Your name')->assertSee('Your e-mail or phone')->assertSee('without your name unless you give it')->assertSee('name="_token"', false)
            ->assertDontSee('May we contact you about it?')->assertDontSee('Leave out my name');
        $this->assertStringContainsString("frame-ancestors 'none'", $page->headers->get('Content-Security-Policy'));
        $this->assertStringNotContainsString('<script', $page->getContent());

        // Nothing answered, or what cannot be: back to the page, saying so.
        $this->post($path, ['name' => 'Rina'])->assertRedirect($path)->assertSessionHasErrors(['answers' => 'Answer at least one question.']);
        $this->post($path, ['rating' => 6, 'contact' => 'call me', 'name' => str_repeat('a', 151)])->assertRedirect($path)->assertSessionHasErrors([
            'rating' => 'Choose from 1 to 5 stars.', 'contact' => 'Enter an e-mail address or a phone number, or leave it empty.', 'name' => 'A name can be at most 150 characters.',
        ]);
        // A program that fills in what people do not see is thanked, and not kept.
        $this->post($path, ['rating' => '1', 'website' => 'https://spam.test'])->assertOk()->assertSee('Thank you');
        $this->assertSame(0, FeedbackAnswer::query()->count());

        // Without a name: its day alone, at the link's location, and nobody's in the log.
        $answer = $this->given($path, ['rating' => '5', 'may_contact' => '1']);
        $this->assertSame(['link', $id, true, null, null, null, 'business', $dhaka, null, 'positive', '2026-12-22'], [
            $answer->source, $answer->link_id, $answer->is_anonymous, $answer->contact_id, $answer->given_name, $answer->given_contact,
            $answer->about, $answer->location_id, $answer->may_contact, $answer->mood, $answer->answered_on->toDateString(),
        ]);
        $this->assertFalse(ActivityLog::query()->where('description', 'like', '%gave feedback%')->exists());

        // With one, and a way to reach them - as they typed them, no contact of the business's.
        $this->person('Rina Akter');
        $answer = $this->given($path, ['rating' => '2', 'comment' => 'Slow today.', 'name' => ' Rina Akter ', 'contact' => ' rina@example.test ']);
        $this->assertSame([false, null, 'Rina Akter', 'rina@example.test', true, true], [$answer->is_anonymous, $answer->contact_id, $answer->given_name, $answer->given_contact, $answer->may_contact, $answer->wantsFollowUp()]);
        $this->assertTrue(ActivityLog::query()->where('description', 'Rina Akter gave feedback through the link "At the counter": 2 of 5 stars')->exists());

        // A bad one is told to those who see it at the link's location, and says which link; from a phone number alone, by it.
        $this->given($path, ['nps' => '0', 'contact' => '+880 1711-000 000']);
        $told = UserNotification::query()->where('trigger', 'feedback.negative')->orderBy('id')->get();
        $this->assertSame([$sam->id], $told->pluck('user_id')->unique()->values()->all());
        $this->assertSame(['Negative feedback from Rina Akter', 'Negative feedback from +880 1711-000 000'], $told->pluck('title')->all());
        $this->assertSame('Through At the counter - 2 of 5 stars - "Slow today."', $told[0]->body);

        // Where the template does not ask whether they may be contacted, no way to reach them is asked or kept.
        Sanctum::actingAs($this->user);
        [, $plain] = $this->added(['name' => 'Plain', 'template_id' => $this->template(['name' => 'Plain', 'questions' => ['rating']])]);
        $this->app['auth']->forgetGuards();
        $this->get($plain)->assertSee('Your name')->assertDontSee('Your e-mail or phone');
        $answer = $this->given($plain, ['rating' => '4', 'comment' => 'Not asked', 'contact' => 'rina@example.test']);
        $this->assertSame([true, null, null], [$answer->is_anonymous, $answer->given_contact, $answer->comment]);
    }

    public function test_its_page_takes_an_answer_a_browser_a_day_and_closes_with_what_it_needs(): void
    {
        [$id, $path] = $this->added();
        $cookie      = 'feedback_'.basename($path);

        // A browser that answered is remembered for a day.
        $kept = $this->post($path, ['rating' => '4'])->assertOk()->getCookie($cookie);
        $this->assertSame([now()->addDay()->getTimestamp(), $path, true], [$kept->getExpiresTime(), $kept->getPath(), $kept->isHttpOnly()]);
        $this->withCookie($cookie, '1')->get($path)->assertOk()->assertSee('You answered it already')->assertSee('You can give it again tomorrow.')->assertDontSee('How would you rate it?');
        $this->post($path, ['rating' => '1'])->assertOk()->assertSee('You answered it already');
        $this->assertSame([4], FeedbackAnswer::query()->pluck('rating')->all());
        $this->defaultCookies = [];

        // Closed while the link, its template, feedback or Marketing is off - what is sent then is not kept.
        $closed = function () use ($path) {
            $this->get($path)->assertStatus(410)->assertHeader('X-Robots-Tag', 'noindex, nofollow')->assertDontSee('Rahman Shop');
            $this->post($path, ['rating' => '1'])->assertStatus(410);
            $this->assertSame(1, FeedbackAnswer::query()->count());
        };
        $this->putJson(self::LINKS."/{$id}", $this->linkFields(['is_active' => false]))->assertOk();
        $closed();
        $this->putJson(self::LINKS."/{$id}", $this->linkFields())->assertOk();
        $this->putJson(self::TEMPLATES."/{$this->template}", $this->templateFields(['is_active' => false]))->assertOk();
        $closed();
        $this->putJson(self::TEMPLATES."/{$this->template}", $this->templateFields())->assertOk();
        $this->holdBack(FeatureCatalog::FEEDBACK);
        $closed();
        $this->giveBack(FeatureCatalog::FEEDBACK);
        $this->get($path)->assertOk();
        $this->postJson('/api/v1/apps/marketing/deactivate')->assertOk();
        $closed();

        // One never made, or of another shape, is no page.
        $this->get('/feedback/l/'.str_repeat('a', 16))->assertStatus(410);
        $this->get('/feedback/l/short')->assertNotFound();
    }

    public function test_its_answers_are_listed_scored_and_followed_up(): void
    {
        $dhaka     = $this->location('Dhaka');
        $khulna    = $this->location('Khulna');
        [, $here]  = $this->added(['location_id' => $dhaka]);
        [, $there] = $this->added(['name' => 'By the door', 'location_id' => $khulna]);
        $karim     = $this->person('Karim Rahman');
        $this->assertTrue($this->getJson(self::FEEDBACK.'/options')->assertOk()->json('data.links'));

        $this->given($here, ['rating' => '1', 'name' => 'Rina Akter', 'contact' => '01711000000']);
        $rina = FeedbackAnswer::query()->max('id');
        $this->given($there, ['rating' => '5']);
        $this->post($this->linkFor($this->template, $karim), ['rating' => '3'])->assertOk();

        // Each says who gave it and what it came through; narrowed by it, and by what they said of themselves.
        $list = $this->getJson(self::FEEDBACK)->assertOk()->assertJsonPath('pagination.total', 3)->json('data');
        $this->assertSame([[null, 'request', null], [null, 'link', 'By the door'], ['Rina Akter', 'link', 'At the counter']], array_map(fn ($row) => [$row['given_name'], $row['source'], $row['link']], $list));
        foreach (['source=link' => 2, 'source=request' => 1, 'search=RINA' => 1, 'search=01711' => 1, 'follow_up=waiting' => 1] as $query => $count) {
            $this->assertSame($count, $this->getJson(self::FEEDBACK."?{$query}")->assertOk()->json('pagination.total'), $query);
        }
        $this->getJson(self::FEEDBACK.'?source=letter')->assertUnprocessable();
        $this->getJson(self::FEEDBACK."/{$rina}")->assertOk()->assertJsonPath('data.given', ['name' => 'Rina Akter', 'contact' => '01711000000'])
            ->assertJsonPath('data.link', 'At the counter')->assertJsonPath('data.contact', null)->assertJsonPath('data.wants_follow_up', true);

        // In the scores with the others - but no one was asked through a link, so it has no part in the response rate.
        $all = $this->getJson(self::FEEDBACK.'/summary')->assertOk()->json('data');
        $this->assertSame([3, 1, 1, 1, 1, 100, '3.0'], [$all['answers'], $all['anonymous'], $all['to_follow_up'], $all['sent'], $all['answered'], $all['response_rate'], $all['rating']['average']]);
        $links = $this->getJson(self::FEEDBACK.'/summary?source=link')->assertOk()->json('data');
        $this->assertSame([2, 0, null], [$links['answers'], $links['sent'], $links['response_rate']]);

        // Followed up as a customer's is.
        $this->putJson(self::FEEDBACK."/{$rina}/follow-up", ['done' => true, 'note' => 'Called back.'])->assertOk()->assertJsonPath('data.wants_follow_up', false);
        $this->assertSame(0, $this->getJson(self::FEEDBACK.'/summary')->json('data.to_follow_up'));

        // A member sees those of their locations' links alone.
        Sanctum::actingAs($this->member(['marketing.feedback.view'], [$khulna]));
        $this->assertSame(['By the door'], array_column($this->getJson(self::FEEDBACK)->assertOk()->json('data'), 'link'));
        $this->getJson(self::FEEDBACK."/{$rina}")->assertForbidden();
    }

    public function test_only_those_who_manage_marketing_s_settings_change_them(): void
    {
        [$id, $path] = $this->added();

        Sanctum::actingAs($this->member(['marketing.feedback.ask', 'marketing.feedback.view']));
        $this->getJson(self::LINKS)->assertForbidden();
        $this->postJson(self::LINKS, $this->linkFields(['name' => 'Another']))->assertForbidden();
        $this->putJson(self::LINKS."/{$id}", $this->linkFields())->assertForbidden();
        $this->deleteJson(self::LINKS."/{$id}")->assertForbidden();
        Sanctum::actingAs($this->member(['marketing.settings.manage']));
        $this->putJson(self::LINKS."/{$id}", $this->linkFields(['name' => 'By the door']))->assertOk();

        // Marketing off, they are read, not changed; another business has none of them, nor its templates.
        Sanctum::actingAs($this->user);
        $this->postJson('/api/v1/apps/marketing/deactivate')->assertOk();
        $this->getJson(self::LINKS)->assertOk()->assertJsonPath('data.0.name', 'By the door');
        $this->putJson(self::LINKS."/{$id}", $this->linkFields())->assertForbidden();
        $this->postJson('/api/v1/apps/marketing/activate')->assertOk();

        $theirs = $this->template;
        $this->user     = $this->signIn();
        $this->business = $this->businessOf($this->user);
        $this->postJson('/api/v1/apps/marketing/activate')->assertOk();
        $this->getJson(self::LINKS)->assertOk()->assertJsonPath('data', []);
        $this->putJson(self::LINKS."/{$id}", $this->linkFields())->assertNotFound();
        $this->postJson(self::LINKS, $this->linkFields(['template_id' => $theirs]))->assertUnprocessable()->assertJsonValidationErrors(['template_id']);
    }
}
