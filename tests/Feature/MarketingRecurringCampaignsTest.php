<?php

namespace Tests\Feature;

use App\Models\Admin\Language;
use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
use App\Models\User\Audience;
use App\Models\User\Contact;
use App\Models\User\MarketingCampaign;
use App\Models\User\MarketingCampaignMessage;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Models\User\WorkspaceMember;
use App\Support\FeatureCatalog;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\HoldsFeaturesBack;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 21 Phase E3c: recurring campaigns (21.10) - scheduled with a repeat,
 * each of their times making a campaign of its own that goes out to the
 * audience as it then stands; those the scheduler missed not made twice; a
 * month's last day kept; paused, resumed and Completed at their end; and the
 * rules - how often, till when, approval, kept once they made campaigns.
 */
class MarketingRecurringCampaignsTest extends TestCase
{
    use HoldsFeaturesBack;
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const CAMPAIGNS = '/api/v1/marketing/campaigns';

    private User $user;

    private Workspace $business;

    private int $newsletters;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->offerSalesLite();
        Application::create(['app_key' => 'marketing', 'name' => 'Marketing', 'family_key' => 'marketing', 'edition' => 'full', 'category_id' => Application::sole()->category_id, 'sort_order' => 60, 'is_active' => true])
            ->packages()->attach(Package::pluck('id'));
        Language::create(['name' => 'English', 'code' => 'en', 'native_name' => 'English', 'is_default' => true, 'is_active' => true]);

        // 12:00 in Dhaka, on Friday 20 November 2026.
        $this->travelTo(Carbon::parse('2026-11-20 06:00:00', 'UTC'));
        $this->user     = $this->signIn(User::factory()->create(['first_name' => 'Nadia', 'last_name' => 'Karim', 'email' => 'nadia@main.test']));
        $this->business = $this->businessOf($this->user);
        $this->business->businessSetting()->create([
            'user_id' => $this->user->id, 'business_name' => 'Main Business', 'language' => 'en', 'country' => 'BD', 'state' => 'Dhaka', 'email' => 'hello@main.test',
            'city'    => 'Dhaka', 'zip_code' => '1207', 'address_line_1' => 'Road 1', 'timezone' => 'Asia/Dhaka', 'stock_accounting_method' => 'fifo',
        ]);
        $this->postJson('/api/v1/apps/marketing/activate')->assertOk();
        $this->newsletters = collect($this->getJson(self::CAMPAIGNS.'/options')->assertOk()->json('data.purposes'))->firstWhere('name', 'Newsletters')['id'];
    }

    private function member(array $permissions, string $first): User
    {
        $user = User::factory()->create(['first_name' => $first, 'last_name' => 'Ahmed']);
        $role = $this->business->roles()->create(['name' => 'Role '.$user->id, 'permissions' => $permissions]);
        $this->business->members()->create(['user_id' => $user->id, 'status' => 'active', 'role_id' => $role->id, 'location_access' => WorkspaceMember::ALL_LOCATIONS]);

        return $user;
    }

    /** A contact with this address who agreed to Newsletters by e-mail - or answered $status. */
    private function recipient(string $address, string $status = 'given'): int
    {
        $id = Contact::query()->create(['workspace_id' => $this->business->id, 'contact_type' => 'individual', 'role' => 'customer', 'name' => ucfirst(strtok($address, '@')).' Khan', 'email' => $address, 'is_active' => true])->id;
        $this->answer($id, $status);

        return $id;
    }

    private function answer(int $contact, string $status): void
    {
        DB::table('marketing_consents')->insert([
            'workspace_id' => $this->business->id, 'contact_id' => $contact, 'purpose_id' => $this->newsletters, 'channel' => 'email', 'status' => $status,
            'source'       => 'web_form', 'recorded_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** A campaign of $name - with its template made active - to a list of recipients with these addresses; and the list's id. */
    private function ready(string $name, array $addresses): array
    {
        $audience = Audience::query()->create(['workspace_id' => $this->business->id, 'name' => "{$name} List", 'type' => Audience::STATIC])->id;
        $this->join($audience, array_map(fn (string $address) => $this->recipient($address), $addresses));
        $template = $this->postJson('/api/v1/marketing/templates', ['name' => "{$name} Letter", 'default_language' => 'en', 'status' => 'active', 'subject' => 'News for {{first_name}}', 'content' => '<p>Hello {{first_name}}.</p>'])
            ->assertCreated()->json('data.id');
        $id = $this->postJson(self::CAMPAIGNS, ['name' => $name, 'audience_id' => $audience, 'consent_purpose_id' => $this->newsletters, 'template_id' => $template])->assertCreated()->json('data.id');

        return [$id, $audience];
    }

    private function join(int $audience, array $contacts): void
    {
        DB::table('audience_contacts')->insert(array_map(fn (int $contact) => ['audience_id' => $audience, 'contact_id' => $contact, 'added_at' => now()], $contacts));
    }

    private function schedule(int $id, array $when): \Illuminate\Testing\TestResponse
    {
        return $this->postJson(self::CAMPAIGNS."/{$id}/schedule", $when);
    }

    /** The scheduler's run at $utc, saying how many campaigns it started. */
    private function runAt(string $utc, int $started): void
    {
        $this->travelTo(Carbon::parse($utc, 'UTC'));
        $this->artisan('marketing:send-scheduled')->expectsOutput('Started '.$started.' '.($started === 1 ? 'campaign' : 'campaigns').'.')->assertSuccessful();
    }

    /** The campaigns recurring campaign $id made, by number. */
    private function made(int $id): array
    {
        return MarketingCampaign::query()->where('recurring_id', $id)->orderBy('occurrence')->get()->all();
    }

    private function sentTo(int $campaign): array
    {
        return MarketingCampaignMessage::query()->where('campaign_id', $campaign)->where('status', 'sent')->orderBy('address')->pluck('address')->all();
    }

    private function logged(): array
    {
        return ActivityLog::query()->where('model_type', MarketingCampaign::class)->orderBy('id')->pluck('description')->all();
    }

    public function test_a_recurring_campaign_makes_a_campaign_at_each_of_its_times_to_its_audience_as_it_then_stands(): void
    {
        Mail::fake();
        [$news, $list] = $this->ready('Weekly News', ['asha@example.test', 'omar@example.test']);

        $scheduled = $this->schedule($news, ['send_on' => '2026-11-21', 'send_time' => '10:00', 'repeat_unit' => 'week', 'repeat_every' => 1, 'repeat_times' => 3])
            ->assertOk()->assertJsonPath('message', 'Campaign scheduled.');
        $this->assertSame(['scheduled', 'recurring', '2026-11-21T04:00:00+00:00', 0, null], [
            $scheduled->json('data.status'), $scheduled->json('data.send_method'), $scheduled->json('data.scheduled_for'), $scheduled->json('data.made'), $scheduled->json('data.recurring'),
        ]);
        $this->assertSame(['every' => 1, 'unit' => 'week', 'from' => '2026-11-21T04:00:00+00:00', 'until' => null, 'times' => 3], $scheduled->json('data.repeat'));
        $this->assertSame(['every' => 1, 'unit' => 'week'], $this->getJson(self::CAMPAIGNS)->assertOk()->json('data.0.repeat'));
        $this->assertContains('Scheduled campaign Weekly News to go out every week from 21 Nov 2026, 10:00, 3 times', $this->logged());

        // It never goes out itself.
        $this->postJson(self::CAMPAIGNS."/{$news}/send")->assertUnprocessable()->assertJsonValidationErrors(['status' => 'It is recurring: its campaigns go out at its times.']);

        $this->runAt('2026-11-21 03:59:00', 0);
        $this->assertSame([], $this->made($news));

        // Its first time: Weekly News #1, to the two on its list.
        $this->runAt('2026-11-21 04:00:30', 1);
        [$first] = $this->made($news);
        $this->assertSame(['Weekly News #1', 1, 'sent', 'recurring'], [$first->name, $first->occurrence, $first->status, $first->send_method]);
        $this->assertSame(['asha@example.test', 'omar@example.test'], $this->sentTo($first->id));
        $shown = $this->getJson(self::CAMPAIGNS."/{$first->id}")->assertOk();
        $this->assertSame([['id' => $news, 'name' => 'Weekly News', 'occurrence' => 1], null, 0, null], [$shown->json('data.recurring'), $shown->json('data.repeat'), $shown->json('data.made'), $shown->json('data.started.by')]);
        $after = $this->getJson(self::CAMPAIGNS."/{$news}")->assertOk();
        $this->assertSame(['scheduled', '2026-11-28T04:00:00+00:00', 1], [$after->json('data.status'), $after->json('data.scheduled_for'), $after->json('data.made')]);

        // Rumi joins the list: the next goes to the three.
        $this->join($list, [$this->recipient('rumi@example.test')]);
        $this->runAt('2026-11-28 04:01:00', 1);
        $this->assertSame(['asha@example.test', 'omar@example.test', 'rumi@example.test'], $this->sentTo($this->made($news)[1]->id));

        // Its third and last: Completed, and it makes none after.
        $this->runAt('2026-12-05 04:00:00', 1);
        $done = $this->getJson(self::CAMPAIGNS."/{$news}")->assertOk();
        $this->assertSame(['completed', 3], [$done->json('data.status'), $done->json('data.made')]);
        $this->assertNotNull($done->json('data.finished_at'));
        $this->runAt('2026-12-12 05:00:00', 0);
        $this->assertCount(3, $this->made($news));

        // Its page lists them, the latest first, with how their e-mails did.
        $opened = MarketingCampaignMessage::query()->where('campaign_id', $first->id)->where('address', 'asha@example.test')->sole();
        DB::table('marketing_engagements')->insert(collect(['open', 'open', 'click'])->map(fn (string $type) => [
            'workspace_id' => $this->business->id, 'campaign_id' => $first->id, 'message_id' => $opened->id, 'contact_id' => $opened->contact_id, 'type' => $type,
            'occurred_at'  => now(), 'created_at' => now(), 'updated_at' => now(),
        ])->all());
        $page = $this->getJson(self::CAMPAIGNS."/{$news}/occurrences")->assertOk();
        $this->assertSame(['id', 'name', 'occurrence', 'status', 'scheduled_for', 'started_at', 'finished_at', 'sent', 'opened', 'clicked'], array_keys($page->json('data.0')));
        $this->assertSame([['Weekly News #3', 3, 0, 0], ['Weekly News #2', 3, 0, 0], ['Weekly News #1', 2, 1, 1]], collect($page->json('data'))->map(fn (array $row) => [$row['name'], $row['sent'], $row['opened'], $row['clicked']])->all());
        $this->assertSame(['2026-11-21T04:00:00+00:00', 3], [$page->json('data.2.scheduled_for'), $page->json('pagination.total')]);

        $this->deleteJson(self::CAMPAIGNS."/{$news}")->assertUnprocessable()->assertJsonValidationErrors(['status' => 'It is Completed: it is kept, with its history.']);
        $logged = $this->logged();
        $this->assertContains('Added campaign Weekly News #1, made by recurring campaign Weekly News', $logged);
        $this->assertContains('Recurring campaign Weekly News made Weekly News #1, going out now; the next goes out on 28 Nov 2026, 10:00', $logged);
        $this->assertContains('Campaign Weekly News #1 started going out at its time, to 2 recipients', $logged);
        $this->assertContains('Recurring campaign Weekly News made Weekly News #3, its last: it is completed', $logged);
    }

    public function test_missed_times_are_not_made_twice_a_months_last_day_is_kept_and_it_pauses_and_resumes(): void
    {
        Mail::fake();
        [$month] = $this->ready('Month End', ['asha@example.test']);
        $this->schedule($month, ['send_on' => '2026-12-31', 'send_time' => '09:00', 'repeat_unit' => 'month', 'repeat_every' => 1, 'repeat_until' => '2027-04-30'])
            ->assertOk()->assertJsonPath('data.repeat.until', '2027-04-30')->assertJsonPath('data.repeat.times', null);

        $this->runAt('2026-12-31 03:00:00', 1);
        $this->assertSame('2027-01-31T03:00:00+00:00', $this->getJson(self::CAMPAIGNS."/{$month}")->json('data.scheduled_for'));

        // The scheduler down from January to March: one campaign goes for the times it missed, then on to 31 March - not the 28th.
        $this->runAt('2027-03-05 08:00:00', 1);
        $made = $this->made($month);
        $this->assertSame(['Month End #2', '2027-01-31 03:00:00'], [$made[1]->name, $made[1]->scheduled_for->toDateTimeString()]);
        $this->assertCount(2, $made);
        $this->assertSame('2027-03-31T03:00:00+00:00', $this->getJson(self::CAMPAIGNS."/{$month}")->json('data.scheduled_for'));

        // Paused, it makes none; resumed, it goes on from its next time - 31 March passed meanwhile.
        $this->postJson(self::CAMPAIGNS."/{$month}/pause")->assertOk()->assertJsonPath('message', 'Campaign paused.')->assertJsonPath('data.status', 'paused')
            ->assertJsonPath('data.paused.by', $this->user->name);
        $this->runAt('2027-04-01 03:00:00', 0);
        $this->assertCount(2, $this->made($month));
        $this->postJson(self::CAMPAIGNS."/{$month}/resume")->assertOk()->assertJsonPath('message', 'Campaign resumed: the next goes out at its time.')
            ->assertJsonPath('data.status', 'scheduled')->assertJsonPath('data.scheduled_for', '2027-04-30T03:00:00+00:00')->assertJsonPath('data.paused', null);

        // Marketing turned off pauses it, as a scheduled campaign; on again, resumed, its time is still ahead.
        $this->postJson('/api/v1/apps/marketing/deactivate')->assertOk();
        $this->assertSame(['paused', 'Marketing was turned off.'], [MarketingCampaign::query()->find($month)->status, MarketingCampaign::query()->find($month)->failure_reason]);
        $this->postJson('/api/v1/apps/marketing/activate')->assertOk();
        $this->postJson(self::CAMPAIGNS."/{$month}/resume")->assertOk()->assertJsonPath('data.scheduled_for', '2027-04-30T03:00:00+00:00')->assertJsonPath('data.failure_reason', null);

        // 30 April is its last day: its last campaign, then Completed.
        $this->runAt('2027-04-30 03:00:10', 1);
        $this->assertSame(['completed', 3], [MarketingCampaign::query()->find($month)->status, MarketingCampaign::query()->find($month)->repeat_made]);

        // Paused till its times have all passed: resumed, it is completed.
        [$deal] = $this->ready('Daily Deal', ['omar@example.test']);
        $this->schedule($deal, ['send_on' => '2027-05-01', 'send_time' => '10:00', 'repeat_unit' => 'day', 'repeat_every' => 1, 'repeat_until' => '2027-05-02'])->assertOk();
        $this->postJson(self::CAMPAIGNS."/{$deal}/pause")->assertOk();
        $this->runAt('2027-05-03 06:00:00', 0);
        $this->postJson(self::CAMPAIGNS."/{$deal}/resume")->assertOk()->assertJsonPath('message', 'Its times had all passed: it is completed.')->assertJsonPath('data.status', 'completed');
        $this->assertSame([], $this->made($deal));

        $logged = $this->logged();
        $this->assertContains('Paused recurring campaign Month End: none of its campaigns go out until it is resumed', $logged);
        $this->assertContains('Resumed recurring campaign Month End: the next goes out on 30 Apr 2027, 09:00', $logged);
        $this->assertContains('Recurring campaign Month End made Month End #3, its last: it is completed', $logged);
        $this->assertContains('Resumed recurring campaign Daily Deal: its times had all passed, so it is completed', $logged);
    }

    public function test_held_back_by_izsuite_it_is_paused_and_resumed_goes_on_from_its_next_time(): void
    {
        Mail::fake();
        [$deal] = $this->ready('Daily Deal', ['asha@example.test']);
        $this->schedule($deal, ['send_on' => '2026-11-21', 'send_time' => '10:00', 'repeat_unit' => 'day', 'repeat_every' => 1, 'repeat_until' => '2026-11-30'])->assertOk();

        $this->holdBack(FeatureCatalog::CAMPAIGNS);
        $this->runAt('2026-11-21 04:00:10', 0);
        $this->assertSame(['paused', MarketingCampaign::HELD_BACK, []], [MarketingCampaign::query()->find($deal)->status, MarketingCampaign::query()->find($deal)->failure_reason, $this->made($deal)]);

        $this->giveBack(FeatureCatalog::CAMPAIGNS);
        $this->runAt('2026-11-21 05:00:00', 0);
        $this->postJson(self::CAMPAIGNS."/{$deal}/resume")->assertOk()->assertJsonPath('data.scheduled_for', '2026-11-22T04:00:00+00:00')->assertJsonPath('data.failure_reason', null);
        $this->runAt('2026-11-22 04:00:10', 1);
        $this->assertSame(['asha@example.test'], $this->sentTo($this->made($deal)[0]->id));
    }

    public function test_how_often_and_till_when_approval_and_what_one_that_made_campaigns_keeps(): void
    {
        Mail::fake();
        [$spring] = $this->ready('Spring Sale', ['asha@example.test']);
        $when = ['send_on' => '2026-11-21', 'send_time' => '10:00'];

        $this->schedule($spring, [...$when, 'repeat_unit' => 'year', 'repeat_every' => 1])->assertUnprocessable()->assertJsonValidationErrors(['repeat_unit' => 'Choose days, weeks or months.']);
        $this->schedule($spring, [...$when, 'repeat_unit' => 'week'])->assertUnprocessable()->assertJsonValidationErrors(['repeat_every' => 'Say how often it goes out.']);
        $this->schedule($spring, [...$when, 'repeat_unit' => 'week', 'repeat_every' => 13])->assertUnprocessable()->assertJsonValidationErrors(['repeat_every' => 'Choose every 1 to 12.']);
        $this->schedule($spring, [...$when, 'repeat_unit' => 'week', 'repeat_every' => 1, 'repeat_until' => '2026-11-20'])->assertUnprocessable()
            ->assertJsonValidationErrors(['repeat_until' => 'Choose a day on or after its first.']);
        $this->schedule($spring, [...$when, 'repeat_unit' => 'week', 'repeat_every' => 1, 'repeat_until' => '2026-12-31', 'repeat_times' => 4])->assertUnprocessable()
            ->assertJsonValidationErrors(['repeat_until' => 'Choose the day it ends or how many times it goes out, not both.']);
        $this->schedule($spring, [...$when, 'repeat_unit' => 'week', 'repeat_every' => 1, 'repeat_times' => 1])->assertUnprocessable()->assertJsonValidationErrors(['repeat_times' => 'Choose 2 to 365 times.']);
        $this->assertSame('draft', MarketingCampaign::query()->find($spring)->status);

        // Where Settings ask for approval, it waits for it - once for all its campaigns.
        $this->putJson('/api/v1/business-settings/marketing', ['sender_name' => null, 'reply_to' => null, 'default_language' => null, 'campaign_approval' => true])->assertOk();
        $planner  = $this->member(['marketing.marketing.view', 'marketing.campaigns.create', 'marketing.campaigns.schedule'], 'Rafi');
        $approver = $this->member(['marketing.marketing.view', 'marketing.campaigns.approve'], 'Lina');
        Sanctum::actingAs($planner);
        $this->schedule($spring, [...$when, 'repeat_unit' => 'week', 'repeat_every' => 2, 'repeat_until' => '2026-12-31'])->assertOk()->assertJsonPath('message', 'Sent for approval.')
            ->assertJsonPath('data.status', 'awaiting_approval')->assertJsonPath('data.send_method', 'recurring');
        Sanctum::actingAs($approver);
        $this->postJson(self::CAMPAIGNS."/{$spring}/approve")->assertOk()->assertJsonPath('data.status', 'scheduled');
        $this->runAt('2026-11-21 04:00:00', 1);
        [$first] = $this->made($spring);
        $this->assertSame(['sent', $approver->id], [$first->status, $first->approved_by]);
        $this->assertContains('Asked for approval of campaign Spring Sale, to go out every 2 weeks from 21 Nov 2026, 10:00, until 31 Dec 2026', $this->logged());

        // Its next has nobody who agreed: that one fails, saying why; the recurring one goes on.
        Contact::query()->where('email', 'asha@example.test')->each(fn (Contact $contact) => $this->answer($contact->id, 'refused'));
        $this->runAt('2026-12-05 04:00:00', 0);
        [, $second] = $this->made($spring);
        $this->assertSame(['Spring Sale #2', 'failed', 'It did not go out at its time: None of them agreed to Newsletters by e-mail. Nobody to send it to.'], [$second->name, $second->status, $second->failure_reason]);
        $this->assertSame(['scheduled', '2026-12-19 04:00:00'], [MarketingCampaign::query()->find($spring)->status, MarketingCampaign::query()->find($spring)->scheduled_for->toDateTimeString()]);

        // One it made goes out once.
        Sanctum::actingAs($planner);
        $this->postJson(self::CAMPAIGNS."/{$second->id}/unschedule")->assertOk()->assertJsonPath('data.status', 'draft');
        $this->schedule($second->id, ['send_on' => '2026-12-06', 'send_time' => '10:00', 'repeat_unit' => 'week', 'repeat_every' => 1])->assertUnprocessable()
            ->assertJsonValidationErrors(['repeat_unit' => "It is one of Spring Sale's campaigns: it goes out once."]);

        // Back to a draft, it keeps what it made: neither sent now nor scheduled once, nor deleted.
        $this->postJson(self::CAMPAIGNS."/{$spring}/unschedule")->assertOk()->assertJsonPath('data.status', 'draft')->assertJsonPath('data.repeat', null)->assertJsonPath('data.made', 2);
        $this->schedule($spring, ['send_on' => '2026-12-10', 'send_time' => '10:00'])->assertUnprocessable()
            ->assertJsonValidationErrors(['repeat_unit' => 'It went out 2 times as a recurring campaign: say how often it goes out.']);
        $this->schedule($spring, ['send_on' => '2026-12-10', 'send_time' => '10:00', 'repeat_unit' => 'month', 'repeat_every' => 1, 'repeat_times' => 2])->assertUnprocessable()
            ->assertJsonValidationErrors(['repeat_times' => 'It went out 2 times already: choose more times than that.']);
        $this->deleteJson(self::CAMPAIGNS."/{$spring}")->assertUnprocessable()->assertJsonValidationErrors(['status' => 'It made 2 campaigns: it is kept, with them.']);
        Sanctum::actingAs($this->user);
        $this->postJson(self::CAMPAIGNS."/{$spring}/send")->assertUnprocessable()
            ->assertJsonValidationErrors(['status' => 'It went out as a recurring campaign: schedule it again, saying how often it goes out.']);

        // Scheduled again, then cancelled: no more of its campaigns go out; it is kept.
        $this->schedule($spring, ['send_on' => '2026-12-10', 'send_time' => '10:00', 'repeat_unit' => 'month', 'repeat_every' => 1, 'repeat_times' => 4])->assertOk()
            ->assertJsonPath('data.scheduled_for', '2026-12-10T04:00:00+00:00')->assertJsonPath('data.made', 2);
        $this->postJson(self::CAMPAIGNS."/{$spring}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->runAt('2026-12-10 04:00:00', 0);
        $this->assertCount(2, $this->made($spring));
        $this->assertContains('Cancelled recurring campaign Spring Sale: no more of its campaigns go out', $this->logged());
    }
}
