<?php

namespace Tests\Feature;

use App\Jobs\SendMarketingCampaign;
use App\Models\Admin\Language;
use App\Models\Admin\Role;
use App\Models\Billing\Package;
use App\Models\Billing\PackageVersion;
use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
use App\Models\User\Audience;
use App\Models\User\Contact;
use App\Models\User\MarketingCampaign;
use App\Models\User\MarketingCampaignMessage;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Models\User\WorkspaceMember;
use App\Services\Api\Marketing\MarketingCampaignSending;
use App\Services\Api\Marketing\MarketingSendingControls;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 21 Phase C4a: the campaigns' sending controls (21.18) - the
 * business's own, in Settings → Marketing, and its plan's campaign e-mails
 * a month, set by izSuite's admins. The pre-send checks say them; sending
 * keeps to them, waiting out the quiet hours and the daily limit, pausing
 * once the plan's month is used up, leaving out the countries campaigns are
 * not sent to, holding back what the frequency cap does and trying a
 * refused e-mail again, not indefinitely.
 */
class MarketingSendingControlsTest extends TestCase
{
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const CAMPAIGNS = '/api/v1/marketing/campaigns';

    private const SENDING = '/api/v1/business-settings/marketing/sending';

    private const NONE = ['daily_limit' => null, 'campaign_limit' => null, 'frequency_cap' => null, 'frequency_days' => null, 'quiet_from' => null, 'quiet_until' => null, 'countries' => [], 'retries' => 2];

    private const REFUSED = 'carla@example.test';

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

        // 12:00 in Dhaka.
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

    private function controls(array $data): TestResponse
    {
        return $this->putJson(self::SENDING, [...self::NONE, ...$data]);
    }

    /** The business's plan - and the version it is on - giving $limit campaign e-mails a month. */
    private function allowance(?int $limit): void
    {
        Package::query()->whereKey($this->business->package_id)->update(['marketing_email_limit' => $limit]);
        PackageVersion::query()->where('package_id', $this->business->package_id)->update(['marketing_email_limit' => $limit]);
    }

    private function contact(string $name, ?string $email, array $more = []): int
    {
        return Contact::query()->create(['workspace_id' => $this->business->id, 'contact_type' => 'individual', 'role' => 'customer', 'name' => $name, 'email' => $email, 'is_active' => true, ...$more])->id;
    }

    /** Contacts agreed to Newsletters by e-mail, each [address, country]: their ids. */
    private function agreed(array $people): array
    {
        return array_map(function (array $person) {
            $id = $this->contact(ucfirst(strtok($person[0], '@')).' Khan', $person[0], ['billing_country' => $person[1] ?? null]);

            DB::table('marketing_consents')->insert([
                'workspace_id' => $this->business->id, 'contact_id' => $id, 'purpose_id' => $this->newsletters, 'channel' => 'email', 'status' => 'given',
                'source'       => 'web_form', 'recorded_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);

            return $id;
        }, $people);
    }

    /** A campaign of $name to $people (see agreed()). */
    private function ready(string $name, array $people): int
    {
        $audience = Audience::query()->create(['workspace_id' => $this->business->id, 'name' => "{$name} List", 'type' => Audience::STATIC])->id;
        DB::table('audience_contacts')->insert(array_map(fn (int $contact) => ['audience_id' => $audience, 'contact_id' => $contact, 'added_at' => now()], array_values($this->agreed($people))));
        $template = $this->postJson('/api/v1/marketing/templates', ['name' => "{$name} Letter", 'default_language' => 'en', 'status' => 'active', 'subject' => 'News for {{first_name}}', 'content' => '<p>Hello {{first_name}}.</p>'])
            ->assertCreated()->json('data.id');

        return $this->postJson(self::CAMPAIGNS, ['name' => $name, 'audience_id' => $audience, 'consent_purpose_id' => $this->newsletters, 'template_id' => $template])->assertCreated()->json('data.id');
    }

    /** A campaign e-mail the business sent $address at $at (UTC), in campaign $campaign. */
    private function sent(int $campaign, string $address, string $at): void
    {
        DB::table('marketing_campaign_messages')->insert([
            'workspace_id' => $this->business->id, 'campaign_id' => $campaign, 'channel' => 'email', 'address' => $address,
            'status'       => 'sent', 'sent_at' => $at, 'created_at' => $at, 'updated_at' => $at,
        ]);
    }

    /** Campaign $id's checks: key => [status, message]. */
    private function checks(int $id): Collection
    {
        return collect($this->getJson(self::CAMPAIGNS."/{$id}/checks")->assertOk()->json('data.checks'))->mapWithKeys(fn (array $check) => [$check['key'] => [$check['status'], $check['message']]]);
    }

    /** Campaign $id's messages: address => [status, why]. */
    private function messages(int $id): array
    {
        return MarketingCampaignMessage::query()->where('campaign_id', $id)->orderBy('id')->get()
            ->mapWithKeys(fn (MarketingCampaignMessage $message) => [$message->address => [$message->status, $message->failure_reason]])->all();
    }

    private function deliver(int $campaign): void
    {
        (new SendMarketingCampaign($campaign))->handle(app(MarketingCampaignSending::class));
    }

    private function member(array $permissions): User
    {
        $user = User::factory()->create(['first_name' => 'Rafi', 'last_name' => 'Ahmed']);
        $role = $this->business->roles()->create(['name' => 'Role '.$user->id, 'permissions' => $permissions]);
        $this->business->members()->create(['user_id' => $user->id, 'status' => 'active', 'role_id' => $role->id, 'location_access' => WorkspaceMember::ALL_LOCATIONS]);

        return $user;
    }

    public function test_the_sending_controls_are_set_in_settings(): void
    {
        $this->getJson(self::SENDING)->assertOk()->assertExactJson(['data' => [...self::NONE, 'timezone' => 'Asia/Dhaka', 'allowance' => ['limit' => null, 'used' => 0]]]);

        $this->controls(['daily_limit' => 0, 'campaign_limit' => 'many', 'frequency_cap' => 51, 'quiet_from' => '21:00', 'quiet_until' => '25:00', 'countries' => ['XX'], 'retries' => 4])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'daily_limit'    => 'Enter a whole number of e-mails a day, or leave it empty for no limit.',
                'campaign_limit' => 'Enter a whole number of recipients, or leave it empty for no limit.',
                'frequency_cap'  => 'Enter from 1 to 50 campaign e-mails, or leave it empty for no cap.',
                'frequency_days' => 'Say over how many days, from 1 to 90.',
                'quiet_until'    => 'Enter a time as hours and minutes, such as 21:00.',
                'countries.0'    => 'Choose countries from the list.',
                'retries'        => 'Choose from 0 to 3 more tries.',
            ]);
        $this->controls(['quiet_from' => '21:00'])->assertUnprocessable()->assertJsonValidationErrors(['quiet_until' => 'Give the quiet hours\' end too, or neither.']);
        $this->controls(['quiet_from' => '21:00', 'quiet_until' => '21:00'])->assertUnprocessable()->assertJsonValidationErrors(['quiet_until' => 'Choose an end other than the start.']);
        $this->controls(['countries' => ['DE', 'DE']])->assertUnprocessable()->assertJsonValidationErrors(['countries.0' => 'Choose each country once.']);

        $this->allowance(2000);
        $saved = $this->controls(['daily_limit' => 500, 'campaign_limit' => 1500, 'frequency_cap' => 3, 'frequency_days' => 7, 'quiet_from' => '21:00', 'quiet_until' => '08:00', 'countries' => ['DE', 'FR'], 'retries' => 1])
            ->assertOk()
            ->assertJsonPath('message', 'Sending controls saved.');
        $this->assertSame([
            'daily_limit' => 500, 'campaign_limit' => 1500, 'frequency_cap' => 3, 'frequency_days' => 7, 'quiet_from' => '21:00', 'quiet_until' => '08:00',
            'countries'   => ['DE', 'FR'], 'retries' => 1, 'timezone' => 'Asia/Dhaka', 'allowance' => ['limit' => 2000, 'used' => 0],
        ], $saved->json('data'));
        $log = ActivityLog::query()->where('description', 'Updated the campaigns\' sending controls')->latest('id')->sole();
        $this->assertSame(['daily_limit', 'campaign_limit', 'frequency_cap', 'frequency_days', 'quiet_from', 'quiet_until', 'excluded_countries', 'retries'], array_column($log->properties['changes'], 'setting'));

        // A frequency cap's days go with it; no limit is empty.
        $this->controls(['frequency_days' => 7, 'retries' => 0])->assertOk()->assertJsonPath('data.frequency_days', null)->assertJsonPath('data.daily_limit', null)->assertJsonPath('data.retries', 0);

        // Under Manage Marketing Settings.
        Sanctum::actingAs($this->member(['marketing.marketing.view', 'marketing.campaigns.send']));
        $this->getJson(self::SENDING)->assertForbidden();
        $this->putJson(self::SENDING, self::NONE)->assertForbidden();
    }

    public function test_the_checks_say_the_sending_controls(): void
    {
        $earlier = $this->ready('Earlier', []);
        $id      = $this->ready('Spring Sale', [['asha@example.test', 'BD'], ['bilal@example.test', 'DE'], [self::REFUSED, 'FR'], ['dina@example.test']]);

        // None set: what the checks say.
        $checks = $this->checks($id);
        $this->assertSame(['ok', 'None set: an address may get any number of campaign e-mails.'], $checks['frequency']);
        $this->assertSame(['ok', 'None set: its e-mails go out as fast as izSuite sends them.'], $checks['daily']);
        $this->assertSame(['ok', 'Your plan has no monthly limit on campaign e-mails.'], $checks['allowance']);
        $this->assertArrayNotHasKey('countries', $checks->all());

        // This month: Dina two days ago, Omar today (11:00 in Dhaka), Priya and Rumi before.
        $this->sent($earlier, 'dina@example.test', '2026-11-18 06:00:00');
        $this->sent($earlier, 'omar@example.test', '2026-11-20 05:00:00');
        $this->sent($earlier, 'priya@example.test', '2026-11-05 06:00:00');
        $this->sent($earlier, 'rumi@example.test', '2026-11-06 06:00:00');
        $this->allowance(5);
        $this->controls(['daily_limit' => 2, 'campaign_limit' => 1, 'frequency_cap' => 1, 'frequency_days' => 7, 'quiet_from' => '11:00', 'quiet_until' => '13:00', 'countries' => ['DE', 'FR']])->assertOk();

        $checks = $this->checks($id);
        $this->assertSame(['ok', '2 of them are in the countries campaigns are not sent to: left out.'], $checks['countries']);
        $this->assertSame(['ok', 'Each has an e-mail address.'], $checks['addresses']);
        $this->assertSame(['problem', 'About 2 recipients: more than the 1 a campaign may reach. Narrow its audience, or raise the limit in Settings.'], $checks['recipients']);
        $this->assertSame(['warning', '1 of them has already had 1 campaign e-mail in 7 days, the frequency cap: they are skipped.'], $checks['frequency']);
        $this->assertSame(['warning', 'About 2 recipients, with 1 of today\'s 2 e-mails left: the rest go out on the days after, 2 a day.'], $checks['daily']);
        $this->assertSame(['warning', 'About 2 recipients, with 1 of your plan\'s 5 campaign e-mails left this month: it pauses once they are used up.'], $checks['allowance']);
        $this->assertSame(['warning', 'It is the quiet hours, 11:00 to 13:00, in Asia/Dhaka: sent now, it starts going out at 13:00.'], $checks['timing']);
        $this->assertSame(['mail', 'sender', 'audience', 'consent', 'suppression', 'addresses', 'countries', 'recipients', 'unsubscribe', 'template', 'variables', 'frequency', 'daily', 'allowance', 'cost', 'timing'], $checks->keys()->all());

        // Over the campaign limit, it does not go out.
        $this->postJson(self::CAMPAIGNS."/{$id}/send")->assertUnprocessable()
            ->assertJsonValidationErrors(['recipients' => 'About 2 recipients: more than the 1 a campaign may reach. Narrow its audience, or raise the limit in Settings.']);

        // Within it, scheduled in the quiet hours - and the plan's month used up.
        $this->controls(['campaign_limit' => 2, 'quiet_from' => '11:00', 'quiet_until' => '13:00', 'countries' => ['DE', 'FR']])->assertOk();
        $this->postJson(self::CAMPAIGNS."/{$id}/schedule", ['send_on' => '2026-11-21', 'send_time' => '12:30'])->assertOk();
        $this->sent($earlier, 'sami@example.test', '2026-11-10 06:00:00');

        $checks = $this->checks($id);
        $this->assertSame(['ok', 'About 2 recipients.'], $checks['recipients']);
        $this->assertSame(['problem', 'This month\'s 5 campaign e-mails on your plan are used up: it can go out next month, or on a plan with more.'], $checks['allowance']);
        $this->assertSame(['warning', 'Goes out on 21 Nov 2026, 12:30, Asia/Dhaka - in the quiet hours, 11:00 to 13:00: it starts at 13:00.'], $checks['timing']);

        // Quiet hours not now: said with its time.
        $this->controls(['quiet_from' => '21:00', 'quiet_until' => '08:00'])->assertOk();
        $this->assertSame(['ok', 'Goes out on 21 Nov 2026, 12:30, Asia/Dhaka. No campaign e-mails go out in the quiet hours, 21:00 to 08:00.'], $this->checks($id)['timing']);
    }

    public function test_sending_waits_out_the_daily_limit_and_the_quiet_hours(): void
    {
        $this->controls(['daily_limit' => 2, 'quiet_from' => '21:00', 'quiet_until' => '08:00'])->assertOk();
        $id = $this->ready('Spring Sale', [['asha@example.test'], ['bilal@example.test'], ['dina@example.test']]);

        $this->postJson(self::CAMPAIGNS."/{$id}/send")->assertOk();

        // Two today; the third waits for tomorrow - 00:00 in Dhaka.
        $this->assertSame(['sent', 'sent', 'queued'], array_column($this->messages($id), 0));
        $campaign = $this->getJson(self::CAMPAIGNS."/{$id}")->assertOk();
        $this->assertSame(['sending', ['for' => 'daily_limit', 'until' => '2026-11-20T18:00:00+00:00']], [$campaign->json('data.status'), $campaign->json('data.waiting')]);

        // Waiting is not stalling: the scheduler leaves it until then.
        $this->travel(30)->minutes();
        app(MarketingCampaignSending::class)->startDue();
        $this->assertSame('queued', MarketingCampaignMessage::query()->where('address', 'dina@example.test')->value('status'));

        // At midnight it is the quiet hours: it waits for 08:00.
        $this->travelTo(Carbon::parse('2026-11-20 18:00:00', 'UTC'));
        app(MarketingCampaignSending::class)->startDue();
        $this->assertSame(['for' => 'quiet_hours', 'until' => '2026-11-21T02:00:00+00:00'], $this->getJson(self::CAMPAIGNS."/{$id}")->json('data.waiting'));
        $this->assertSame('queued', MarketingCampaignMessage::query()->where('address', 'dina@example.test')->value('status'));

        $this->travelTo(Carbon::parse('2026-11-21 02:00:00', 'UTC'));
        app(MarketingCampaignSending::class)->startDue();
        $done = $this->getJson(self::CAMPAIGNS."/{$id}")->assertOk();
        $this->assertSame(['sent', null], [$done->json('data.status'), $done->json('data.waiting')]);
        $this->assertSame(['sent', 'sent', 'sent'], array_column($this->messages($id), 0));
    }

    public function test_a_campaign_pauses_once_the_plans_month_is_used_up(): void
    {
        $this->allowance(2);
        $id = $this->ready('Spring Sale', [['asha@example.test'], ['bilal@example.test'], ['dina@example.test']]);

        $this->postJson(self::CAMPAIGNS."/{$id}/send")->assertOk();

        $why      = 'The 2 campaign e-mails a month on the business\'s plan are used up for this month: resume it next month, or once on a plan with more.';
        $campaign = $this->getJson(self::CAMPAIGNS."/{$id}")->assertOk();
        $this->assertSame(['paused', null, $why], [$campaign->json('data.status'), $campaign->json('data.paused.by'), $campaign->json('data.failure_reason')]);
        $this->assertSame(['sent', 'sent', 'queued'], array_column($this->messages($id), 0));
        $this->assertSame(['limit' => 2, 'used' => 2], $this->getJson(self::SENDING)->json('data.allowance'));

        // Resumed this month, it would only pause again.
        $this->postJson(self::CAMPAIGNS."/{$id}/resume")->assertUnprocessable()->assertJsonValidationErrors(['status' => $why]);

        // Next month - 1 December in Dhaka - it goes on.
        $this->travelTo(Carbon::parse('2026-11-30 18:00:00', 'UTC'));
        $this->postJson(self::CAMPAIGNS."/{$id}/resume")->assertOk();
        $this->assertSame('sent', $this->getJson(self::CAMPAIGNS."/{$id}")->json('data.status'));
        $this->assertSame(['sent', 'sent', 'sent'], array_column($this->messages($id), 0));
    }

    public function test_each_message_keeps_to_the_countries_the_frequency_cap_and_the_tries(): void
    {
        Mail::extend('picky', fn () => new class(self::REFUSED) extends AbstractTransport
        {
            public function __construct(private string $refused)
            {
                parent::__construct();
            }

            protected function doSend(SentMessage $message): void
            {
                foreach ($message->getEnvelope()->getRecipients() as $recipient) {
                    if ($recipient->getAddress() === $this->refused) {
                        throw new TransportException('451 Try again later');
                    }
                }
            }

            public function __toString(): string
            {
                return 'picky://';
            }
        });
        config(['mail.mailers.picky' => ['transport' => 'picky'], 'mail.default' => 'picky']);

        $this->controls(['frequency_cap' => 1, 'frequency_days' => 7, 'countries' => ['DE'], 'retries' => 1])->assertOk();
        $earlier = $this->ready('Earlier', []);
        $id      = $this->ready('Spring Sale', [['asha@example.test', 'BD'], ['bilal@example.test', 'DE'], [self::REFUSED, 'BD'], ['dina@example.test'], ['eva@example.test', 'BD']]);
        $this->sent($earlier, 'dina@example.test', '2026-11-19 06:00:00');

        Queue::fake();
        $this->postJson(self::CAMPAIGNS."/{$id}/send")->assertOk();

        // Bilal, in Germany, is left out. Before their turn, Asha moves there.
        $this->assertSame(['asha@example.test', self::REFUSED, 'dina@example.test', 'eva@example.test'], array_keys($this->messages($id)));
        Contact::query()->where('email', 'asha@example.test')->update(['billing_country' => 'DE']);

        $this->deliver($id);
        $this->deliver($id);

        $this->assertSame([
            'asha@example.test' => ['skipped', 'Its contact is now in Germany, where campaigns are not sent.'],
            self::REFUSED       => ['queued', 'The mail service refused it: 451 Try again later'],
            'dina@example.test' => ['skipped', 'Its address already had 1 campaign e-mail in 7 days, the frequency cap.'],
            'eva@example.test'  => ['sent', null],
        ], $this->messages($id));
        $carla = collect($this->getJson(self::CAMPAIGNS."/{$id}/messages?status=queued")->assertOk()->json('data'))->sole();
        $this->assertSame([1, '2026-11-20T06:15:00+00:00'], [$carla['tries'], $carla['retry_at']]);
        $this->assertSame(['for' => 'retry', 'until' => '2026-11-20T06:15:00+00:00'], $this->getJson(self::CAMPAIGNS."/{$id}")->json('data.waiting'));

        // Tried again at its time, and refused again: its one more try used, it fails.
        $this->travel(15)->minutes();
        app(MarketingCampaignSending::class)->startDue();
        Queue::assertPushed(SendMarketingCampaign::class, fn (SendMarketingCampaign $job) => $job->campaignId === $id);
        $this->deliver($id);

        $this->assertSame(['failed', 'The mail service refused it: 451 Try again later'], $this->messages($id)[self::REFUSED]);
        $this->assertSame(2, MarketingCampaignMessage::query()->where('address', self::REFUSED)->value('attempts'));
        $done = $this->getJson(self::CAMPAIGNS."/{$id}")->assertOk();
        $this->assertSame(['sent', null], [$done->json('data.status'), $done->json('data.waiting')]);
        $this->assertSame('sent', MarketingCampaign::query()->find($id)->status);
    }

    public function test_izsuites_pace(): void
    {
        config(['marketing.per_minute' => 300]);
        $controls = app(MarketingSendingControls::class);

        $this->assertSame([10, 1, 0], [$controls->pace(50), $controls->pace(2), $controls->pace(0)]);
    }

    public function test_the_admin_sets_a_plans_campaign_emails_and_the_plans_say_them(): void
    {
        $admin = User::factory()->create(['role_id' => Role::SUPER_ADMIN_ID]);
        $plan  = Package::where('key', 'premium')->sole();
        $save  = fn (array $data) => $this->actingAs($admin)->putJson(route('admin.packages.update', $plan->id), ['name' => $plan->name, 'is_active' => 1, 'removes_branding' => (int) $plan->removes_branding, 'offers_monthly' => 1, ...$data]);

        $this->assertContains('marketing_email_limit', PackageVersion::TERMS);
        $save(['marketing_email_limit' => 0])->assertUnprocessable()->assertJsonValidationErrors(['marketing_email_limit' => 'Enter a whole number of at least 1, or leave it empty for no limit.']);
        $save(['marketing_email_limit' => 20000]);
        $this->assertSame(20000, $plan->fresh()->marketing_email_limit);
        $this->assertSame(20000, PackageVersion::where('package_id', $plan->id)->latest('id')->value('marketing_email_limit'));
        $this->actingAs($admin)->get(route('admin.packages.index'))->assertOk()->assertSee('20,000 campaign e-mails a month');
        $this->actingAs($admin)->get(route('admin.packages.edit', $plan->id))->assertOk()->assertSee('Campaign e-mails a month')->assertSee('name="marketing_email_limit"', false);

        Sanctum::actingAs($this->user);
        $plans = collect($this->getJson('/api/v1/catalog')->assertOk()->json('data.packages'))->keyBy('key');
        $this->assertSame([true, 20000], [$plans['premium']['markets'], $plans['premium']['marketing_email_limit']]);
        $this->assertNull($plans['starter']['marketing_email_limit']);
    }
}
