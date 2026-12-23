<?php

namespace Tests\Feature;

use App\Jobs\SendMarketingCampaign;
use App\Models\Admin\Language;
use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
use App\Models\User\Audience;
use App\Models\User\Contact;
use App\Models\User\MarketingCampaign;
use App\Models\User\MarketingCampaignMessage;
use App\Models\User\MarketingSetting;
use App\Models\User\MarketingSuppression;
use App\Models\User\MarketingUnsubscribeLink;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Models\User\WorkspaceMember;
use App\Services\Api\Marketing\MarketingCampaignSending;
use App\Support\FeatureCatalog;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Tests\Concerns\HoldsFeaturesBack;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 21 Phase C3a: a campaign's pre-send checks (21.13) and its sending
 * (21.15) - to those in its audience who agreed to its consent purpose by
 * e-mail, off the suppression list and with an address, each address once;
 * each message recorded, re-checked as it goes, and Sent, Skipped or
 * Failed; sent now, at its time, paused, resumed and stopped; tested on
 * members first; and what it used kept.
 */
class MarketingCampaignSendingTest extends TestCase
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
        Language::create(['name' => 'Bangla', 'code' => 'bn', 'native_name' => 'Bangla', 'is_default' => false, 'is_active' => true]);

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

    private function member(array $permissions, string $first = 'Rafi'): User
    {
        $user = User::factory()->create(['first_name' => $first, 'last_name' => 'Ahmed']);
        $role = $this->business->roles()->create(['name' => 'Role '.$user->id, 'permissions' => $permissions]);
        $this->business->members()->create(['user_id' => $user->id, 'status' => 'active', 'role_id' => $role->id, 'location_access' => WorkspaceMember::ALL_LOCATIONS]);

        return $user;
    }

    private function contact(string $name, ?string $email, array $more = []): int
    {
        return Contact::query()->create(['workspace_id' => $this->business->id, 'contact_type' => 'individual', 'role' => 'customer', 'name' => $name, 'email' => $email, 'is_active' => true, ...$more])->id;
    }

    /** Contact $contact's answer for Newsletters by e-mail. */
    private function answer(int $contact, string $status = 'given', ?string $expires = null): void
    {
        DB::table('marketing_consents')->insert([
            'workspace_id' => $this->business->id, 'contact_id' => $contact, 'purpose_id' => $this->newsletters, 'channel' => 'email', 'status' => $status,
            'source'       => 'web_form', 'recorded_at' => now(), 'expires_on' => $expires, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function audience(string $name, array $contacts): int
    {
        $id = Audience::query()->create(['workspace_id' => $this->business->id, 'name' => $name, 'type' => Audience::STATIC])->id;
        DB::table('audience_contacts')->insert(array_map(fn (int $contact) => ['audience_id' => $id, 'contact_id' => $contact, 'added_at' => now()], $contacts));

        return $id;
    }

    private function template(string $name, string $content = '<p>Hello {{first_name}}.</p>', array $more = []): int
    {
        return $this->postJson('/api/v1/marketing/templates', ['name' => $name, 'default_language' => 'en', 'status' => 'active', 'subject' => 'News for {{first_name}}', 'content' => $content, ...$more])
            ->assertCreated()->json('data.id');
    }

    private function campaign(int $audience, int $template, string $name = 'Spring Sale'): int
    {
        return $this->postJson(self::CAMPAIGNS, ['name' => $name, 'audience_id' => $audience, 'consent_purpose_id' => $this->newsletters, 'template_id' => $template])
            ->assertCreated()->json('data.id');
    }

    /** A campaign of $name to recipients with these addresses, each agreed to Newsletters. */
    private function ready(string $name, array $addresses): int
    {
        $contacts = array_map(function (string $address) {
            $id = $this->contact(ucfirst(strtok($address, '@')).' Khan', $address);
            $this->answer($id);

            return $id;
        }, $addresses);

        return $this->campaign($this->audience("{$name} List", $contacts), $this->template("{$name} Letter"), $name);
    }

    /** The e-mails the array mailer took. @return Collection<int, SentMessage> */
    private function mails(): Collection
    {
        return Mail::mailer('array')->getSymfonyTransport()->messages();
    }

    private function messages(int $campaign): Collection
    {
        return MarketingCampaignMessage::query()->where('campaign_id', $campaign)->orderBy('id')->get();
    }

    private function logged(): array
    {
        return ActivityLog::query()->where('model_type', MarketingCampaign::class)->orderBy('id')->pluck('description')->all();
    }

    private function deliver(int $campaign): void
    {
        (new SendMarketingCampaign($campaign))->handle(app(MarketingCampaignSending::class));
    }

    public function test_the_checks_count_whom_a_campaign_reaches_and_why_the_rest_are_left_out(): void
    {
        $asha    = $this->contact('Asha Rahman', 'asha@example.test', ['billing_city' => 'Dhaka']);
        $imran   = $this->contact('Imran Hossain', 'imran@example.test');
        $babul   = $this->contact('Babul Mia', 'babul@example.test');
        $chandni = $this->contact('Chandni Das', null);
        $dipu    = $this->contact('Dipu Roy', 'dipu@example.test');
        $era     = $this->contact('Era Sen', '  ASHA@example.test ');
        $faruk   = $this->contact('Faruk Ali', 'faruk@example.test');
        $gita    = $this->contact('Gita Paul', 'gita@example.test');
        $hasan   = $this->contact('Hasan Iqbal', 'hasan@example.test');

        foreach ([$asha, $imran, $babul, $chandni, $era, $faruk, $gita] as $agreed) {
            $this->answer($agreed);
        }
        $this->answer($gita, 'refused');
        $this->answer($hasan, 'given', '2026-11-19');
        Contact::query()->whereKey($faruk)->update(['is_active' => false]);
        MarketingSuppression::query()->create(['workspace_id' => $this->business->id, 'channel' => 'email', 'address' => 'babul@example.test', 'reason' => 'complaint']);

        $regulars = $this->audience('Regulars', [$asha, $imran, $babul, $chandni, $dipu, $era, $faruk, $gita, $hasan]);
        $id       = $this->campaign($regulars, $this->template('Spring Offer', '<p>Hello {{first_name}} in {{city}}.</p>'));

        $checks = $this->getJson(self::CAMPAIGNS."/{$id}/checks")->assertOk();
        $this->assertSame(['ready', 'recipients', 'checks', 'sample', 'languages'], array_keys($checks->json('data')));
        $this->assertSame([['code' => 'en', 'name' => 'English']], $checks->json('data.languages'));
        $this->assertTrue($checks->json('data.ready'));
        $this->assertSame(2, $checks->json('data.recipients'));
        $this->assertSame([
            'mail' => 'warning', 'sender' => 'ok', 'audience' => 'ok', 'consent' => 'ok', 'suppression' => 'ok', 'addresses' => 'warning', 'recipients' => 'ok',
            'unsubscribe' => 'ok', 'template' => 'ok', 'variables' => 'warning', 'frequency' => 'ok', 'daily' => 'ok', 'allowance' => 'ok', 'cost' => 'ok', 'timing' => 'ok',
        ], collect($checks->json('data.checks'))->pluck('status', 'key')->all());

        $said = collect($checks->json('data.checks'))->pluck('message', 'key');
        $this->assertSame('Regulars: 8 active contacts.', $said['audience']);
        $this->assertSame('5 of them agreed to Newsletters by e-mail.', $said['consent']);
        $this->assertSame('1 of them is on the suppression list or unsubscribed: left out.', $said['suppression']);
        $this->assertSame('1 has no e-mail address: left out. 1 shares an address with another contact: each address gets one e-mail.', $said['addresses']);
        $this->assertSame('About 2 recipients.', $said['recipients']);
        $this->assertSame('Spring Offer, active, in English.', $said['template']);
        $this->assertSame('1 has no City, which their e-mail uses without a fallback: they are skipped.', $said['variables']);
        $this->assertSame('Goes out now, or at the time it is scheduled for, in Asia/Dhaka.', $said['timing']);
        $this->assertSame([
            ['name' => 'Asha Rahman', 'address' => 'asha@example.test', 'language' => 'en'],
            ['name' => 'Imran Hossain', 'address' => 'imran@example.test', 'language' => 'en'],
        ], $checks->json('data.sample'));

        // What it lacks stops it going out.
        $bare = $this->postJson(self::CAMPAIGNS, ['name' => 'Bare'])->assertCreated()->json('data.id');
        $none = $this->getJson(self::CAMPAIGNS."/{$bare}/checks")->assertOk();
        $this->assertFalse($none->json('data.ready'));
        $this->assertSame(['audience' => 'problem', 'template' => 'problem'], collect($none->json('data.checks'))->where('status', 'problem')->pluck('status', 'key')->all());
        $this->postJson(self::CAMPAIGNS."/{$bare}/send")->assertUnprocessable()->assertJsonValidationErrors(['audience' => 'Choose its audience.', 'template' => 'Choose its template.']);
        $this->assertSame(0, MarketingCampaignMessage::query()->count());
    }

    public function test_a_campaign_sent_now_goes_to_each_address_once_and_records_each_message(): void
    {
        $asha  = $this->contact('Asha Rahman', 'asha@example.test', ['billing_city' => 'Dhaka']);
        $imran = $this->contact('Imran Hossain', 'imran@example.test');
        $era   = $this->contact('Era Sen', 'ASHA@example.test');
        $lina  = $this->contact('Lina Das', 'lina@example.test', ['billing_city' => 'Khulna', 'preferred_language' => 'bn']);
        foreach ([$asha, $imran, $era, $lina] as $agreed) {
            $this->answer($agreed);
        }
        $template = $this->template('Spring Offer', '<p>Hello {{first_name}} in {{city}}.</p>');
        $this->putJson("/api/v1/marketing/templates/{$template}/languages/bn", ['subject' => 'Khobor {{first_name}}', 'content' => '<p>Shubho {{first_name}}.</p>'])->assertSuccessful();
        $id     = $this->campaign($this->audience('Regulars', [$asha, $imran, $era, $lina]), $template);
        $sender = $this->member(['marketing.marketing.view', 'marketing.campaigns.send'], 'Sumi');
        Sanctum::actingAs($sender);

        $this->assertSame([['code' => 'en', 'name' => 'English'], ['code' => 'bn', 'name' => 'Bangla']], $this->getJson(self::CAMPAIGNS."/{$id}/checks")->assertOk()->json('data.languages'));
        $sent = $this->postJson(self::CAMPAIGNS."/{$id}/send")->assertOk()->assertJsonPath('message', 'Campaign going out.');
        $this->assertSame('sent', $sent->json('data.status'));
        $this->assertSame(['queued' => 0, 'sent' => 2, 'failed' => 0, 'skipped' => 1, 'cancelled' => 0], $sent->json('data.messages'));
        $this->assertSame('Sumi Ahmed', $sent->json('data.started.by'));
        $this->assertSame('now', $sent->json('data.send_method'));
        $this->assertNotNull($sent->json('data.finished_at'));
        $this->assertNull($sent->json('data.failure_reason'));

        // One e-mail an address, in the recipient's language, with one-click unsubscribe.
        $mails = $this->mails()->keyBy(fn (SentMessage $mail) => $mail->getOriginalMessage()->getTo()[0]->getAddress());
        $this->assertSame(['asha@example.test', 'lina@example.test'], $mails->keys()->sort()->values()->all());
        $email = $mails['asha@example.test']->getOriginalMessage();
        $this->assertSame('News for Asha', $email->getSubject());
        $this->assertSame('Main Business', $email->getFrom()[0]->getName());
        $this->assertStringContainsString('Hello Asha in Dhaka.', $email->getHtmlBody());
        $this->assertStringStartsWith('<http', $email->getHeaders()->get('List-Unsubscribe')->getBodyAsString());
        $this->assertSame('List-Unsubscribe=One-Click', $email->getHeaders()->get('List-Unsubscribe-Post')->getBodyAsString());
        $this->assertSame('Khobor Lina', $mails['lina@example.test']->getOriginalMessage()->getSubject());
        $this->assertSame(2, MarketingUnsubscribeLink::query()->where('source', 'campaign')->count());

        $messages = $this->messages($id)->keyBy('address');
        $this->assertSame(['asha@example.test', 'imran@example.test', 'lina@example.test'], $messages->keys()->sort()->values()->all());
        $this->assertSame(['sent', $asha, 'en', 'News for Asha', $mails['asha@example.test']->getMessageId()], [$messages['asha@example.test']->status, $messages['asha@example.test']->contact_id, $messages['asha@example.test']->language, $messages['asha@example.test']->subject, $messages['asha@example.test']->provider_reference]);
        $this->assertSame(['sent', 'bn'], [$messages['lina@example.test']->status, $messages['lina@example.test']->language]);
        $this->assertSame(['skipped', 'No City, which its e-mail uses without a fallback.'], [$messages['imran@example.test']->status, $messages['imran@example.test']->failure_reason]);

        // Its messages, listed.
        $list = $this->getJson(self::CAMPAIGNS."/{$id}/messages")->assertOk();
        $this->assertSame(['id', 'contact_id', 'contact', 'address', 'language', 'version', 'status', 'sent_at', 'reference', 'reason', 'tries', 'retry_at'], array_keys($list->json('data.0')));
        $this->assertSame(3, $list->json('pagination.total'));
        $this->assertSame(['Imran Hossain'], array_column($this->getJson(self::CAMPAIGNS."/{$id}/messages?status=skipped")->assertOk()->json('data'), 'contact'));
        $this->assertSame(['lina@example.test'], array_column($this->getJson(self::CAMPAIGNS."/{$id}/messages?search=lin")->assertOk()->json('data'), 'address'));
        $this->getJson(self::CAMPAIGNS."/{$id}/messages?status=lost")->assertUnprocessable()->assertJsonValidationErrors(['status' => 'Choose one of the statuses listed.']);

        $this->assertSame(['Added campaign Spring Sale', 'Sent campaign Spring Sale now, to 2 recipients', 'Campaign Spring Sale has gone out: 2 sent, 0 failed, 1 skipped'], $this->logged());

        // Once only; and kept, with what it used.
        $this->postJson(self::CAMPAIGNS."/{$id}/send")->assertUnprocessable()->assertJsonValidationErrors(['status' => 'It is Sent: it is not sent now.']);
        Sanctum::actingAs($this->user);
        $this->deleteJson(self::CAMPAIGNS."/{$id}")->assertUnprocessable()->assertJsonValidationErrors(['status' => 'It is Sent: it is kept, with its history.']);
        $this->deleteJson("/api/v1/marketing/templates/{$template}")->assertUnprocessable()
            ->assertJsonValidationErrors(['template' => 'Campaign Spring Sale sent e-mails with this template: it is kept, with its history. Make it inactive instead.']);
        $this->deleteJson("/api/v1/marketing/templates/{$template}/languages/bn")->assertUnprocessable()
            ->assertJsonValidationErrors(['language' => 'Campaign Spring Sale sent e-mails in Bangla: it is kept, with its history.']);
    }

    public function test_where_settings_ask_for_approval_only_an_approver_sends_now(): void
    {
        $id = $this->ready('Spring Sale', ['asha@example.test']);
        $this->putJson('/api/v1/business-settings/marketing', ['sender_name' => null, 'reply_to' => null, 'default_language' => null, 'campaign_approval' => true])->assertOk();

        Sanctum::actingAs($this->member(['marketing.marketing.view', 'marketing.campaigns.send']));
        $this->postJson(self::CAMPAIGNS."/{$id}/send")->assertUnprocessable()
            ->assertJsonValidationErrors(['status' => 'Campaigns wait for approval here: schedule it, which asks for it, or have someone who may approve campaigns send it.']);

        Sanctum::actingAs($this->member(['marketing.marketing.view', 'marketing.campaigns.send', 'marketing.campaigns.approve'], 'Tania'));
        $sent = $this->postJson(self::CAMPAIGNS."/{$id}/send")->assertOk();
        $this->assertSame(['sent', 'Tania Ahmed'], [$sent->json('data.status'), $sent->json('data.approved.by')]);
        $this->assertCount(1, $this->mails());
    }

    public function test_each_message_is_checked_again_as_it_goes_and_one_the_mail_service_refuses_fails(): void
    {
        Queue::fake([SendMarketingCampaign::class]);
        $id = $this->ready('Spring Sale', ['asha@example.test', 'kamal@example.test', 'lina@example.test', 'mitu@example.test', 'nila@example.test']);

        $going = $this->postJson(self::CAMPAIGNS."/{$id}/send")->assertOk();
        $this->assertSame(['sending', 5], [$going->json('data.status'), $going->json('data.messages.queued')]);
        Queue::assertPushed(SendMarketingCampaign::class, fn (SendMarketingCampaign $job) => $job->campaignId === $id);

        // Meanwhile: one refuses, one changes address, one is suppressed, one is merged into another.
        $contact = fn (string $address) => Contact::query()->where('email', $address)->value('id');
        $this->answer($contact('kamal@example.test'), 'refused');
        Contact::query()->whereKey($contact('lina@example.test'))->update(['email' => 'lina@new.test']);
        MarketingSuppression::query()->create(['workspace_id' => $this->business->id, 'channel' => 'email', 'address' => 'mitu@example.test', 'reason' => 'unsubscribed']);
        Contact::query()->whereKey($contact('nila@example.test'))->update(['merged_into_id' => $contact('asha@example.test')]);

        $this->deliver($id);

        $this->assertSame([
            'asha@example.test'  => ['sent', null],
            'kamal@example.test' => ['skipped', 'No longer to be sent marketing by e-mail: unsubscribed, on the suppression list, or its consent withdrawn.'],
            'lina@example.test'  => ['skipped', "Its contact's e-mail address changed."],
            'mitu@example.test'  => ['skipped', 'No longer to be sent marketing by e-mail: unsubscribed, on the suppression list, or its consent withdrawn.'],
            'nila@example.test'  => ['skipped', 'Its contact was deleted, merged or deactivated.'],
        ], $this->messages($id)->mapWithKeys(fn (MarketingCampaignMessage $message) => [$message->address => [$message->status, $message->failure_reason]])->all());
        $this->assertSame('sent', MarketingCampaign::query()->find($id)->status);

        // The mail service refusing each, and no more tries asked for (Phase C4a): Failed, and the campaign with them.
        MarketingSetting::query()->updateOrCreate(['workspace_id' => $this->business->id], ['retries' => 0]);
        Mail::extend('broken', fn () => new class extends AbstractTransport
        {
            protected function doSend(SentMessage $message): void
            {
                throw new TransportException('550 Mailbox unavailable');
            }

            public function __toString(): string
            {
                return 'broken://';
            }
        });
        config(['mail.mailers.broken' => ['transport' => 'broken'], 'mail.default' => 'broken']);
        $autumn = $this->ready('Autumn', ['omar@example.test', 'priya@example.test']);
        $this->postJson(self::CAMPAIGNS."/{$autumn}/send")->assertOk();
        $this->deliver($autumn);

        $this->assertSame(['failed', 'failed'], $this->messages($autumn)->pluck('status')->all());
        $this->assertSame('The mail service refused it: 550 Mailbox unavailable', $this->messages($autumn)->first()->failure_reason);
        $failed = $this->getJson(self::CAMPAIGNS."/{$autumn}")->assertOk();
        $this->assertSame(['failed', 'None went: 0 sent, 2 failed, 0 skipped.'], [$failed->json('data.status'), $failed->json('data.failure_reason')]);
        $this->assertContains('Campaign Autumn failed: none went - 0 sent, 2 failed, 0 skipped', $this->logged());
        // A failed one that sent nothing may be deleted.
        $this->deleteJson(self::CAMPAIGNS."/{$autumn}")->assertOk();
    }

    public function test_a_campaign_going_out_is_paused_resumed_and_stopped_and_keeps_what_it_uses(): void
    {
        Queue::fake([SendMarketingCampaign::class]);
        $id       = $this->ready('Spring Sale', ['asha@example.test', 'kamal@example.test']);
        $campaign = MarketingCampaign::query()->find($id);
        $this->postJson(self::CAMPAIGNS."/{$id}/send")->assertOk();

        // While it goes out, its template and audience stay.
        $this->putJson("/api/v1/marketing/templates/{$campaign->template_id}", ['name' => 'Spring Sale Letter', 'status' => 'inactive'])->assertUnprocessable()
            ->assertJsonValidationErrors(['status' => 'Campaign Spring Sale is going out with this template: let it finish, or stop it, first.']);
        $this->deleteJson("/api/v1/marketing/audiences/{$campaign->audience_id}")->assertUnprocessable()
            ->assertJsonValidationErrors(['audience' => 'Campaign Spring Sale is going out to this audience: let it finish, or stop it, first.']);
        $this->deleteJson(self::CAMPAIGNS."/{$id}")->assertUnprocessable();

        $paused = $this->postJson(self::CAMPAIGNS."/{$id}/pause")->assertOk()->assertJsonPath('message', 'Campaign paused.');
        $this->assertSame(['paused', 'Nadia Karim'], [$paused->json('data.status'), $paused->json('data.paused.by')]);
        $this->postJson(self::CAMPAIGNS."/{$id}/pause")->assertUnprocessable()->assertJsonValidationErrors(['status' => 'It is Paused: it is not going out.']);

        // Paused, nothing goes.
        $this->deliver($id);
        $this->assertCount(0, $this->mails());
        $this->assertSame(['queued', 'queued'], $this->messages($id)->pluck('status')->all());

        $this->postJson(self::CAMPAIGNS."/{$id}/resume")->assertOk()->assertJsonPath('data.status', 'sending')->assertJsonPath('data.paused', null);
        Queue::assertPushed(SendMarketingCampaign::class, 2);
        $this->postJson(self::CAMPAIGNS."/{$id}/resume")->assertUnprocessable()->assertJsonValidationErrors(['status' => 'It is Sending: it is not paused.']);
        $this->deliver($id);
        $this->assertSame(['sent', 2], [MarketingCampaign::query()->find($id)->status, $this->mails()->count()]);

        // Stopped: what is not sent never is; one that sent nothing may then be deleted.
        $autumn = $this->ready('Autumn', ['omar@example.test', 'priya@example.test']);
        $this->postJson(self::CAMPAIGNS."/{$autumn}/stop")->assertUnprocessable()->assertJsonValidationErrors(['status' => 'It is Draft: it is not going out.']);
        $this->postJson(self::CAMPAIGNS."/{$autumn}/send")->assertOk();
        $this->postJson(self::CAMPAIGNS."/{$autumn}/stop")->assertOk()->assertJsonPath('message', 'Campaign stopped.')->assertJsonPath('data.status', 'cancelled');
        $this->assertSame(['cancelled', 'cancelled'], $this->messages($autumn)->pluck('status')->all());
        $this->deliver($autumn);
        $this->assertCount(2, $this->mails());
        $this->deleteJson(self::CAMPAIGNS."/{$autumn}")->assertOk();

        // One that sent some is kept.
        $winter = $this->ready('Winter', ['rumi@example.test', 'sara@example.test']);
        $this->postJson(self::CAMPAIGNS."/{$winter}/send")->assertOk();
        $this->postJson(self::CAMPAIGNS."/{$winter}/pause")->assertOk();
        $this->messages($winter)->first()->update(['status' => 'sent']);
        $this->postJson(self::CAMPAIGNS."/{$winter}/stop")->assertOk();
        $this->deleteJson(self::CAMPAIGNS."/{$winter}")->assertUnprocessable()->assertJsonValidationErrors(['status' => 'It sent 1 e-mail: it is kept, with its history.']);

        $this->assertSame([
            'Paused campaign Spring Sale', 'Resumed campaign Spring Sale', 'Campaign Spring Sale has gone out: 2 sent, 0 failed, 0 skipped',
            'Stopped campaign Autumn: 2 messages not sent', 'Paused campaign Winter', 'Stopped campaign Winter: 1 message not sent',
        ], array_values(array_filter($this->logged(), fn (string $line) => preg_match('/^(Paused|Resumed|Stopped|Campaign)/', $line))));
    }

    public function test_scheduled_campaigns_go_out_at_their_time_fail_when_they_cannot_and_pause_with_marketing(): void
    {
        $spring = $this->ready('Spring Sale', ['asha@example.test']);
        $this->postJson(self::CAMPAIGNS."/{$spring}/schedule", ['send_on' => '2026-11-20', 'send_time' => '13:00'])->assertOk();

        $this->artisan('marketing:send-scheduled')->expectsOutput('Started 0 campaigns.')->assertSuccessful();
        $this->travelTo(Carbon::parse('2026-11-20 07:00:30', 'UTC'));
        $this->artisan('marketing:send-scheduled')->expectsOutput('Started 1 campaign.')->assertSuccessful();
        $sent = $this->getJson(self::CAMPAIGNS."/{$spring}")->assertOk();
        $this->assertSame(['sent', null, 'schedule'], [$sent->json('data.status'), $sent->json('data.started.by'), $sent->json('data.send_method')]);
        $this->assertContains('Campaign Spring Sale started going out at its time, to 1 recipient', $this->logged());

        // Nobody left to send it to at its time: Failed, with why; back to a draft to be put right.
        $autumn = $this->ready('Autumn', ['omar@example.test']);
        $this->postJson(self::CAMPAIGNS."/{$autumn}/schedule", ['send_on' => '2026-11-20', 'send_time' => '14:00'])->assertOk();
        $this->answer(Contact::query()->where('email', 'omar@example.test')->value('id'), 'refused');
        $this->travelTo(Carbon::parse('2026-11-20 08:00:00', 'UTC'));
        $this->artisan('marketing:send-scheduled')->expectsOutput('Started 0 campaigns.')->assertSuccessful();
        $failed = $this->getJson(self::CAMPAIGNS."/{$autumn}")->assertOk();
        $this->assertSame(['failed', 'It did not go out at its time: None of them agreed to Newsletters by e-mail. Nobody to send it to.'], [$failed->json('data.status'), $failed->json('data.failure_reason')]);
        $this->postJson(self::CAMPAIGNS."/{$autumn}/unschedule")->assertOk()->assertJsonPath('data.status', 'draft')->assertJsonPath('data.failure_reason', null);
        $this->assertContains('Took campaign Autumn back to a draft', $this->logged());

        // Marketing turned off pauses one scheduled; resumed, it is back on its schedule while its time is ahead.
        $winter = $this->ready('Winter', ['rumi@example.test']);
        $this->postJson(self::CAMPAIGNS."/{$winter}/schedule", ['send_on' => '2026-11-21', 'send_time' => '10:00'])->assertOk();
        $this->postJson('/api/v1/apps/marketing/deactivate')->assertOk();
        $paused = $this->getJson(self::CAMPAIGNS."/{$winter}")->assertOk();
        $this->assertSame(['paused', 'Marketing was turned off.', null], [$paused->json('data.status'), $paused->json('data.failure_reason'), $paused->json('data.paused.by')]);
        $this->postJson(self::CAMPAIGNS."/{$winter}/resume")->assertForbidden();
        $this->postJson('/api/v1/apps/marketing/activate')->assertOk();
        $this->postJson(self::CAMPAIGNS."/{$winter}/resume")->assertOk()->assertJsonPath('data.status', 'scheduled')->assertJsonPath('data.failure_reason', null);
        $this->travelTo(Carbon::parse('2026-11-21 04:00:00', 'UTC'));
        $this->artisan('marketing:send-scheduled')->expectsOutput('Started 1 campaign.')->assertSuccessful();
        $this->assertSame('sent', MarketingCampaign::query()->find($winter)->status);
        $this->assertContains('Paused campaign Winter: Marketing was turned off.', $this->logged());
        $this->assertContains('Resumed campaign Winter: it goes out at its time', $this->logged());
    }

    public function test_held_back_by_izsuite_none_goes_out_and_each_waits_for_someone_to_resume_it(): void
    {
        Queue::fake([SendMarketingCampaign::class]);
        $spring = $this->ready('Spring Sale', ['asha@example.test']);
        $this->postJson(self::CAMPAIGNS."/{$spring}/send")->assertOk();
        $winter = $this->ready('Winter', ['rumi@example.test']);
        $this->postJson(self::CAMPAIGNS."/{$winter}/schedule", ['send_on' => '2026-11-21', 'send_time' => '10:00'])->assertOk();

        // One on its way stops where it is, one whose time comes is not started: both say why. Their pages are closed.
        $this->holdBack(FeatureCatalog::CAMPAIGNS);
        $this->deliver($spring);
        $this->travelTo(Carbon::parse('2026-11-21 04:00:00', 'UTC'));
        $this->artisan('marketing:send-scheduled')->expectsOutput('Started 0 campaigns.')->assertSuccessful();
        foreach ([$spring, $winter] as $id) {
            $this->assertSame(['paused', MarketingCampaign::HELD_BACK], [MarketingCampaign::query()->find($id)->status, MarketingCampaign::query()->find($id)->failure_reason]);
        }
        $this->assertCount(0, $this->mails());
        $this->getJson(self::CAMPAIGNS)->assertForbidden()->assertJsonPath('message', FeatureCatalog::CLOSED);
        $this->postJson(self::CAMPAIGNS."/{$spring}/resume")->assertForbidden()->assertJsonPath('message', FeatureCatalog::CLOSED);

        // On again, each is resumed as it was, and goes to its recipient once.
        $this->giveBack(FeatureCatalog::CAMPAIGNS);
        foreach ([$spring, $winter] as $id) {
            $this->postJson(self::CAMPAIGNS."/{$id}/resume")->assertOk()->assertJsonPath('data.failure_reason', null);
            $this->deliver($id);
            $this->assertSame(['sent', ['sent']], [MarketingCampaign::query()->find($id)->status, $this->messages($id)->pluck('status')->all()]);
        }
        $this->assertCount(2, $this->mails());
    }

    public function test_a_run_that_finds_another_under_way_waits_and_one_that_died_is_sent_on(): void
    {
        Queue::fake([SendMarketingCampaign::class]);
        $id = $this->ready('Spring Sale', ['asha@example.test']);
        $this->postJson(self::CAMPAIGNS."/{$id}/send")->assertOk();
        Queue::assertPushed(SendMarketingCampaign::class, 1);

        // Another run holds it: this one tries again in a minute.
        $lock = Cache::lock("marketing-campaign:{$id}", 600);
        $this->assertTrue($lock->get());
        $this->deliver($id);
        Queue::assertPushed(SendMarketingCampaign::class, fn (SendMarketingCampaign $job) => $job->delay !== null);
        $this->assertSame(['queued'], $this->messages($id)->pluck('status')->all());
        $lock->release();

        // Nothing sent for a quarter of an hour: the scheduler sends it on.
        $this->travel(10)->minutes();
        $this->artisan('marketing:send-scheduled')->assertSuccessful();
        Queue::assertPushed(SendMarketingCampaign::class, 2);
        $this->travel(6)->minutes();
        $this->artisan('marketing:send-scheduled')->assertSuccessful();
        Queue::assertPushed(SendMarketingCampaign::class, 3);
    }

    public function test_a_test_goes_to_members_of_the_business_only_marked_as_one(): void
    {
        $id     = $this->ready('Spring Sale', ['asha@example.test']);
        $member = $this->member(['marketing.marketing.view'], 'Rafi');

        $testers = $this->getJson(self::CAMPAIGNS.'/testers')->assertOk();
        $this->assertSame([['id' => $this->user->id, 'name' => 'Nadia Karim', 'email' => 'nadia@main.test'], ['id' => $member->id, 'name' => 'Rafi Ahmed', 'email' => $member->email]], $testers->json('data'));

        $this->postJson(self::CAMPAIGNS."/{$id}/test", ['member_ids' => [$this->user->id, $member->id]])->assertOk()
            ->assertJsonPath('message', 'Test sent.')->assertJsonPath('data.sent_to', ['Nadia Karim', 'Rafi Ahmed']);
        $this->assertSame(['nadia@main.test', $member->email], $this->mails()->map(fn (SentMessage $mail) => $mail->getOriginalMessage()->getTo()[0]->getAddress())->all());
        $email = $this->mails()->first()->getOriginalMessage();
        $this->assertStringStartsWith('[Test] News for ', $email->getSubject());
        $this->assertNull($email->getHeaders()->get('List-Unsubscribe'));
        $this->assertSame(0, MarketingCampaignMessage::query()->count());
        $this->assertSame('draft', MarketingCampaign::query()->find($id)->status);
        $this->assertContains('Sent a test of campaign Spring Sale to Nadia Karim and Rafi Ahmed', $this->logged());

        $stranger = User::factory()->create();
        $this->postJson(self::CAMPAIGNS."/{$id}/test", ['member_ids' => [$stranger->id]])->assertUnprocessable()->assertJsonValidationErrors(['member_ids' => 'Choose members of your business.']);
        $this->postJson(self::CAMPAIGNS."/{$id}/test", ['member_ids' => [1, 2, 3, 4, 5, 6]])->assertUnprocessable()->assertJsonValidationErrors(['member_ids' => 'A test goes to at most 5 members.']);
        $this->postJson(self::CAMPAIGNS."/{$id}/test", ['member_ids' => []])->assertUnprocessable()->assertJsonValidationErrors(['member_ids' => 'Choose whom to send the test to.']);
        $bare = $this->postJson(self::CAMPAIGNS, ['name' => 'Bare'])->assertCreated()->json('data.id');
        $this->postJson(self::CAMPAIGNS."/{$bare}/test", ['member_ids' => [$this->user->id]])->assertUnprocessable()->assertJsonValidationErrors(['template_id' => 'Choose its template first.']);
    }

    public function test_who_may_check_test_and_send_and_what_marketing_turned_off_leaves(): void
    {
        Queue::fake([SendMarketingCampaign::class]);
        $id = $this->ready('Spring Sale', ['asha@example.test']);

        Sanctum::actingAs($this->member(['marketing.marketing.view']));
        $this->getJson(self::CAMPAIGNS."/{$id}/checks")->assertOk();
        $this->getJson(self::CAMPAIGNS."/{$id}/messages")->assertOk();
        $this->getJson(self::CAMPAIGNS.'/testers')->assertForbidden();
        foreach (['send', 'pause', 'resume', 'stop'] as $act) {
            $this->postJson(self::CAMPAIGNS."/{$id}/{$act}")->assertForbidden();
        }
        $this->postJson(self::CAMPAIGNS."/{$id}/test", ['member_ids' => [$this->user->id]])->assertForbidden();

        Sanctum::actingAs($this->member(['marketing.marketing.view', 'marketing.campaigns.create'], 'Tania'));
        $this->getJson(self::CAMPAIGNS.'/testers')->assertOk();
        $this->postJson(self::CAMPAIGNS."/{$id}/test", ['member_ids' => [$this->user->id]])->assertOk();
        $this->postJson(self::CAMPAIGNS."/{$id}/send")->assertForbidden();

        Sanctum::actingAs($this->member(['marketing.marketing.view', 'marketing.campaigns.send'], 'Sumi'));
        $this->postJson(self::CAMPAIGNS."/{$id}/send")->assertOk();
        $this->postJson(self::CAMPAIGNS."/{$id}/pause")->assertOk();

        // Marketing off: still read, no longer sent.
        Sanctum::actingAs($this->user);
        $this->postJson('/api/v1/apps/marketing/deactivate')->assertOk();
        $this->getJson(self::CAMPAIGNS."/{$id}/checks")->assertOk();
        $this->getJson(self::CAMPAIGNS."/{$id}/messages")->assertOk()->assertJsonCount(1, 'data');
        $this->postJson(self::CAMPAIGNS."/{$id}/resume")->assertForbidden();
        $this->postJson(self::CAMPAIGNS."/{$id}/test", ['member_ids' => [$this->user->id]])->assertForbidden();
    }
}
