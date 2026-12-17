<?php

namespace Tests\Feature;

use App\Models\Admin\Language;
use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
use App\Models\User\Audience;
use App\Models\User\Contact;
use App\Models\User\CrmActivity;
use App\Models\User\CrmLead;
use App\Models\User\Location;
use App\Models\User\MarketingCampaignMessage;
use App\Models\User\User;
use App\Models\Shared\UserNotification;
use App\Models\User\Workspace;
use App\Models\User\WorkspaceMember;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\Email;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 21 Phase D3a: a campaign's responses followed up in CRM (21.32, 17.27) -
 * what they make, chosen while CRM is on: a lead, given to a member or by the
 * rules, or a follow-up activity for the contact; made once for each
 * recipient on their click, an open lead of theirs taking it instead.
 */
class MarketingCampaignFollowUpTest extends TestCase
{
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const CAMPAIGNS = '/api/v1/marketing/campaigns';

    private const SHOP = 'https://shop.example.test/spring?size=m&colour=red';

    private const LETTER = '<p>Hello {{first_name}}. <a href="https://shop.example.test/spring?size=m&amp;colour=red">See the sale</a>.</p>';

    private User $user;

    private Workspace $business;

    private int $newsletters;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->offerSalesLite();
        $category = Application::sole()->category_id;
        Application::create(['app_key' => 'marketing', 'name' => 'Marketing', 'family_key' => 'marketing', 'edition' => 'full', 'category_id' => $category, 'sort_order' => 60, 'is_active' => true])
            ->packages()->attach(Package::pluck('id'));
        Application::create(['app_key' => 'crm', 'name' => 'CRM', 'family_key' => 'crm', 'edition' => 'full', 'category_id' => $category, 'sort_order' => 20, 'is_active' => true, 'status' => 'available'])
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
        $this->postJson('/api/v1/apps/crm/activate')->assertOk();
        $this->newsletters = collect($this->getJson(self::CAMPAIGNS.'/options')->assertOk()->json('data.purposes'))->firstWhere('name', 'Newsletters')['id'];
    }

    /** A draft campaign of $name, with the letter, to recipients with these addresses - each agreed to Newsletters. */
    private function campaign(string $name, array $addresses): int
    {
        $contacts = array_map(function (string $address) {
            $id = Contact::query()->create(['workspace_id' => $this->business->id, 'contact_type' => 'individual', 'role' => 'customer', 'name' => ucfirst(strtok($address, '@')).' Khan', 'email' => $address, 'is_active' => true])->id;
            DB::table('marketing_consents')->insert([
                'workspace_id' => $this->business->id, 'contact_id' => $id, 'purpose_id' => $this->newsletters, 'channel' => 'email', 'status' => 'given',
                'source'       => 'web_form', 'recorded_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);

            return $id;
        }, $addresses);

        $audience = Audience::query()->create(['workspace_id' => $this->business->id, 'name' => "{$name} List", 'type' => Audience::STATIC])->id;
        DB::table('audience_contacts')->insert(array_map(fn (int $contact) => ['audience_id' => $audience, 'contact_id' => $contact, 'added_at' => now()], $contacts));
        $template = $this->postJson('/api/v1/marketing/templates', ['name' => "{$name} Letter", 'default_language' => 'en', 'status' => 'active', 'subject' => 'News for {{first_name}}', 'content' => self::LETTER])
            ->assertCreated()->json('data.id');

        return $this->postJson(self::CAMPAIGNS, ['name' => $name, 'audience_id' => $audience, 'consent_purpose_id' => $this->newsletters, 'template_id' => $template])
            ->assertCreated()->json('data.id');
    }

    /** Campaign $id sent now: the link of each e-mail, by address. @return Collection<string, string> */
    private function send(int $id): Collection
    {
        Mail::mailer('array')->getSymfonyTransport()->flush();
        $this->postJson(self::CAMPAIGNS."/{$id}/send")->assertOk()->assertJsonPath('data.status', 'sent');

        return Mail::mailer('array')->getSymfonyTransport()->messages()->mapWithKeys(function (SentMessage $mail) {
            /** @var Email $email */
            $email = $mail->getOriginalMessage();
            $this->assertSame(1, preg_match('#/m/c/([A-Za-z0-9]{40})/0"#', $email->getHtmlBody(), $match));

            return [$email->getTo()[0]->getAddress() => "/m/c/{$match[1]}/0"];
        });
    }

    /** A member of the business with a role of $permissions. */
    private function member(array $permissions, array $fields = []): User
    {
        $user = User::factory()->create($fields);
        $role = $this->business->roles()->create(['name' => 'Role '.$user->id, 'permissions' => $permissions]);
        $this->business->members()->create(['user_id' => $user->id, 'status' => 'active', 'role_id' => $role->id, 'location_access' => WorkspaceMember::ALL_LOCATIONS]);

        return $user;
    }

    /** $user's role given $permissions instead. */
    private function allow(User $user, array $permissions): void
    {
        $this->business->roles()->where('name', 'Role '.$user->id)->update(['permissions' => json_encode($permissions)]);
    }

    private function followUp(int $id, ?string $action, ?int $userId = null): void
    {
        $this->putJson(self::CAMPAIGNS."/{$id}/follow-up", ['action' => $action, 'user_id' => $userId])->assertOk();
    }

    public function test_a_campaign_s_responses_are_followed_up_in_crm_as_chosen(): void
    {
        $id     = $this->campaign('Spring Sale', ['asha@example.test']);
        $url    = self::CAMPAIGNS."/{$id}/follow-up";
        $seller = $this->member(['crm.leads.view', 'crm.activities.view', 'contacts.view'], ['first_name' => 'Karim', 'last_name' => 'Ali']);
        $viewer = $this->member(['marketing.marketing.view', 'contacts.view'], ['first_name' => 'Rumi', 'last_name' => 'Das']);

        // Nothing, as a campaign starts - with who may own its leads and be given its activities.
        $shown = $this->getJson($url)->assertOk();
        $this->assertSame(['action', 'user', 'crm', 'uses_leads', 'tracks_clicks', 'owners', 'assignees', 'made'], array_keys($shown->json('data')));
        $this->assertSame([null, null, true, true, true, ['leads' => 0, 'activities' => 0]], [
            $shown->json('data.action'), $shown->json('data.user'), $shown->json('data.crm'), $shown->json('data.uses_leads'), $shown->json('data.tracks_clicks'), $shown->json('data.made'),
        ]);
        $this->assertSame([['id' => $seller->id, 'name' => 'Karim Ali'], ['id' => $this->user->id, 'name' => 'Nadia Karim']], $shown->json('data.owners'));
        $this->assertSame(['Karim Ali', 'Nadia Karim'], array_column($shown->json('data.assignees'), 'name'));

        // Refused: none named to plan activities for, one who may not view leads, a follow-up not offered.
        $this->putJson($url, ['action' => 'activity'])->assertUnprocessable()->assertJsonValidationErrors(['user_id' => 'Choose who follows its responses up.']);
        $this->putJson($url, ['action' => 'lead', 'user_id' => $viewer->id])->assertUnprocessable()
            ->assertJsonValidationErrors(['user_id' => "Choose an active member who may view leads at the campaign's location."]);
        $this->putJson($url, ['action' => 'activity', 'user_id' => $viewer->id])->assertUnprocessable()->assertJsonValidationErrors(['user_id' => 'Choose an active member who may view activities.']);
        $this->putJson($url, ['action' => 'call'])->assertUnprocessable()->assertJsonValidationErrors(['action' => 'Choose one of the follow-ups listed.']);
        $this->putJson($url, [])->assertUnprocessable()->assertJsonValidationErrors(['action' => 'Choose what its responses make in CRM.']);

        // Leads given to Karim: saved and logged.
        $saved = $this->putJson($url, ['action' => 'lead', 'user_id' => $seller->id])->assertOk()->assertJsonPath('message', 'Follow-up saved.');
        $this->assertSame(['lead', ['id' => $seller->id, 'name' => 'Karim Ali']], [$saved->json('data.action'), $saved->json('data.user')]);
        $this->assertSame("Set campaign Spring Sale's responses to make leads in CRM", ActivityLog::query()->latest('id')->value('description'));
        // Leads by the assignment rules: no one named.
        $this->putJson($url, ['action' => 'lead', 'user_id' => null])->assertOk()->assertJsonPath('data.user', null);

        // Whoever may view campaigns sees it, and changes it only if they may create them.
        Sanctum::actingAs($viewer);
        $this->getJson($url)->assertOk()->assertJsonPath('data.action', 'lead');
        $this->putJson($url, ['action' => null])->assertForbidden();
        Sanctum::actingAs($this->user);

        // Leads only while the business uses them.
        $this->putJson('/api/v1/business-settings/crm', ['mode' => 'opportunities'])->assertOk();
        $this->assertFalse($this->getJson($url)->json('data.uses_leads'));
        $this->putJson($url, ['action' => 'lead'])->assertUnprocessable()
            ->assertJsonValidationErrors(['action' => 'Your business does not use leads (Settings → CRM): plan a follow-up activity instead.']);
        $this->putJson($url, ['action' => 'activity', 'user_id' => $seller->id])->assertOk()->assertJsonPath('data.action', 'activity');

        // And only while CRM is on; none needs it.
        $this->postJson('/api/v1/apps/crm/deactivate')->assertOk();
        $off = $this->getJson($url)->assertOk();
        $this->assertSame([false, false, [], []], [$off->json('data.crm'), $off->json('data.uses_leads'), $off->json('data.owners'), $off->json('data.assignees')]);
        $this->putJson($url, ['action' => 'activity', 'user_id' => $seller->id])->assertUnprocessable()->assertJsonValidationErrors(['action' => 'Turn CRM on to follow its responses up there.']);
        $this->putJson($url, ['action' => null])->assertOk()->assertJsonPath('data.action', null);
        $this->assertSame("Stopped following up campaign Spring Sale's responses in CRM", ActivityLog::query()->latest('id')->value('description'));

        $this->getJson(self::CAMPAIGNS.'/999/follow-up')->assertNotFound();
    }

    public function test_a_recipient_s_click_makes_their_lead_once_or_goes_to_the_open_lead_they_have(): void
    {
        $seller  = $this->member(['crm.leads.view', 'crm.activities.view', 'contacts.view'], ['first_name' => 'Karim', 'last_name' => 'Ali']);
        $id      = $this->campaign('Spring Sale', ['asha@example.test', 'bina@example.test', 'cara@example.test', 'dina@example.test', 'esha@example.test']);
        $website = collect($this->getJson('/api/v1/crm/leads/options')->json('data.sources'))->firstWhere('name', 'Website')['id'];
        $cara    = $this->postJson('/api/v1/crm/leads', ['name' => 'Cara Khan', 'email' => 'Cara@Example.test', 'source_id' => $website])->assertCreated()->json('data.id');
        Contact::query()->where('email', 'bina@example.test')->update(['contact_type' => 'business', 'name' => 'Bina Traders', 'contact_person' => 'Bina Roy', 'phone' => '+8801711000002']);
        $this->followUp($id, 'lead', $seller->id);
        $links = $this->send($id);

        // Asha's click: a lead from her contact and the campaign, given to Karim - who hears of it - made once, however often she clicks.
        $this->get($links['asha@example.test'])->assertRedirect(self::SHOP);
        $this->get($links['asha@example.test'])->assertRedirect(self::SHOP);
        $asha = CrmLead::query()->where('email', 'asha@example.test')->sole();
        $this->assertSame(
            ['Asha Khan', null, 'Marketing Campaign', 'Spring Sale', $id, CrmLead::ASSIGNED, $seller->id, Location::query()->where('workspace_id', $this->business->id)->value('id')],
            [$asha->name, $asha->business_name, $asha->source->name, $asha->source_details, $asha->marketing_campaign_id, $asha->status, $asha->owner_id, $asha->location_id],
        );
        $this->assertSame('Clicked '.self::SHOP.' in the campaign e-mail Spring Sale on 20 Nov 2026.', $asha->notes);
        $this->assertSame($asha->id, MarketingCampaignMessage::query()->where('address', 'asha@example.test')->value('crm_lead_id'));
        $notice = UserNotification::query()->where('user_id', $seller->id)->where('trigger', 'leads.assigned')->sole();
        $this->assertSame(['A lead from Spring Sale: Asha Khan', "/crm/leads/{$asha->id}"], [$notice->title, $notice->link]);
        $this->assertTrue(ActivityLog::query()->where('description', 'Added the lead Asha Khan from the campaign Spring Sale')->exists());
        // Its page names the campaign.
        $this->getJson("/api/v1/crm/leads/{$asha->id}")->assertOk()->assertJsonPath('data.campaign', ['id' => $id, 'name' => 'Spring Sale']);

        // A company's: the person, the company its business name.
        $this->get($links['bina@example.test'])->assertRedirect(self::SHOP);
        $bina = CrmLead::query()->where('email', 'bina@example.test')->sole();
        $this->assertSame(['Bina Roy', 'Bina Traders', '+8801711000002'], [$bina->name, $bina->business_name, $bina->phone]);

        // Cara's open lead, whatever its e-mail's case: no other - it gains the campaign, its source kept, the response in its history.
        $this->get($links['cara@example.test'])->assertRedirect(self::SHOP);
        $this->assertSame(1, CrmLead::query()->whereRaw('LOWER(email) = ?', ['cara@example.test'])->count());
        $this->assertSame([$website, $id], [CrmLead::find($cara)->source_id, CrmLead::find($cara)->marketing_campaign_id]);
        $this->assertSame($cara, MarketingCampaignMessage::query()->where('address', 'cara@example.test')->value('crm_lead_id'));
        $this->assertTrue(ActivityLog::query()->where('description', 'Cara Khan responded to the campaign Spring Sale: clicked '.self::SHOP)->exists());
        $this->assertSame(['leads' => 3, 'activities' => 0], $this->getJson(self::CAMPAIGNS."/{$id}/follow-up")->json('data.made'));

        // Karim no longer one who may view leads: Dina's waits in the queue, as no assignment rule fits.
        $this->allow($seller, ['contacts.view']);
        $this->get($links['dina@example.test'])->assertRedirect(self::SHOP);
        $dina = CrmLead::query()->where('email', 'dina@example.test')->sole();
        $this->assertSame([CrmLead::NEW, null], [$dina->status, $dina->owner_id]);

        // Clicks no longer tracked: Esha's makes none.
        $this->putJson('/api/v1/business-settings/marketing', ['sender_name' => null, 'reply_to' => null, 'default_language' => null, 'track_opens' => true, 'track_clicks' => false])->assertOk();
        $this->get($links['esha@example.test'])->assertRedirect(self::SHOP);
        $this->assertFalse(CrmLead::query()->where('email', 'esha@example.test')->exists());
        $this->assertSame(4, CrmLead::query()->whereNotNull('marketing_campaign_id')->count());
    }

    public function test_a_recipient_s_click_plans_a_follow_up_for_their_contact(): void
    {
        $seller = $this->member(['crm.leads.view', 'crm.activities.view', 'contacts.view'], ['first_name' => 'Karim', 'last_name' => 'Ali']);
        $id     = $this->campaign('Spring Sale', ['asha@example.test', 'bina@example.test', 'cara@example.test', 'dina@example.test']);
        $this->followUp($id, 'activity', $seller->id);
        $links = $this->send($id);

        // Asha's click: a Follow-up for her contact, due the next day at 10:00 in Dhaka, given to Karim - who hears of it - once.
        $this->get($links['asha@example.test'])->assertRedirect(self::SHOP);
        $this->get($links['asha@example.test'])->assertRedirect(self::SHOP);
        $activity = CrmActivity::query()->sole();
        $asha     = Contact::query()->where('email', 'asha@example.test')->value('id');
        $this->assertSame(
            ['Follow-up', 'Follow up: Spring Sale', $asha, null, $seller->id, '2026-11-21 04:00:00', 15, '2026-11-21 03:45:00', CrmActivity::PLANNED],
            [$activity->type->name, $activity->subject, $activity->contact_id, $activity->location_id, $activity->assigned_to, $activity->due_at->toDateTimeString(), $activity->remind_minutes, $activity->remind_at->toDateTimeString(), $activity->status],
        );
        $this->assertSame('Asha Khan clicked '.self::SHOP.' in the campaign e-mail Spring Sale on 20 Nov 2026.', $activity->description);
        $this->assertSame($activity->id, MarketingCampaignMessage::query()->where('address', 'asha@example.test')->value('crm_activity_id'));
        $notice = UserNotification::query()->where('user_id', $seller->id)->where('trigger', 'activities.assigned')->sole();
        $this->assertSame(['A follow-up from Spring Sale: Asha Khan', "/contacts/{$asha}"], [$notice->title, $notice->link]);
        $this->assertFalse(CrmLead::query()->exists());

        // Karim no longer one who may view activities: Bina's is the business owner's.
        $this->allow($seller, ['contacts.view']);
        $this->get($links['bina@example.test'])->assertRedirect(self::SHOP);
        $this->assertSame($this->user->id, CrmActivity::query()->latest('id')->value('assigned_to'));
        $this->assertSame(['leads' => 0, 'activities' => 2], $this->getJson(self::CAMPAIGNS."/{$id}/follow-up")->json('data.made'));

        // No follow-up, or CRM off: nothing.
        $this->followUp($id, null);
        $this->get($links['cara@example.test'])->assertRedirect(self::SHOP);
        $this->followUp($id, 'activity', $this->user->id);
        $this->postJson('/api/v1/apps/crm/deactivate')->assertOk();
        $this->get($links['dina@example.test'])->assertRedirect(self::SHOP);
        $this->assertSame(2, CrmActivity::query()->count());
        $this->assertSame(2, MarketingCampaignMessage::query()->whereNotNull('crm_activity_id')->count());
    }
}
