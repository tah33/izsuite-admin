<?php

namespace Tests\Feature;

use App\Models\Admin\Language;
use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
use App\Models\User\Audience;
use App\Models\User\Contact;
use App\Models\User\MarketingCampaignMessage;
use App\Models\User\MarketingEngagement;
use App\Models\User\MarketingSuppression;
use App\Models\User\User;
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
 * Doc 21 Phase D1: engagement tracking (21.16) - a campaign e-mail's web
 * links through izSuite's address and its open image, as Settings allow;
 * each open, click and unsubscribe recorded against its campaign, nothing
 * more once the address is on the suppression list; the reader sent on
 * only to the link the e-mail carried; and a campaign's figures.
 */
class MarketingEngagementTest extends TestCase
{
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const CAMPAIGNS = '/api/v1/marketing/campaigns';

    private const SETTINGS = '/api/v1/business-settings/marketing';

    private const SHOP = 'https://shop.example.test/spring?size=m&colour=red';

    private const LETTER = '<p>Hello {{first_name}}. <a href="https://shop.example.test/spring?size=m&amp;colour=red">See the sale</a>, or <a href="mailto:help@main.test">write to us</a>.</p>';

    private const PIXEL = 'R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';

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

    /** Campaign $id sent now: its e-mails, by address. @return Collection<string, Email> */
    private function send(int $id): Collection
    {
        Mail::mailer('array')->getSymfonyTransport()->flush();
        $this->postJson(self::CAMPAIGNS."/{$id}/send")->assertOk()->assertJsonPath('data.status', 'sent');

        return $this->mails();
    }

    /** @return Collection<string, Email> */
    private function mails(): Collection
    {
        return Mail::mailer('array')->getSymfonyTransport()->messages()
            ->mapWithKeys(fn (SentMessage $mail) => [$mail->getOriginalMessage()->getTo()[0]->getAddress() => $mail->getOriginalMessage()]);
    }

    /** The tracking token $email's links or open image name. */
    private function token(Email $email): string
    {
        $this->assertSame(1, preg_match('#/m/[co]/([A-Za-z0-9]{40})#', $email->getHtmlBody(), $match));

        return $match[1];
    }

    /** @return array<string, int> engagements recorded, by type */
    private function recorded(): array
    {
        return MarketingEngagement::query()->groupBy('type')->orderBy('type')->selectRaw('type, COUNT(*) AS n')->pluck('n', 'type')->map(fn ($n) => (int) $n)->all();
    }

    private function settings(array $tracking): void
    {
        $this->putJson(self::SETTINGS, ['sender_name' => null, 'reply_to' => null, 'default_language' => null, ...$tracking])->assertOk();
    }

    public function test_a_campaign_e_mail_s_links_and_open_image_go_through_izsuite_and_each_open_and_click_counts(): void
    {
        $id    = $this->campaign('Spring Sale', ['asha@example.test', 'bina@example.test']);
        $mails = $this->send($id);
        $html  = $mails['asha@example.test']->getHtmlBody();
        $token = $this->token($mails['asha@example.test']);

        // Its web link through izSuite's address, naming its e-mail, and its open image; its e-mail address and unsubscribe links as they were.
        $this->assertStringContainsString("/m/c/{$token}/0\"", $html);
        $this->assertStringContainsString("/m/o/{$token}\"", $html);
        $this->assertStringNotContainsString('shop.example.test', $html);
        $this->assertStringContainsString('href="mailto:help@main.test"', $html);
        $this->assertStringContainsString('/email/unsubscribe/', $html);
        $asha = MarketingCampaignMessage::query()->where('address', 'asha@example.test')->sole();
        $this->assertSame([hash('sha256', $token), [self::SHOP]], [$asha->token_hash, $asha->links]);
        $this->assertNotSame($token, $this->token($mails['bina@example.test']));

        // A click goes on to the link and counts - an open too, its images blocked - setting no cookie.
        $click = $this->get("/m/c/{$token}/0")->assertRedirect(self::SHOP);
        $this->assertSame([], $click->headers->getCookies());
        $this->assertStringContainsString('no-store', (string) $click->headers->get('Cache-Control'));
        $this->assertSame(['click' => 1, 'open' => 1], $this->recorded());
        // Only ever to that link.
        $this->get("/m/c/{$token}/0?url=https://elsewhere.test")->assertRedirect(self::SHOP);

        // Each load of its image an open: a transparent GIF, never cached, setting no cookie.
        $open = $this->get("/m/o/{$token}")->assertOk()->assertHeader('Content-Type', 'image/gif');
        $this->assertSame(base64_decode(self::PIXEL), $open->getContent());
        $this->assertStringContainsString('no-store', (string) $open->headers->get('Cache-Control'));
        $this->assertSame([], $open->headers->getCookies());
        $this->get('/m/o/'.$this->token($mails['bina@example.test']))->assertOk();
        $this->assertSame(['click' => 2, 'open' => 3], $this->recorded());
        $this->assertSame([$asha->contact_id, $asha->campaign_id], [MarketingEngagement::query()->where('type', 'click')->value('contact_id'), MarketingEngagement::query()->where('type', 'click')->value('campaign_id')]);

        // A token or link never made records nothing: the image still comes back, a link opens the page saying it is gone.
        $this->get('/m/o/'.str_repeat('a', 40))->assertOk()->assertHeader('Content-Type', 'image/gif');
        $this->get('/m/c/'.str_repeat('a', 40).'/0')->assertNotFound()->assertSee('This page is no longer available');
        $this->get("/m/c/{$token}/1")->assertNotFound();
        $this->get('/m/o/short')->assertNotFound();
        $this->assertSame(['click' => 2, 'open' => 3], $this->recorded());

        // The campaign's engagement: rates of the e-mails sent - opens an estimate.
        $engagement = $this->getJson(self::CAMPAIGNS."/{$id}/engagement")->assertOk();
        $this->assertSame(['sent', 'opens', 'clicks', 'visits', 'unsubscribes', 'links', 'tracking'], array_keys($engagement->json('data')));
        $this->assertEquals([
            'sent'         => 2,
            'opens'        => ['unique' => 2, 'total' => 3, 'rate' => 100],
            'clicks'       => ['unique' => 1, 'total' => 2, 'rate' => 50],
            'visits'       => ['unique' => 0, 'total' => 0, 'rate' => 0],
            'unsubscribes' => ['unique' => 0, 'rate' => 0],
            'links'        => [['url' => self::SHOP, 'clicks' => 2, 'unique' => 1]],
            'tracking'     => ['opens' => true, 'clicks' => true],
        ], $engagement->json('data'));
        $this->getJson(self::CAMPAIGNS.'/999999/engagement')->assertNotFound();

        // A test e-mail is never tracked.
        $draft = $this->campaign('Summer Sale', ['cara@example.test']);
        Mail::mailer('array')->getSymfonyTransport()->flush();
        $this->postJson(self::CAMPAIGNS."/{$draft}/test", ['member_ids' => [$this->user->id]])->assertOk();
        $test = $this->mails()['nadia@main.test']->getHtmlBody();
        $this->assertStringContainsString('href="https://shop.example.test/spring?size=m&amp;colour=red"', $test);
        $this->assertStringNotContainsString('/m/o/', $test);

        // Only for those who may view Marketing.
        $viewer = User::factory()->create();
        $role   = $this->business->roles()->create(['name' => 'Writers', 'permissions' => ['marketing.templates.manage']]);
        $this->business->members()->create(['user_id' => $viewer->id, 'status' => 'active', 'role_id' => $role->id, 'location_access' => WorkspaceMember::ALL_LOCATIONS]);
        Sanctum::actingAs($viewer);
        $this->getJson(self::CAMPAIGNS."/{$id}/engagement")->assertForbidden();
    }

    public function test_settings_choose_what_is_tracked_and_an_address_on_the_suppression_list_is_tracked_no_more(): void
    {
        // Settings → Marketing: opens and clicks tracked, and a 7-day attribution period, until changed - from 1 to 90 days.
        $data = $this->getJson(self::SETTINGS)->assertOk()->json('data');
        $this->assertSame([true, true, 7], [$data['track_opens'], $data['track_clicks'], $data['attribution_days']]);
        foreach ([0, 91, 'soon'] as $wrong) {
            $this->putJson(self::SETTINGS, ['sender_name' => null, 'reply_to' => null, 'default_language' => null, 'attribution_days' => $wrong])
                ->assertUnprocessable()->assertJsonValidationErrors(['attribution_days' => 'Enter the attribution period in whole days, from 1 to 90.']);
        }
        $saved = $this->putJson(self::SETTINGS, ['sender_name' => null, 'reply_to' => null, 'default_language' => null, 'track_opens' => false, 'attribution_days' => 14])->assertOk();
        $this->assertSame([false, true, 14], [$saved->json('data.track_opens'), $saved->json('data.track_clicks'), $saved->json('data.attribution_days')]);
        $changes = ActivityLog::query()->where('description', 'Updated the Marketing, Loyalty and Engagement settings')->latest('id')->first()->properties['changes'];
        $this->assertSame(['track_opens', 'attribution_days'], array_column($changes, 'setting'));

        // Opens not tracked: no open image, and a click counts no open.
        $mails = $this->send($this->campaign('Autumn Sale', ['cara@example.test']));
        $token = $this->token($mails['cara@example.test']);
        $this->assertStringContainsString("/m/c/{$token}/0\"", $mails['cara@example.test']->getHtmlBody());
        $this->assertStringNotContainsString('/m/o/', $mails['cara@example.test']->getHtmlBody());
        $this->get("/m/c/{$token}/0")->assertRedirect(self::SHOP);
        $this->get("/m/o/{$token}")->assertOk();
        $this->assertSame(['click' => 1], $this->recorded());

        // Neither tracked: its links as they were, and no token kept - nor clicks counted on e-mails already sent.
        $this->settings(['track_clicks' => false]);
        $winter = $this->campaign('Winter Sale', ['dina@example.test']);
        $html   = $this->send($winter)['dina@example.test']->getHtmlBody();
        $this->assertStringContainsString('href="https://shop.example.test/spring?size=m&amp;colour=red"', $html);
        $this->assertStringNotContainsString('/m/c/', $html);
        $this->assertStringNotContainsString('/m/o/', $html);
        $dina = MarketingCampaignMessage::query()->where('address', 'dina@example.test')->sole();
        $this->assertSame([null, null], [$dina->token_hash, $dina->links]);
        $this->assertSame(['opens' => false, 'clicks' => false], $this->getJson(self::CAMPAIGNS."/{$winter}/engagement")->assertOk()->json('data.tracking'));
        $this->get("/m/c/{$token}/0")->assertRedirect(self::SHOP);
        $this->assertSame(['click' => 1], $this->recorded());

        // Once on the suppression list, an address is tracked no more - its links still work.
        $this->settings(['track_opens' => true, 'track_clicks' => true]);
        MarketingSuppression::query()->create(['workspace_id' => $this->business->id, 'channel' => 'email', 'address' => 'cara@example.test', 'reason' => 'unsubscribed']);
        $this->get("/m/c/{$token}/0")->assertRedirect(self::SHOP);
        $this->get("/m/o/{$token}")->assertOk();
        $this->assertSame(['click' => 1], $this->recorded());
    }

    public function test_an_unsubscribe_through_a_campaign_e_mail_counts_once_for_its_campaign_and_moves_with_its_contact(): void
    {
        $id    = $this->campaign('Spring Sale', ['asha@example.test', 'bina@example.test']);
        $mails = $this->send($id);
        $asha  = $mails['asha@example.test'];
        $link  = parse_url(trim($asha->getHeaders()->get('List-Unsubscribe')->getBodyAsString(), '<>'), PHP_URL_PATH);
        $this->get('/m/o/'.$this->token($asha))->assertOk();

        // Unsubscribing - with the mail provider's one-click, then again on the page - counts once.
        $this->post($link)->assertOk();
        $this->post($link)->assertOk();
        $this->assertSame(['open' => 1, 'unsubscribe' => 1], $this->recorded());
        $this->assertEquals(['unique' => 1, 'rate' => 50], $this->getJson(self::CAMPAIGNS."/{$id}/engagement")->assertOk()->json('data.unsubscribes'));

        // Unsubscribed, they are tracked no more.
        $this->get('/m/o/'.$this->token($asha))->assertOk();
        $this->get('/m/c/'.$this->token($asha).'/0')->assertRedirect(self::SHOP);
        $this->assertSame(['open' => 1, 'unsubscribe' => 1], $this->recorded());

        // An unsubscribe that changes nothing - the address already on the list - is no campaign's.
        $bina = $mails['bina@example.test'];
        MarketingSuppression::query()->create(['workspace_id' => $this->business->id, 'channel' => 'email', 'address' => 'bina@example.test', 'reason' => 'complaint']);
        DB::table('marketing_consents')->where('contact_id', Contact::query()->where('email', 'bina@example.test')->value('id'))->update(['status' => 'withdrawn']);
        $this->post(parse_url(trim($bina->getHeaders()->get('List-Unsubscribe')->getBodyAsString(), '<>'), PHP_URL_PATH))->assertOk();
        $this->assertSame(['open' => 1, 'unsubscribe' => 1], $this->recorded());

        // Merged into another contact, their engagements go with them.
        $from = Contact::query()->where('email', 'asha@example.test')->value('id');
        $kept = Contact::query()->create(['workspace_id' => $this->business->id, 'contact_type' => 'individual', 'role' => 'customer', 'name' => 'Asha Rahman', 'email' => 'asha.r@example.test', 'is_active' => true])->id;
        $this->postJson("/api/v1/contacts/{$kept}/merge", ['merged_id' => $from])->assertOk();
        $this->assertSame([$kept], MarketingEngagement::query()->distinct()->pluck('contact_id')->all());
    }
}
