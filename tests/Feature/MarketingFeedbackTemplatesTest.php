<?php

namespace Tests\Feature;

use App\Models\Shared\ActivityLog;
use App\Models\User\FeedbackTemplate;
use App\Models\User\User;
use App\Models\User\Workspace;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\AsksForFeedback;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/** Doc 21 Phase I1a: the feedback templates in Settings (21.31) - what customers are asked, how, and for how long. */
class MarketingFeedbackTemplatesTest extends TestCase
{
    use AsksForFeedback;
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private User $user;

    private Workspace $business;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->seed(RoleSeeder::class);
        $this->offerSalesLite();
        $this->travelTo('2026-12-22 06:00:00');
        $this->user     = $this->signIn();
        $this->business = $this->businessOf($this->user);
        $this->turnMarketingOn();
    }

    public function test_a_template_is_added_changed_turned_off_and_deleted_unless_used(): void
    {
        $id = $this->postJson(self::TEMPLATES, $this->templateFields(['name' => ' After a Sale ', 'questions' => ['comment', 'rating']]))->assertCreated()
            ->assertJsonPath('message', 'Feedback template added.')
            ->assertJsonPath('data.name', 'After a Sale')->assertJsonPath('data.questions', ['rating', 'comment'])->assertJsonPath('data.is_active', true)->assertJsonPath('data.requests_count', 0)
            ->assertJsonMissingPath('data.message')->json('data.id');
        $this->assertTrue(ActivityLog::query()->where('description', 'Added the feedback template "After a Sale"')->exists());

        // In full for its form; the list says what it shows.
        $this->getJson(self::TEMPLATES."/{$id}")->assertOk()->assertJsonPath('data', [
            'id' => $id, ...$this->templateFields(['questions' => ['rating', 'comment']]),
        ]);
        $this->template(['name' => 'Another']);
        $this->assertSame(['After a Sale', 'Another'], array_column($this->getJson(self::TEMPLATES)->assertOk()->json('data'), 'name'));

        $this->putJson(self::TEMPLATES."/{$id}", $this->templateFields(['name' => 'After a Visit', 'is_active' => false, 'thanks' => ' Thanks a lot. ', 'valid_days' => 14]))->assertOk()->assertJsonPath('message', 'Feedback template saved.');
        $this->getJson(self::TEMPLATES."/{$id}")->assertJsonPath('data.thanks', 'Thanks a lot.')->assertJsonPath('data.valid_days', 14);
        // Those turned off come last.
        $this->assertSame(['Another', 'After a Visit'], array_column($this->getJson(self::TEMPLATES)->json('data'), 'name'));
        $this->assertTrue(ActivityLog::query()->where('description', 'Updated the feedback template "After a Visit"')->exists());

        $this->deleteJson(self::TEMPLATES."/{$id}")->assertOk()->assertJsonPath('message', 'Feedback template deleted.');
        $this->getJson(self::TEMPLATES."/{$id}")->assertNotFound();
    }

    public function test_what_a_template_needs_is_said(): void
    {
        $this->postJson(self::TEMPLATES, [])->assertUnprocessable()->assertJsonValidationErrors([
            'name' => 'Give the template a name.', 'subject' => "Enter the e-mail's subject.", 'message' => "Write the e-mail's message.", 'questions' => 'Choose at least one question.',
            'purpose_id' => 'Choose the consent purpose it keeps to.', 'valid_days' => 'Enter how many days its link works.',
        ]);

        $this->template();
        foreach ([
            [['name' => 'AFTER a sale'], 'name', 'Another feedback template is called AFTER a sale.'],
            // Whether they may be contacted is no feedback by itself.
            [['questions' => ['follow_up']], 'questions', 'Ask for a rating, satisfaction, how likely they are to recommend you or a comment too.'],
            [['questions' => []], 'questions', 'Choose at least one question.'],
            [['questions' => ['colour']], 'questions.0', 'Choose among the questions offered.'],
            [['subject' => 'Hello {{last_name}}'], 'subject', '{{last_name}} is not a variable. Use {{first_name}}, {{name}}, {{business_name}}, {{about}}.'],
            [['message' => 'Hello {{city}}'], 'message', '{{city}} is not a variable. Use {{first_name}}, {{name}}, {{business_name}}, {{about}}.'],
            [['subject' => "Two\nlines"], 'subject', 'The subject is one line.'],
            [['purpose_id' => 999], 'purpose_id', 'Choose one of your consent purposes that is on.'],
            [['valid_days' => 0], 'valid_days', 'Its link works for at least a day.'],
            [['valid_days' => 366], 'valid_days', 'Its link works for up to 365 days.'],
            [['thanks' => str_repeat('a', 501)], 'thanks', 'The thank-you can be at most 500 characters.'],
        ] as [$fields, $field, $why]) {
            $this->postJson(self::TEMPLATES, $this->templateFields(['name' => 'Another', ...$fields]))->assertUnprocessable()->assertJsonValidationErrors([$field => $why]);
        }

        // A purpose switched off since stays with the template that has it, and is not chosen for another.
        $id      = $this->template(['name' => 'Another']);
        $purpose = $this->purpose();
        $this->putJson("/api/v1/business-settings/marketing/purposes/{$purpose}", ['name' => 'Feedback and Surveys', 'is_active' => false])->assertOk();
        $this->putJson(self::TEMPLATES."/{$id}", $this->templateFields(['name' => 'Another', 'valid_days' => 7]))->assertOk();
        $this->postJson(self::TEMPLATES, $this->templateFields(['name' => 'Third']))->assertUnprocessable()->assertJsonValidationErrors(['purpose_id']);

        // Up to thirty.
        foreach (range(FeedbackTemplate::query()->count() + 1, FeedbackTemplate::MAX_TEMPLATES) as $n) {
            FeedbackTemplate::query()->create(['workspace_id' => $this->business->id, ...$this->templateFields(['name' => "Template {$n}"])]);
        }
        $this->postJson(self::TEMPLATES, $this->templateFields(['name' => 'One more', 'purpose_id' => $this->purpose('Newsletters')]))->assertUnprocessable()
            ->assertJsonPath('errors.name.0', 'A business has up to 30 feedback templates: delete one you never used first.');
    }

    public function test_only_those_who_manage_marketing_s_settings_change_them(): void
    {
        $id = $this->template();

        Sanctum::actingAs($this->member(['marketing.feedback.ask']));
        $this->getJson(self::TEMPLATES)->assertForbidden();
        $this->putJson(self::TEMPLATES."/{$id}", $this->templateFields())->assertForbidden();
        Sanctum::actingAs($this->member(['marketing.settings.manage']));
        $this->getJson(self::TEMPLATES)->assertOk();
        $this->putJson(self::TEMPLATES."/{$id}", $this->templateFields(['name' => 'Changed']))->assertOk();

        // Another business has none of them; Marketing off, they are read, not changed.
        Sanctum::actingAs($this->user);
        $this->postJson('/api/v1/apps/marketing/deactivate')->assertOk();
        $this->getJson(self::TEMPLATES)->assertOk()->assertJsonPath('data.0.name', 'Changed');
        $this->deleteJson(self::TEMPLATES."/{$id}")->assertForbidden();
        $this->signIn();
        $this->getJson(self::TEMPLATES."/{$id}")->assertForbidden();
    }
}
