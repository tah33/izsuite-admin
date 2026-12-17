<?php

namespace Tests\Feature;

use App\Models\Admin\Language;
use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
use App\Models\User\MarketingCampaign;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Models\User\WorkspaceMember;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 21 Phase E1: engagement journeys (21.19) drafted, checked, made
 * active - each e-mail step given a campaign of its own, off the Campaigns
 * list - paused, resumed, completed, archived and deleted; under the
 * permissions; paused with Marketing turned off (21.37).
 */
class MarketingJourneysTest extends TestCase
{
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const JOURNEYS = '/api/v1/marketing/journeys';

    private const LETTER = '<p>Hello {{first_name}}.</p>';

    private User $user;

    private Workspace $business;

    private int $newsletters;

    private int $template;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->offerSalesLite();
        Application::create(['app_key' => 'marketing', 'name' => 'Marketing', 'family_key' => 'marketing', 'edition' => 'full', 'category_id' => Application::sole()->category_id, 'sort_order' => 60, 'is_active' => true])
            ->packages()->attach(Package::pluck('id'));
        Language::create(['name' => 'English', 'code' => 'en', 'native_name' => 'English', 'is_default' => true, 'is_active' => true]);

        $this->travelTo(Carbon::parse('2026-11-20 06:00:00', 'UTC'));
        $this->user     = $this->signIn(User::factory()->create(['first_name' => 'Nadia', 'last_name' => 'Karim', 'email' => 'nadia@main.test']));
        $this->business = $this->businessOf($this->user);
        $this->business->businessSetting()->create([
            'user_id' => $this->user->id, 'business_name' => 'Main Business', 'language' => 'en', 'country' => 'BD', 'state' => 'Dhaka', 'email' => 'hello@main.test',
            'city'    => 'Dhaka', 'zip_code' => '1207', 'address_line_1' => 'Road 1', 'timezone' => 'Asia/Dhaka', 'stock_accounting_method' => 'fifo',
        ]);
        $this->postJson('/api/v1/apps/marketing/activate')->assertOk();
        $this->newsletters = collect($this->getJson('/api/v1/marketing/campaigns/options')->assertOk()->json('data.purposes'))->firstWhere('name', 'Newsletters')['id'];
        $this->template    = $this->postJson('/api/v1/marketing/templates', ['name' => 'Welcome Letter', 'default_language' => 'en', 'status' => 'active', 'subject' => 'Welcome, {{first_name}}', 'content' => self::LETTER])
            ->assertCreated()->json('data.id');
    }

    /** An e-mail, a wait of two days, a click checked, and another e-mail - of $template. */
    private function steps(?int $template = null): array
    {
        $email = ['kind' => 'email', 'template_id' => $template ?? $this->template, 'consent_purpose_id' => $this->newsletters];

        return [$email, ['kind' => 'wait', 'wait_amount' => 2, 'wait_unit' => 'days'], ['kind' => 'condition', 'condition' => 'clicked'], $email];
    }

    /** A member of the business with a role of $permissions. */
    private function member(array $permissions): User
    {
        $user = User::factory()->create();
        $role = $this->business->roles()->create(['name' => 'Role '.$user->id, 'permissions' => $permissions]);
        $this->business->members()->create(['user_id' => $user->id, 'status' => 'active', 'role_id' => $role->id, 'location_access' => WorkspaceMember::ALL_LOCATIONS]);

        return $user;
    }

    public function test_a_journey_is_drafted_checked_made_active_paused_resumed_completed_and_archived(): void
    {
        $options = $this->getJson(self::JOURNEYS.'/options')->assertOk();
        $this->assertSame(['Welcome Letter'], array_column($options->json('data.templates'), 'name'));
        $this->assertContains('Newsletters', array_column($options->json('data.purposes'), 'name'));
        $this->assertTrue($options->json('data.whole_business'));

        // What is refused, and why.
        $new = fn (array $steps, array $more = []) => $this->postJson(self::JOURNEYS, ['name' => 'Welcome', 'trigger' => 'new_contact', 'steps' => $steps, ...$more]);
        $this->postJson(self::JOURNEYS, [])->assertUnprocessable()->assertJsonValidationErrors(['name' => 'Give the journey a name.', 'trigger' => 'Choose what enters a contact into it.']);
        $this->postJson(self::JOURNEYS, ['name' => 'Win Back', 'trigger' => 'no_purchase'])->assertUnprocessable()
            ->assertJsonValidationErrors(['trigger_days' => 'Say how many days without a purchase enter a contact.']);
        $new([['kind' => 'condition', 'condition' => 'opened']])->assertUnprocessable()
            ->assertJsonValidationErrors(['steps.0.condition' => 'Put an e-mail before it: it looks at the e-mail before it.']);
        $new([$this->steps()[0], ['kind' => 'condition', 'condition' => 'opened']])->assertUnprocessable()
            ->assertJsonValidationErrors(['steps.1.condition' => 'Put a wait between it and the e-mail before it, for the e-mail to be opened first.']);
        $new([['kind' => 'wait']])->assertUnprocessable()->assertJsonValidationErrors(['steps.0.wait_amount' => 'Say how long to wait.', 'steps.0.wait_unit' => 'Choose hours or days.']);
        $new([['kind' => 'wait', 'wait_amount' => 400, 'wait_unit' => 'days']])->assertUnprocessable()->assertJsonValidationErrors(['steps.0.wait_amount' => 'Wait 365 days at most.']);
        $new([['kind' => 'email', 'template_id' => 999999, 'consent_purpose_id' => 999999]])->assertUnprocessable()->assertJsonValidationErrors([
            'steps.0.template_id'        => 'Choose one of your templates that is not inactive.',
            'steps.0.consent_purpose_id' => 'Choose one of your consent purposes that is switched on.',
        ]);
        $new([['kind' => 'condition', 'condition' => 'in_group']])->assertUnprocessable()->assertJsonValidationErrors(['steps.0.customer_group_id' => 'Choose the customer group.']);
        $new([['kind' => 'condition', 'condition' => 'has_tag']])->assertUnprocessable()->assertJsonValidationErrors(['steps.0.tag' => 'Say which tag.']);

        // A draft - No Purchase's days only for No Purchase - its e-mail waiting for what it sends.
        $id = $new([['kind' => 'email']], ['trigger_days' => 30])->assertCreated()->assertJsonPath('message', 'Journey added, as a draft.')
            ->assertJsonPath('data.status', 'draft')->assertJsonPath('data.trigger_days', null)->assertJsonPath('data.allow_reentry', false)->assertJsonPath('data.steps.0.kind', 'email')
            ->json('data.id');
        $this->postJson(self::JOURNEYS."/{$id}/activate")->assertUnprocessable()->assertJsonValidationErrors([
            'steps.0.template_id'        => 'Choose its template first.',
            'steps.0.consent_purpose_id' => 'Choose its consent purpose first.',
        ]);
        $this->putJson(self::JOURNEYS."/{$id}", ['steps' => [['kind' => 'wait', 'wait_amount' => 6, 'wait_unit' => 'hours']]])->assertOk();
        $this->postJson(self::JOURNEYS."/{$id}/activate")->assertUnprocessable()->assertJsonValidationErrors(['steps' => 'Add an e-mail to send first.']);

        $draftLetter = $this->postJson('/api/v1/marketing/templates', ['name' => 'Draft Letter', 'default_language' => 'en', 'status' => 'draft', 'subject' => 'Hi', 'content' => self::LETTER])->assertCreated()->json('data.id');
        $this->putJson(self::JOURNEYS."/{$id}", ['name' => 'Welcome Series', 'steps' => $this->steps($draftLetter), 'exit_condition' => 'purchase', 'notes' => ' For new customers. '])->assertOk()
            ->assertJsonPath('data.steps.1.wait_amount', 2)->assertJsonPath('data.steps.1.wait_unit', 'days')->assertJsonPath('data.steps.2.condition', 'clicked')
            ->assertJsonPath('data.steps.3.template', 'Draft Letter')->assertJsonPath('data.exit_condition', 'purchase')->assertJsonPath('data.notes', 'For new customers.');
        $this->postJson(self::JOURNEYS."/{$id}/activate")->assertUnprocessable()
            ->assertJsonValidationErrors(['steps.0.template_id' => 'Its template, Draft Letter, is a draft: make it active first.', 'steps.3.template_id' => 'Its template, Draft Letter, is a draft: make it active first.']);
        $this->putJson(self::JOURNEYS."/{$id}", ['steps' => $this->steps()])->assertOk();

        // Made active: what happens from now enters contacts.
        $this->postJson(self::JOURNEYS."/{$id}/activate")->assertOk()->assertJsonPath('message', 'Journey active: what happens from now enters contacts.')
            ->assertJsonPath('data.status', 'active')->assertJsonPath('data.checked_until', now()->toIso8601String())->assertJsonPath('data.steps.0.emails.sent', 0);

        // Each e-mail step sends through a campaign of its own - kept off the Campaigns list and pages.
        $campaigns = MarketingCampaign::query()->where('journey_id', $id)->orderBy('id')->get();
        $this->assertSame(['Welcome Series: E-mail 1', 'Welcome Series: E-mail 2'], $campaigns->pluck('name')->all());
        $this->assertSame([MarketingCampaign::DRAFT, MarketingCampaign::DRAFT], $campaigns->pluck('status')->all());
        $this->assertSame([$this->template, $this->template, $this->newsletters], [...$campaigns->pluck('template_id')->all(), $campaigns[0]->consent_purpose_id]);
        $this->assertSame($campaigns->pluck('id')->all(), DB::table('marketing_journey_steps')->where('journey_id', $id)->whereNotNull('campaign_id')->orderBy('position')->pluck('campaign_id')->all());
        $this->assertSame([], $this->getJson('/api/v1/marketing/campaigns')->assertOk()->json('data'));
        $this->getJson('/api/v1/marketing/campaigns/'.$campaigns[0]->id)->assertNotFound();

        // Active, only its name and notes change; it is kept, and so is the template it sends.
        $this->putJson(self::JOURNEYS."/{$id}", ['steps' => $this->steps()])->assertUnprocessable()->assertJsonValidationErrors(['steps' => 'It is Active: its steps no longer change.']);
        $this->putJson(self::JOURNEYS."/{$id}", ['trigger' => 'birthday'])->assertUnprocessable()->assertJsonValidationErrors(['trigger' => 'It is Active: this no longer changes.']);
        $this->putJson(self::JOURNEYS."/{$id}", ['name' => 'Welcome Journey', 'trigger' => 'new_contact', 'exit_condition' => 'purchase'])->assertOk()->assertJsonPath('data.name', 'Welcome Journey');
        $this->deleteJson(self::JOURNEYS."/{$id}")->assertUnprocessable()->assertJsonValidationErrors(['status' => 'It is Active: it is kept, with its history. Archive it instead.']);
        $this->deleteJson('/api/v1/marketing/templates/'.$this->template)->assertUnprocessable()
            ->assertJsonValidationErrors(['template' => 'Journey Welcome Journey sends this template: it is kept while the journey is. Make it inactive instead.']);
        $this->postJson(self::JOURNEYS."/{$id}/activate")->assertUnprocessable()->assertJsonValidationErrors(['status' => 'Only a draft is made active.']);
        $this->postJson(self::JOURNEYS."/{$id}/archive")->assertUnprocessable()->assertJsonValidationErrors(['status' => 'Complete it first: only a draft or a completed journey is archived.']);

        // Paused; resumed, what happened meanwhile not entering it; completed; archived, read only.
        $this->postJson(self::JOURNEYS."/{$id}/resume")->assertUnprocessable()->assertJsonValidationErrors(['status' => 'Only a paused journey is resumed.']);
        $this->postJson(self::JOURNEYS."/{$id}/pause")->assertOk()->assertJsonPath('message', 'Journey paused.')->assertJsonPath('data.status', 'paused');
        $this->travel(2)->hours();
        $this->postJson(self::JOURNEYS."/{$id}/resume")->assertOk()->assertJsonPath('data.status', 'active')->assertJsonPath('data.checked_until', now()->toIso8601String());
        $this->postJson(self::JOURNEYS."/{$id}/complete")->assertOk()->assertJsonPath('message', 'Journey completed: no one else enters it.')
            ->assertJsonPath('data.status', 'completed')->assertJsonPath('data.ended_at', now()->toIso8601String());
        $this->postJson(self::JOURNEYS."/{$id}/archive")->assertOk()->assertJsonPath('data.status', 'archived');
        $this->putJson(self::JOURNEYS."/{$id}", ['name' => 'Again'])->assertUnprocessable()->assertJsonValidationErrors(['status' => 'It is archived: it no longer changes.']);
        $this->deleteJson('/api/v1/marketing/templates/'.$this->template)->assertOk();

        // The list leaves the archived out unless they are asked for; a draft is deleted.
        $draft = $this->postJson(self::JOURNEYS, ['name' => 'Birthday Treat', 'trigger' => 'birthday', 'allow_reentry' => true])->assertCreated()->assertJsonPath('data.allow_reentry', true)->json('data.id');
        $listed = $this->getJson(self::JOURNEYS)->assertOk();
        $this->assertSame([['Birthday Treat', 'draft', 'birthday', 0, 0]], array_map(fn ($row) => [$row['name'], $row['status'], $row['trigger'], $row['in_progress'], $row['entered']], $listed->json('data')));
        $this->assertSame(['Welcome Journey'], array_column($this->getJson(self::JOURNEYS.'?status=archived')->assertOk()->json('data'), 'name'));
        $this->getJson(self::JOURNEYS.'?status=gone')->assertUnprocessable()->assertJsonValidationErrors(['status' => 'Choose one of the statuses listed.']);
        $this->deleteJson(self::JOURNEYS."/{$draft}")->assertOk()->assertJsonPath('message', 'Journey deleted.');
        $this->getJson(self::JOURNEYS."/{$draft}")->assertNotFound();

        $logged = ActivityLog::query()->pluck('description')->all();

        foreach (['Added journey Welcome', 'Made journey Welcome Series active', 'Changed journey Welcome Series', 'Paused journey Welcome Journey', 'Resumed journey Welcome Journey', 'Completed journey Welcome Journey', 'Archived journey Welcome Journey', 'Deleted journey Birthday Treat'] as $entry) {
            $this->assertContains($entry, $logged);
        }
    }

    public function test_journeys_are_seen_with_view_marketing_and_changed_with_manage_journeys(): void
    {
        $id      = $this->postJson(self::JOURNEYS, ['name' => 'Welcome', 'trigger' => 'new_contact', 'steps' => $this->steps()])->assertCreated()->json('data.id');
        $viewer  = $this->member(['marketing.marketing.view']);
        $manager = $this->member(['marketing.marketing.view', 'marketing.journeys.manage']);

        Sanctum::actingAs($viewer);
        $this->getJson(self::JOURNEYS)->assertOk()->assertJsonPath('data.0.name', 'Welcome');
        $this->getJson(self::JOURNEYS."/{$id}")->assertOk()->assertJsonPath('data.steps.2.condition', 'clicked');
        $this->getJson(self::JOURNEYS."/{$id}/enrolments")->assertOk()->assertJsonPath('data', []);
        $this->postJson(self::JOURNEYS, ['name' => 'Another', 'trigger' => 'new_contact'])->assertForbidden();
        $this->putJson(self::JOURNEYS."/{$id}", ['name' => 'Renamed'])->assertForbidden();
        $this->postJson(self::JOURNEYS."/{$id}/activate")->assertForbidden();
        $this->deleteJson(self::JOURNEYS."/{$id}")->assertForbidden();

        Sanctum::actingAs($manager);
        $this->postJson(self::JOURNEYS."/{$id}/activate")->assertOk()->assertJsonPath('data.status', 'active');
        $this->postJson(self::JOURNEYS."/{$id}/pause")->assertOk();
    }

    public function test_marketing_turned_off_pauses_the_active_journeys(): void
    {
        $active = $this->postJson(self::JOURNEYS, ['name' => 'Welcome', 'trigger' => 'new_contact', 'steps' => $this->steps()])->assertCreated()->json('data.id');
        $draft  = $this->postJson(self::JOURNEYS, ['name' => 'Later', 'trigger' => 'new_contact', 'steps' => $this->steps()])->assertCreated()->json('data.id');
        $this->postJson(self::JOURNEYS."/{$active}/activate")->assertOk();

        $this->postJson('/api/v1/apps/marketing/deactivate')->assertOk();

        $this->assertSame(['paused', 'draft'], DB::table('marketing_journeys')->whereIn('id', [$active, $draft])->orderBy('id')->pluck('status')->all());
        $this->assertContains('Paused journey Welcome: Marketing was turned off', ActivityLog::query()->pluck('description')->all());
    }
}
