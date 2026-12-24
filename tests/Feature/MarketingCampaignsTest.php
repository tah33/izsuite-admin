<?php

namespace Tests\Feature;

use App\Models\Admin\Language;
use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
use App\Models\User\Audience;
use App\Models\User\CrmOption;
use App\Models\User\MarketingCampaign;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Models\User\WorkspaceMember;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 21 Phase C2a: campaigns (21.10 to 21.12) - drafted from the
 * business's own audiences, consent purposes and templates, at a location
 * the user may use or for the whole business; scheduled once they have what
 * they need, waiting for someone who may approve them where Settings ask;
 * then keeping what they send until taken back to a draft, and kept when
 * cancelled. Read only with Marketing off.
 */
class MarketingCampaignsTest extends TestCase
{
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const CAMPAIGNS = '/api/v1/marketing/campaigns';

    private User $user;

    private Workspace $business;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->offerSalesLite();
        Application::create(['app_key' => 'marketing', 'name' => 'Marketing', 'family_key' => 'marketing', 'edition' => 'full', 'category_id' => Application::sole()->category_id, 'sort_order' => 60, 'is_active' => true])
            ->packages()->attach(Package::pluck('id'));
        Language::create(['name' => 'English', 'code' => 'en', 'native_name' => 'English', 'is_default' => true, 'is_active' => true]);

        // 12:00 in Dhaka.
        $this->travelTo(Carbon::parse('2026-11-20 06:00:00', 'UTC'));
        $this->user     = $this->signIn();
        $this->business = $this->businessOf($this->user);
        $this->business->businessSetting()->create([
            'user_id' => $this->user->id, 'business_name' => 'Main Business', 'language' => 'en', 'country' => 'BD', 'state' => 'Dhaka', 'email' => 'hello@main.test',
            'city'    => 'Dhaka', 'zip_code' => '1207', 'address_line_1' => 'Road 1', 'timezone' => 'Asia/Dhaka', 'stock_accounting_method' => 'fifo',
        ]);
        $this->postJson('/api/v1/apps/marketing/activate')->assertOk();
    }

    /** A member with $permissions, at every location - or at $locations only. */
    private function member(array $permissions, ?array $locations = null): User
    {
        $user   = User::factory()->create();
        $role   = $this->business->roles()->create(['name' => 'Role '.$user->id, 'permissions' => $permissions]);
        $member = $this->business->members()->create([
            'user_id' => $user->id, 'status' => 'active', 'role_id' => $role->id,
            'location_access' => $locations === null ? WorkspaceMember::ALL_LOCATIONS : WorkspaceMember::SELECTED_LOCATIONS,
        ]);
        $member->locations()->sync($locations ?? []);

        return $user;
    }

    private function audience(string $name): int
    {
        return Audience::query()->create(['workspace_id' => $this->business->id, 'name' => $name, 'type' => Audience::STATIC])->id;
    }

    private function template(string $name, string $status = 'active'): int
    {
        return $this->postJson('/api/v1/marketing/templates', ['name' => $name, 'default_language' => 'en', 'status' => $status, 'subject' => 'News', 'content' => '<p>Hello.</p>'])
            ->assertCreated()->json('data.id');
    }

    private function purpose(string $name): int
    {
        return collect($this->getJson(self::CAMPAIGNS.'/options')->assertOk()->json('data.purposes'))->firstWhere('name', $name)['id'];
    }

    private function logged(): array
    {
        return ActivityLog::query()->where('model_type', MarketingCampaign::class)->orderBy('id')->pluck('description')->all();
    }

    public function test_a_campaign_is_drafted_from_the_businesss_own_choices_and_seen_where_the_user_may_see_it(): void
    {
        $regulars = $this->audience('Regulars');
        $offer    = $this->template('Spring Offer');
        $welcome  = $this->template('Welcome', 'draft');
        $old      = $this->template('Old News', 'inactive');

        $options = $this->getJson(self::CAMPAIGNS.'/options')->assertOk();
        $this->assertSame(['audiences', 'templates', 'purposes', 'locations', 'location_id', 'whole_business', 'approval'], array_keys($options->json('data')));
        $this->assertSame([['id' => $regulars, 'name' => 'Regulars', 'type' => 'static']], $options->json('data.audiences'));
        $this->assertSame([['id' => $offer, 'name' => 'Spring Offer', 'status' => 'active'], ['id' => $welcome, 'name' => 'Welcome', 'status' => 'draft']], $options->json('data.templates'));
        $this->assertContains('Newsletters', array_column($options->json('data.purposes'), 'name'));
        $options->assertJsonPath('data.location_id', null)->assertJsonPath('data.whole_business', true)->assertJsonPath('data.approval', false);
        $newsletters = $this->purpose('Newsletters');

        $sent = $this->postJson(self::CAMPAIGNS, [
            'name'      => ' Spring Sale ', 'location_id' => null, 'audience_id' => $regulars, 'consent_purpose_id' => $newsletters, 'template_id' => $welcome,
            'objective' => 'sales', 'tags' => [' VIP ', 'vip', 'Spring', ''], 'notes' => ' For the regulars ',
        ])->assertCreated()->assertJsonPath('message', 'Campaign added, as a draft.');
        $id = $sent->json('data.id');
        $sent->assertJsonPath('data.name', 'Spring Sale')
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.channel', 'email')
            ->assertJsonPath('data.location', null)
            ->assertJsonPath('data.audience', 'Regulars')
            ->assertJsonPath('data.purpose', 'Newsletters')
            ->assertJsonPath('data.purpose_active', true)
            ->assertJsonPath('data.template', 'Welcome')
            ->assertJsonPath('data.template_status', 'draft')
            ->assertJsonPath('data.sender_name', 'Main Business')
            ->assertJsonPath('data.reply_to', 'hello@main.test')
            ->assertJsonPath('data.objective', 'sales')
            ->assertJsonPath('data.tags', ['VIP', 'Spring'])
            ->assertJsonPath('data.notes', 'For the regulars')
            ->assertJsonPath('data.send_method', null)
            ->assertJsonPath('data.scheduled_for', null)
            ->assertJsonPath('data.requested', null)
            ->assertJsonPath('data.returned', null)
            ->assertJsonPath('data.created.by', $this->user->name);

        // Only the business's own - and a template not inactive, a consent purpose switched on.
        $theirs = Audience::query()->create(['workspace_id' => $this->businessOf(User::factory()->create())->id, 'name' => 'Theirs', 'type' => Audience::STATIC])->id;
        $this->postJson(self::CAMPAIGNS, ['name' => 'X', 'audience_id' => $theirs])->assertUnprocessable()->assertJsonValidationErrors(['audience_id' => 'Choose one of your audiences.']);
        $this->postJson(self::CAMPAIGNS, ['name' => 'X', 'template_id' => $old])->assertUnprocessable()->assertJsonValidationErrors(['template_id' => 'Choose one of your templates that is not inactive.']);
        CrmOption::query()->whereKey($newsletters)->update(['is_active' => false]);
        $this->postJson(self::CAMPAIGNS, ['name' => 'X', 'consent_purpose_id' => $newsletters])->assertUnprocessable()
            ->assertJsonValidationErrors(['consent_purpose_id' => 'Choose one of your consent purposes that is switched on.']);
        // One it has already keeps, even switched off since: nothing changed, nothing logged.
        $this->putJson(self::CAMPAIGNS."/{$id}", ['consent_purpose_id' => $newsletters, 'notes' => 'For the regulars'])->assertOk()->assertJsonPath('data.purpose_active', false);
        CrmOption::query()->whereKey($newsletters)->update(['is_active' => true]);
        $this->postJson(self::CAMPAIGNS, ['name' => 'X', 'objective' => 'fame', 'tags' => array_fill(0, 11, 'x')])->assertUnprocessable()
            ->assertJsonValidationErrors(['objective' => 'Choose one of the objectives listed.', 'tags' => 'A campaign can have at most 10 tags.']);
        $this->postJson(self::CAMPAIGNS, [])->assertUnprocessable()->assertJsonValidationErrors(['name' => 'Give the campaign a name.']);

        $list = $this->getJson(self::CAMPAIGNS)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('pagination.total', 1);
        $this->assertSame(['id', 'name', 'status', 'location', 'audience', 'scheduled_for', 'updated_at', 'updated_by', 'repeat'], array_keys($list->json('data.0')));
        $this->getJson(self::CAMPAIGNS.'?status=scheduled')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::CAMPAIGNS.'?search=spring')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson(self::CAMPAIGNS.'?status=sending_soon')->assertUnprocessable()->assertJsonValidationErrors(['status' => 'Choose one of the statuses listed.']);

        // Renamed; nothing changed, nothing logged; its template changed.
        $this->putJson(self::CAMPAIGNS."/{$id}", ['name' => 'Spring Sale 2027'])->assertOk()->assertJsonPath('message', 'Campaign saved.')->assertJsonPath('data.name', 'Spring Sale 2027');
        $this->putJson(self::CAMPAIGNS."/{$id}", ['name' => 'Spring Sale 2027', 'tags' => ['VIP', 'Spring'], 'template_id' => $welcome])->assertOk();
        $this->putJson(self::CAMPAIGNS."/{$id}", ['template_id' => $offer, 'objective' => null])->assertOk()->assertJsonPath('data.template', 'Spring Offer')->assertJsonPath('data.objective', null);

        // A member who may use Dhaka only: their campaigns are Dhaka's, and the whole business's not theirs to see.
        $dhaka  = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Dhaka', 'code' => 'DHK'])->id;
        $ctg    = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Chattogram', 'code' => 'CTG'])->id;
        $member = $this->member(['marketing.marketing.view', 'marketing.campaigns.create'], [$dhaka]);
        Sanctum::actingAs($member);
        $this->getJson(self::CAMPAIGNS.'/options')->assertOk()
            ->assertJsonPath('data.location_id', $dhaka)->assertJsonPath('data.whole_business', false)->assertJsonPath('data.locations', [['id' => $dhaka, 'name' => 'Dhaka']]);
        $this->postJson(self::CAMPAIGNS, ['name' => 'Everywhere', 'location_id' => null])->assertUnprocessable()
            ->assertJsonValidationErrors(['location_id' => 'Choose one of your locations: a campaign for the whole business is for those who may use every location.']);
        $this->postJson(self::CAMPAIGNS, ['name' => 'Port City', 'location_id' => $ctg])->assertUnprocessable()
            ->assertJsonValidationErrors(['location_id' => 'Choose one of your locations that is switched on.']);
        $local = $this->postJson(self::CAMPAIGNS, ['name' => 'Dhaka Days'])->assertCreated()->assertJsonPath('data.location', 'Dhaka')->json('data.id');
        $this->getJson(self::CAMPAIGNS)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $local);
        $this->getJson(self::CAMPAIGNS."/{$id}")->assertForbidden();
        $this->putJson(self::CAMPAIGNS."/{$id}", ['name' => 'Mine now'])->assertForbidden();

        Sanctum::actingAs($this->user);
        $this->getJson(self::CAMPAIGNS)->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.location', 'Dhaka');
        $this->deleteJson("/api/v1/locations/{$dhaka}")->assertStatus(409)->assertJsonPath('message', 'Campaigns belong to this location, so it cannot be deleted. Deactivate it instead.');

        $this->assertSame([
            'Added campaign Spring Sale',
            'Renamed campaign Spring Sale to Spring Sale 2027',
            'Updated campaign Spring Sale 2027',
            'Added campaign Dhaka Days',
        ], $this->logged());
        // Saved the same again, it leaves no raw line either.
        $this->assertFalse(ActivityLog::query()->where('description', 'like', 'PUT api/%')->exists());
    }

    public function test_a_campaign_is_scheduled_once_it_has_what_it_needs_and_then_keeps_what_it_sends(): void
    {
        $regulars    = $this->audience('Regulars');
        $offer       = $this->template('Spring Offer');
        $welcome     = $this->template('Welcome', 'draft');
        $newsletters = $this->purpose('Newsletters');

        $id       = $this->postJson(self::CAMPAIGNS, ['name' => 'Spring Sale'])->assertCreated()->json('data.id');
        $schedule = fn (string $on, string $at) => $this->postJson(self::CAMPAIGNS."/{$id}/schedule", ['send_on' => $on, 'send_time' => $at]);

        $schedule('2026-11-21', '10:00')->assertUnprocessable()->assertJsonValidationErrors([
            'audience_id' => 'Choose its audience first.', 'consent_purpose_id' => 'Choose its consent purpose first.', 'template_id' => 'Choose its template first.',
        ]);
        $this->putJson(self::CAMPAIGNS."/{$id}", ['audience_id' => $regulars, 'consent_purpose_id' => $newsletters, 'template_id' => $welcome])->assertOk();
        $schedule('2026-11-21', '10:00')->assertUnprocessable()->assertJsonValidationErrors(['template_id' => 'Its template, Welcome, is a draft: make it active first.']);
        $this->putJson(self::CAMPAIGNS."/{$id}", ['template_id' => $offer])->assertOk();

        // It is 12:00 in Dhaka: three minutes on is too soon; a day or a time that is not one, refused.
        $schedule('2026-11-20', '12:03')->assertUnprocessable()->assertJsonValidationErrors(['send_time' => 'Choose a time at least 5 minutes from now.']);
        $schedule('2026-11-31', '10:00')->assertUnprocessable()->assertJsonValidationErrors(['send_on' => 'Choose a day it goes out.']);
        $schedule('2026-11-21', '25:00')->assertUnprocessable()->assertJsonValidationErrors(['send_time' => 'Choose a time it goes out, as hours and minutes.']);

        $schedule('2026-11-21', '10:00')->assertOk()->assertJsonPath('message', 'Campaign scheduled.')
            ->assertJsonPath('data.status', 'scheduled')
            ->assertJsonPath('data.send_method', 'schedule')
            ->assertJsonPath('data.scheduled_for', '2026-11-21T04:00:00+00:00')
            ->assertJsonPath('data.scheduled_by', $this->user->name)
            ->assertJsonPath('data.requested', null)
            ->assertJsonPath('data.approved', null);
        $this->getJson(self::CAMPAIGNS.'?status=scheduled')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.scheduled_for', '2026-11-21T04:00:00+00:00');

        // What it sends stays; its name, objective, tags and notes change.
        $this->putJson(self::CAMPAIGNS."/{$id}", ['audience_id' => $this->audience('Everyone')])->assertUnprocessable()
            ->assertJsonValidationErrors(['audience_id' => 'It is Scheduled: take it back to a draft to change this.']);
        $this->putJson(self::CAMPAIGNS."/{$id}", ['name' => 'Spring Sale!', 'audience_id' => $regulars, 'objective' => 'sales', 'tags' => ['Spring'], 'notes' => 'Checked by Nadia'])->assertOk()
            ->assertJsonPath('data.status', 'scheduled')->assertJsonPath('data.notes', 'Checked by Nadia');

        // Its template stays active, and neither it nor its audience is deleted.
        $waiting = 'Campaign Spring Sale! is waiting to go out with this template: take it back to a draft, or cancel it, first.';
        $this->putJson("/api/v1/marketing/templates/{$offer}", ['name' => 'Spring Offer', 'status' => 'inactive'])->assertUnprocessable()->assertJsonValidationErrors(['status' => $waiting]);
        $this->deleteJson("/api/v1/marketing/templates/{$offer}")->assertUnprocessable()->assertJsonValidationErrors(['template' => $waiting]);
        $this->deleteJson("/api/v1/marketing/audiences/{$regulars}")->assertUnprocessable()
            ->assertJsonValidationErrors(['audience' => 'Campaign Spring Sale! is waiting to go out to this audience: take it back to a draft, or cancel it, first.']);
        $this->deleteJson(self::CAMPAIGNS."/{$id}")->assertUnprocessable()->assertJsonValidationErrors(['status' => 'It is Scheduled: take it back to a draft, or cancel it, first.']);

        // Rescheduled; back to a draft; scheduled and cancelled - kept, and changed no more.
        $schedule('2026-11-22', '09:30')->assertOk()->assertJsonPath('data.scheduled_for', '2026-11-22T03:30:00+00:00');
        $this->postJson(self::CAMPAIGNS."/{$id}/unschedule")->assertOk()->assertJsonPath('message', 'Back to a draft.')
            ->assertJsonPath('data.status', 'draft')->assertJsonPath('data.scheduled_for', null)->assertJsonPath('data.send_method', null)->assertJsonPath('data.scheduled_by', null);
        $this->postJson(self::CAMPAIGNS."/{$id}/unschedule")->assertUnprocessable()->assertJsonValidationErrors(['status' => 'It is Draft: it is not waiting to go out.']);
        $this->postJson(self::CAMPAIGNS."/{$id}/cancel")->assertUnprocessable()->assertJsonValidationErrors(['status' => 'It is Draft: it is not waiting to go out.']);
        $schedule('2026-11-21', '10:00')->assertOk();
        $this->postJson(self::CAMPAIGNS."/{$id}/cancel")->assertOk()->assertJsonPath('message', 'Campaign cancelled.')
            ->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.cancelled.by', $this->user->name)->assertJsonPath('data.scheduled_for', '2026-11-21T04:00:00+00:00');
        $schedule('2026-11-23', '10:00')->assertUnprocessable()->assertJsonValidationErrors(['status' => 'It is Cancelled: it is no longer scheduled.']);
        $this->putJson(self::CAMPAIGNS."/{$id}", ['template_id' => null])->assertUnprocessable()->assertJsonValidationErrors(['template_id' => 'It is Cancelled: this no longer changes.']);

        // No campaign waits for the template now; a cancelled campaign is deleted.
        $this->putJson("/api/v1/marketing/templates/{$offer}", ['name' => 'Spring Offer', 'status' => 'inactive'])->assertOk();
        $this->deleteJson(self::CAMPAIGNS."/{$id}")->assertOk()->assertJsonPath('message', 'Campaign deleted.');
        $this->assertDatabaseMissing('marketing_campaigns', ['id' => $id]);

        $this->assertSame([
            'Added campaign Spring Sale',
            'Updated campaign Spring Sale',
            'Updated campaign Spring Sale',
            'Scheduled campaign Spring Sale for 21 Nov 2026, 10:00',
            'Updated campaign Spring Sale!',
            'Rescheduled campaign Spring Sale! for 22 Nov 2026, 09:30',
            'Unscheduled campaign Spring Sale!',
            'Scheduled campaign Spring Sale! for 21 Nov 2026, 10:00',
            'Cancelled campaign Spring Sale!',
            'Deleted campaign Spring Sale!',
        ], $this->logged());
    }

    public function test_where_settings_ask_campaigns_wait_for_someone_who_may_approve_them(): void
    {
        $ready = ['audience_id' => $this->audience('Regulars'), 'consent_purpose_id' => $this->purpose('Newsletters'), 'template_id' => $this->template('Spring Offer')];
        $rule  = fn (bool $on) => $this->putJson('/api/v1/business-settings/marketing', ['sender_name' => null, 'reply_to' => null, 'default_language' => null, 'campaign_approval' => $on]);

        $rule(true)->assertOk()->assertJsonPath('data.campaign_approval', true);
        $this->getJson('/api/v1/business-settings/marketing')->assertOk()->assertJsonPath('data.campaign_approval', true);

        $planner  = $this->member(['marketing.marketing.view', 'marketing.campaigns.create', 'marketing.campaigns.schedule']);
        $approver = $this->member(['marketing.marketing.view', 'marketing.campaigns.approve']);

        Sanctum::actingAs($planner);
        $this->getJson(self::CAMPAIGNS.'/options')->assertOk()->assertJsonPath('data.approval', true);
        $id = $this->postJson(self::CAMPAIGNS, ['name' => 'Spring Sale', ...$ready])->assertCreated()->json('data.id');
        $this->postJson(self::CAMPAIGNS."/{$id}/schedule", ['send_on' => '2026-11-21', 'send_time' => '10:00'])->assertOk()->assertJsonPath('message', 'Sent for approval.')
            ->assertJsonPath('data.status', 'awaiting_approval')->assertJsonPath('data.requested.by', $planner->name)->assertJsonPath('data.approved', null);
        $this->postJson(self::CAMPAIGNS."/{$id}/approve")->assertForbidden();

        // Sent back with why: a draft again.
        Sanctum::actingAs($approver);
        $this->getJson(self::CAMPAIGNS.'/options')->assertOk()->assertJsonPath('data.approval', false);
        $this->postJson(self::CAMPAIGNS."/{$id}/schedule", ['send_on' => '2026-11-21', 'send_time' => '10:00'])->assertForbidden();
        $this->postJson(self::CAMPAIGNS."/{$id}/send-back")->assertUnprocessable()->assertJsonValidationErrors(['reason' => 'Say why it is sent back, so it can be put right.']);
        $this->postJson(self::CAMPAIGNS."/{$id}/send-back", ['reason' => ' Add the spring offer. '])->assertOk()->assertJsonPath('message', 'Sent back, as a draft.')
            ->assertJsonPath('data.status', 'draft')->assertJsonPath('data.returned.by', $approver->name)->assertJsonPath('data.returned.reason', 'Add the spring offer.')
            ->assertJsonPath('data.requested', null)->assertJsonPath('data.scheduled_for', null);
        $this->postJson(self::CAMPAIGNS."/{$id}/approve")->assertUnprocessable()->assertJsonValidationErrors(['status' => 'It is Draft: it is not awaiting approval.']);

        // Asked again, then approved: scheduled for the time asked.
        Sanctum::actingAs($planner);
        $this->postJson(self::CAMPAIGNS."/{$id}/schedule", ['send_on' => '2026-11-21', 'send_time' => '10:00'])->assertOk()
            ->assertJsonPath('data.status', 'awaiting_approval')->assertJsonPath('data.returned', null);
        Sanctum::actingAs($approver);
        $this->postJson(self::CAMPAIGNS."/{$id}/approve")->assertOk()->assertJsonPath('message', 'Approved: the campaign is scheduled.')
            ->assertJsonPath('data.status', 'scheduled')->assertJsonPath('data.approved.by', $approver->name)
            ->assertJsonPath('data.requested.by', $planner->name)->assertJsonPath('data.scheduled_by', $planner->name);
        $this->postJson(self::CAMPAIGNS."/{$id}/approve")->assertUnprocessable()->assertJsonValidationErrors(['status' => 'It is Scheduled: it is not awaiting approval.']);

        // Someone who may approve does not wait: their scheduling is the approval.
        Sanctum::actingAs($this->user);
        $own = $this->postJson(self::CAMPAIGNS, ['name' => 'Owner Picks', ...$ready])->assertCreated()->json('data.id');
        $this->postJson(self::CAMPAIGNS."/{$own}/schedule", ['send_on' => '2026-11-21', 'send_time' => '11:00'])->assertOk()->assertJsonPath('message', 'Campaign scheduled.')
            ->assertJsonPath('data.approved.by', $this->user->name)->assertJsonPath('data.requested', null);

        // Asked for, and its time passes: not approved, and withdrawn.
        Sanctum::actingAs($planner);
        $late = $this->postJson(self::CAMPAIGNS, ['name' => 'Too Late', ...$ready])->assertCreated()->json('data.id');
        $this->postJson(self::CAMPAIGNS."/{$late}/schedule", ['send_on' => '2026-11-20', 'send_time' => '13:00'])->assertOk()->assertJsonPath('data.status', 'awaiting_approval');
        $this->travel(2)->hours();
        Sanctum::actingAs($approver);
        $this->postJson(self::CAMPAIGNS."/{$late}/approve")->assertUnprocessable()
            ->assertJsonValidationErrors(['send_time' => 'Its time, 20 Nov 2026, 13:00, has passed: send it back, so it is given a new one.']);
        Sanctum::actingAs($planner);
        $this->postJson(self::CAMPAIGNS."/{$late}/unschedule")->assertOk()->assertJsonPath('data.status', 'draft');

        // The rule turned off: no one waits.
        Sanctum::actingAs($this->user);
        $rule(false)->assertOk()->assertJsonPath('data.campaign_approval', false);
        Sanctum::actingAs($planner);
        $this->postJson(self::CAMPAIGNS."/{$late}/schedule", ['send_on' => '2026-11-21', 'send_time' => '09:00'])->assertOk()
            ->assertJsonPath('data.status', 'scheduled')->assertJsonPath('data.approved', null);

        $this->assertSame([
            'Added campaign Spring Sale',
            'Asked for approval of campaign Spring Sale, to go out on 21 Nov 2026, 10:00',
            'Sent back campaign Spring Sale: Add the spring offer.',
            'Asked for approval of campaign Spring Sale, to go out on 21 Nov 2026, 10:00',
            'Approved campaign Spring Sale, to go out on 21 Nov 2026, 10:00',
            'Added campaign Owner Picks',
            'Scheduled campaign Owner Picks for 21 Nov 2026, 11:00',
            'Added campaign Too Late',
            'Asked for approval of campaign Too Late, to go out on 20 Nov 2026, 13:00',
            'Withdrew campaign Too Late from approval',
            'Scheduled campaign Too Late for 21 Nov 2026, 09:00',
        ], $this->logged());
    }

    public function test_campaigns_follow_their_permissions_and_are_read_only_with_marketing_off(): void
    {
        $id = $this->postJson(self::CAMPAIGNS, ['name' => 'Spring Sale'])->assertCreated()->json('data.id');
        $at = ['send_on' => '2026-11-21', 'send_time' => '10:00'];

        Sanctum::actingAs($this->member(['marketing.marketing.view']));
        $this->getJson(self::CAMPAIGNS)->assertOk()->assertJsonCount(1, 'data');
        $this->getJson(self::CAMPAIGNS.'/options')->assertOk();
        $this->getJson(self::CAMPAIGNS."/{$id}")->assertOk();
        $this->postJson(self::CAMPAIGNS, ['name' => 'Mine'])->assertForbidden();
        $this->putJson(self::CAMPAIGNS."/{$id}", ['name' => 'Mine'])->assertForbidden();
        $this->deleteJson(self::CAMPAIGNS."/{$id}")->assertForbidden();
        $this->postJson(self::CAMPAIGNS."/{$id}/schedule", $at)->assertForbidden();
        $this->postJson(self::CAMPAIGNS."/{$id}/cancel")->assertForbidden();
        $this->postJson(self::CAMPAIGNS."/{$id}/approve")->assertForbidden();
        $this->postJson(self::CAMPAIGNS."/{$id}/send-back", ['reason' => 'No.'])->assertForbidden();

        Sanctum::actingAs($this->member(['contacts.view']));
        $this->getJson(self::CAMPAIGNS)->assertForbidden();

        Sanctum::actingAs($this->member(['marketing.marketing.view', 'marketing.campaigns.create']));
        $this->postJson(self::CAMPAIGNS, ['name' => 'Autumn'])->assertCreated();
        $this->postJson(self::CAMPAIGNS."/{$id}/schedule", $at)->assertForbidden();

        // Marketing off: still read, no longer written.
        Sanctum::actingAs($this->user);
        $this->postJson('/api/v1/apps/marketing/deactivate')->assertOk();
        $this->getJson(self::CAMPAIGNS)->assertOk()->assertJsonCount(2, 'data');
        $this->getJson(self::CAMPAIGNS."/{$id}")->assertOk()->assertJsonPath('data.name', 'Spring Sale');
        $this->postJson(self::CAMPAIGNS, ['name' => 'Later'])->assertForbidden();
        $this->postJson(self::CAMPAIGNS."/{$id}/schedule", $at)->assertForbidden();
        $this->deleteJson(self::CAMPAIGNS."/{$id}")->assertForbidden();
    }
}
