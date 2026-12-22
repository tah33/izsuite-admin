<?php

namespace Tests\Feature;

use App\Models\User\MarketingCampaignMessage;
use App\Models\User\MarketingEngagement;
use App\Services\Reports\ReportCatalog;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\ChecksOutAStore;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\RunsAStorefront;
use Tests\Concerns\SendsCampaigns;
use Tests\Concerns\SignsInMembers;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 21 Phase J1: Marketing's reports on its campaigns (21.35), on a season
 * of them (SendsCampaigns): what each sent, what became of it, what was done
 * with it, the links clicked, what it led to and what it sold - by campaign
 * or journey, period, location or reason - under View Marketing Reports.
 */
class MarketingReportsTest extends TestCase
{
    use ChecksOutAStore;
    use OffersSalesLite;
    use RefreshDatabase;
    use RunsAStorefront;
    use SendsCampaigns;
    use SignsInMembers;
    use SignsIntoBusinesses;

    private const NOVEMBER = ['date_from' => '2026-11-01', 'date_to' => '2026-11-30'];

    private const CLICKED = 'https://izsuite.test/store/rahman-shop/products/ceramic-mug?size=m#reviews';

    protected function setUp(): void
    {
        parent::setUp();

        $this->openCampaigns();
        $this->campaignSeason();
    }

    private function report(string $key, array $filters = []): TestResponse
    {
        return $this->getJson("/api/v1/reports/marketing-{$key}?".http_build_query([...self::NOVEMBER, ...$filters]));
    }

    private function table(string $key, array $filters = []): array
    {
        return $this->report($key, $filters)->assertOk()->json('data');
    }

    /** The values of $table's rows, its columns' alone, in their order. */
    private function rows(array $table): array
    {
        $keys = array_column($table['columns'], 'key');

        return array_map(fn (array $row) => array_values(Arr::only([...array_fill_keys($keys, null), ...$row], $keys)), $table['rows']);
    }

    private function totals(array $table): array
    {
        return array_values(Arr::except($table['totals'], ['group', 'campaign']));
    }

    /** One more e-mail of Autumn's, to a contact of its own, on 25 November: how it came to stand, and why. */
    private function left(string $first, string $status, ?string $reason): void
    {
        $this->people[$first] = $this->contact($first);
        $this->message($this->autumn, $first, $status);
        MarketingCampaignMessage::query()->latest('id')->first()->forceFill(['failure_reason' => $reason])->save();
    }

    public function test_the_summary_has_each_campaign_and_journey_with_what_it_led_to(): void
    {
        $summary = $this->table('campaign-summary');

        $this->assertSame(['Campaign Summary', '01 Nov 2026 - 30 Nov 2026'], [$summary['title'], $summary['period']]);
        $this->assertSame(['Campaign', 'Audience', 'Sent On', 'E-mails', 'Open Rate', 'Click Rate', 'Conversions', 'Attributed Sales'], array_column($summary['columns'], 'label'));
        // The latest first; of Autumn's four, Bina's was opened and Asha's clicked, which opened it too.
        $this->assertSame([
            ['Journey: Welcome', null, '2026-11-23', 1, '0.0', '0.0', 1, '40.00'],
            ['Winter', 'Winter List', '2026-11-23', 1, '0.0', '0.0', 1, '50.00'],
            ['Autumn', 'Autumn List', '2026-11-21', 4, '50.0', '25.0', 2, '126.00'],
        ], $this->rows($summary));
        $this->assertSame([6, '33.3', '16.7', 4, '216.00'], $this->totals($summary));
        $this->assertSame(["/marketing/journeys/{$this->journey}", "/marketing/campaigns/{$this->winter}", "/marketing/campaigns/{$this->autumn}"], array_column($summary['rows'], 'link'));
        $this->assertStringContainsString('within 7 days before it', implode(' ', $summary['notes']));

        // The e-mail's day counts: what Autumn's brought on the 22nd and the 24th is of the 21st - and on the 24th none went.
        $day = $this->table('campaign-summary', ['date_from' => '2026-11-21', 'date_to' => '2026-11-21']);
        $this->assertSame([['Autumn', 'Autumn List', '2026-11-21', 4, '50.0', '25.0', 2, '126.00']], $this->rows($day));
        $this->assertSame([], $this->table('campaign-summary', ['date_from' => '2026-11-24', 'date_to' => '2026-11-24'])['rows']);
    }

    public function test_delivery_says_what_became_of_each_e_mail_and_why(): void
    {
        $this->left('esha', MarketingCampaignMessage::SKIPPED, 'Its contact\'s e-mail address changed.');
        $this->left('farid', MarketingCampaignMessage::FAILED, 'The mail service refused it: 550 5.1.1 no such user');
        $this->left('gita', MarketingCampaignMessage::FAILED, 'The mail service refused it: 552 mailbox full');
        $this->left('hasan', MarketingCampaignMessage::CANCELLED, null);
        $this->left('ivy', MarketingCampaignMessage::QUEUED, null);

        $delivery = $this->table('campaign-delivery');
        $this->assertSame(['Campaign', 'E-mails', 'Sent', 'Failed', 'Skipped', 'Cancelled', 'Queued', 'Sent Rate'], array_column($delivery['columns'], 'label'));
        $this->assertSame([
            ['Autumn', 10, 4, 3, 1, 1, 1, '57.1'],
            ['Journey: Welcome', 1, 1, 0, 0, 0, 0, '100.0'],
            ['Winter', 1, 1, 0, 0, 0, 0, '100.0'],
        ], $this->rows($delivery));
        $this->assertSame([6, 3, 1, 1, 1, 12, '66.7'], $this->totals($delivery));

        // By the day each went, or came to stand as it does: every day of the range.
        $days = $this->table('campaign-delivery', ['group_by' => 'day', 'date_from' => '2026-11-21', 'date_to' => '2026-11-25']);
        $this->assertSame([
            ['21 Nov 2026', 5, 4, 1, 0, 0, 0, '80.0'],
            ['22 Nov 2026', 0, 0, 0, 0, 0, 0, null],
            ['23 Nov 2026', 2, 2, 0, 0, 0, 0, '100.0'],
            ['24 Nov 2026', 0, 0, 0, 0, 0, 0, null],
            ['25 Nov 2026', 5, 0, 2, 1, 1, 1, '0.0'],
        ], $this->rows($days));
        $this->assertSame(['label' => 'group', 'value' => 'sent'], $days['chart']);

        // By why: those that did not go, the mail service's own words together. The season's refused one kept no reason.
        $reasons = $this->table('campaign-delivery', ['group_by' => 'reason']);
        $this->assertSame([
            ['The mail service refused it.', 2, 2, 0, 0, '40.0'],
            ['Its campaign was cancelled before it went.', 1, 0, 0, 1, '20.0'],
            ["Its contact's e-mail address changed.", 1, 0, 1, 0, '20.0'],
            ['No reason was kept.', 1, 1, 0, 0, '20.0'],
        ], $this->rows($reasons));
        $this->assertSame([5, 3, 1, 1, '100.0'], $this->totals($reasons));
    }

    public function test_engagement_and_the_links_count_each_e_mail_once(): void
    {
        // Asha clicks the same link again, and the news; Bina the news too, two days later - and unsubscribes.
        $this->get("/m/c/{$this->tokens['asha@shop.test']}/0")->assertRedirect();
        $this->get("/m/c/{$this->tokens['asha@shop.test']}/4")->assertRedirect();
        $this->travel(2)->days();   // 27 November
        $this->get("/m/c/{$this->tokens['bina@shop.test']}/4")->assertRedirect();
        $bina = MarketingCampaignMessage::query()->where('campaign_id', $this->autumn)->where('contact_id', $this->people['bina'])->value('id');
        MarketingEngagement::query()->create(['workspace_id' => $this->business->id, 'campaign_id' => $this->autumn, 'message_id' => $bina, 'contact_id' => $this->people['bina'], 'type' => 'unsubscribe', 'occurred_at' => now()]);

        $engagement = $this->table('email-engagement');
        $this->assertSame(['Campaign', 'E-mails', 'Opened', 'Open Rate', 'Clicked', 'Click Rate', 'Visited the Store', 'Unsubscribed', 'Unsubscribe Rate'], array_column($engagement['columns'], 'label'));
        $this->assertSame([
            ['Autumn', 4, 2, '50.0', 2, '50.0', 1, 1, '25.0'],
            ['Journey: Welcome', 1, 0, '0.0', 0, '0.0', 0, 0, '0.0'],
            ['Winter', 1, 0, '0.0', 0, '0.0', 0, 0, '0.0'],
        ], $this->rows($engagement));
        $this->assertSame([6, 2, '33.3', 2, '33.3', 1, 1, '16.7'], $this->totals($engagement));
        // As the campaign's own page has it, and by the week its e-mails went, from the business's first day of it.
        $page = $this->getJson(self::CAMPAIGNS."/{$this->autumn}/engagement")->assertOk()->json('data');
        $this->assertSame([2, 2, 1, 1], [$page['opens']['unique'], $page['clicks']['unique'], $page['visits']['unique'], $page['unsubscribes']['unique']]);
        $weeks = $this->table('email-engagement', ['group_by' => 'week', 'date_from' => '2026-11-16', 'date_to' => '2026-11-29']);
        $this->assertSame(6, array_sum(array_column($weeks['rows'], 'sent')));

        // The clicks of a period, whenever the e-mail went; an e-mail with two links clicked counts once in the total.
        $links = $this->table('link-clicks');
        $news  = 'https://news.example.test/spring';
        // As often clicked: the one in more e-mails first.
        $this->assertSame([['Autumn', $news, 2, 2, '50.0'], ['Autumn', self::CLICKED, 2, 1, '50.0']], $this->rows($links));
        $this->assertSame([4, 2, '100.0'], $this->totals($links));
        $later = $this->table('link-clicks', ['date_from' => '2026-11-26', 'date_to' => '2026-11-30']);
        $this->assertSame([['Autumn', $news, 1, 1, '100.0']], $this->rows($later));
        $this->assertSame([], $this->table('link-clicks', ['campaign_id' => $this->winter])['rows']);

        // Its PDF breaks a long address, which has nowhere else to break.
        Http::fake(['*/forms/chromium/convert/html' => Http::response('%PDF-1.7 fake', 200, ['Content-Type' => 'application/pdf'])]);
        $this->get('/api/v1/reports/marketing-link-clicks/pdf?'.http_build_query(self::NOVEMBER), ['Accept' => 'application/json'])->assertOk();
        [$request] = Http::recorded()->last();
        $html      = (string) collect($request->data())->firstWhere('filename', 'index.html')['contents'];
        $this->assertStringContainsString('<td class="long">'.e(self::CLICKED).'</td>', $html);
        $this->assertStringContainsString('<td class="">'.$news.'</td>', $html);
    }

    public function test_conversion_follows_the_e_mails_and_attributed_sales_the_purchases(): void
    {
        $conversion = $this->table('campaign-conversion');
        $this->assertSame(['Campaign', 'E-mails', 'Visited the Store', 'Conversions', 'Conversion Rate', 'Orders', 'Sales', 'New Customers', 'Attributed Sales', 'Per E-mail'], array_column($conversion['columns'], 'label'));
        // Cara had bought before; Asha, Bina and Dina had not.
        $this->assertSame([
            ['Autumn', 4, 1, 2, '50.0', 2, 3, 1, '126.00', '31.50'],
            ['Journey: Welcome', 1, 0, 1, '100.0', 0, 1, 1, '40.00', '40.00'],
            ['Winter', 1, 0, 1, '100.0', 0, 1, 1, '50.00', '50.00'],
        ], $this->rows($conversion));
        $this->assertSame([6, 1, 4, '66.7', 2, 5, 3, '216.00', '36.00'], $this->totals($conversion));
        $results = $this->getJson(self::CAMPAIGNS."/{$this->autumn}/results")->assertOk()->json('data');
        $this->assertSame([2, 1], [$results['conversion']['converted'], $results['new_customers']]);

        // By the day the e-mails went, whenever the purchase was.
        $days = $this->table('campaign-conversion', ['group_by' => 'day', 'date_from' => '2026-11-21', 'date_to' => '2026-11-23']);
        $this->assertSame([['21 Nov 2026', 4, 2, '126.00'], ['22 Nov 2026', 0, 0, '0.00'], ['23 Nov 2026', 2, 2, '90.00']], array_map(fn (array $row) => [$row['group'], $row['sent'], $row['conversions'], $row['sales']], $days['rows']));

        $sales = $this->table('attributed-sales');
        $this->assertSame(['Campaign', 'Orders', 'Sales', 'By Link', 'After an E-mail', 'Attributed Sales', 'Average Sale'], array_column($sales['columns'], 'label'));
        $this->assertSame([
            ['Autumn', 2, 3, '13.00', '113.00', '126.00', '42.00'],
            ['Winter', 0, 1, '0.00', '50.00', '50.00', '50.00'],
            ['Journey: Welcome', 0, 1, '0.00', '40.00', '40.00', '40.00'],
        ], $this->rows($sales));
        $this->assertSame([2, 5, '13.00', '203.00', '216.00', '43.20'], $this->totals($sales));

        // By the purchase's own day and location: the sales reports' own sales, a part of them.
        $days = $this->table('attributed-sales', ['group_by' => 'day', 'date_from' => '2026-11-22', 'date_to' => '2026-11-25']);
        $this->assertSame(['13.00', '0.00', '163.00', '40.00'], array_column($days['rows'], 'sales'));
        $places = $this->table('attributed-sales', ['group_by' => 'location']);
        $this->assertSame([[$this->business->locations()->whereKey($this->store->location_id)->value('name'), '166.00'], ['North', '50.00']], array_map(fn (array $row) => [$row['group'], $row['sales']], $places['rows']));
        $this->assertSame([], $this->table('attributed-sales', ['date_from' => '2026-11-01', 'date_to' => '2026-11-20'])['rows']);

        // Marketing turned off: its history stays readable.
        $this->postJson('/api/v1/apps/marketing/deactivate')->assertOk();
        $this->assertSame([2, 5, '13.00', '203.00', '216.00', '43.20'], $this->totals($this->table('attributed-sales')));
    }

    public function test_a_campaign_a_journey_or_a_location_narrows_them(): void
    {
        $this->getJson('/api/v1/reports/marketing/choices')->assertOk()->assertExactJson(['data' => [
            'campaigns' => [['id' => $this->winter, 'name' => 'Winter'], ['id' => $this->autumn, 'name' => 'Autumn']],
            'journeys'  => [['id' => $this->journey, 'name' => 'Welcome']],
        ]]);

        $winter = $this->table('campaign-conversion', ['campaign_id' => $this->winter]);
        $this->assertSame(['01 Nov 2026 - 30 Nov 2026 · Winter', ['Winter']], [$winter['period'], array_column($winter['rows'], 'group')]);
        $welcome = $this->table('attributed-sales', ['journey_id' => $this->journey]);
        $this->assertSame(['01 Nov 2026 - 30 Nov 2026 · Journey: Welcome', [['Journey: Welcome', 0, 1, '0.00', '40.00', '40.00', '40.00']]], [$welcome['period'], $this->rows($welcome)]);
        // A journey's e-mail is no campaign of its own to choose.
        $this->report('campaign-summary', ['campaign_id' => $this->autumn + 999])->assertUnprocessable()->assertJsonValidationErrors(['campaign_id' => 'Choose one of your campaigns.']);
        $this->report('campaign-summary', ['campaign_id' => DB::table('marketing_campaigns')->whereNotNull('journey_id')->value('id')])->assertUnprocessable();
        $this->report('campaign-summary', ['journey_id' => $this->journey + 999])->assertUnprocessable()->assertJsonValidationErrors(['journey_id' => 'Choose one of your journeys.']);
        $this->report('campaign-delivery', ['group_by' => 'day', 'date_from' => '2025-01-01', 'date_to' => '2026-11-30'])->assertUnprocessable()->assertJsonValidationErrors('group_by');

        // At North: the campaigns for it and the whole business's, with the sales made there.
        $north = $this->table('campaign-summary', ['location_id' => $this->north]);
        $this->assertSame([['Journey: Welcome', 0], ['Winter', 1], ['Autumn', 0]], array_map(fn (array $row) => [$row['group'], $row['conversions']], $north['rows']));

        // North's own member: its campaign alone - and a sale there that another's e-mail brought, the campaign not named.
        $this->invoiced($this->people['bina'], '7.00', ['location_id' => $this->north]);
        $this->asMember(['marketing.reports.view', 'sales.invoices.view', 'sales.values.view'], [$this->north]);
        $this->assertSame([['Winter', 'Winter List', '2026-11-23', 1, '0.0', '0.0', 1, '50.00']], $this->rows($this->table('campaign-summary')));
        $this->assertSame([1, '0.0', '0.0', 1, '50.00'], $this->totals($this->table('campaign-summary')));
        $this->assertSame([['Winter', '50.00', "/marketing/campaigns/{$this->winter}"], ['Campaigns for Other Locations', '7.00', null]], array_map(fn (array $row) => [$row['group'], $row['sales'], $row['link'] ?? null], $this->table('attributed-sales')['rows']));
        $this->getJson('/api/v1/reports/marketing/choices')->assertOk()->assertJsonPath('data.campaigns', [['id' => $this->winter, 'name' => 'Winter']])->assertJsonPath('data.journeys', []);
        $this->report('campaign-summary', ['campaign_id' => $this->autumn])->assertUnprocessable()->assertJsonValidationErrors('campaign_id');
    }

    public function test_they_need_view_marketing_reports_and_their_export_its_own(): void
    {
        $names   = ['Campaign Summary', 'Campaign Delivery', 'Email Engagement', 'Link Clicks', 'Campaign Conversion', 'Attributed Sales'];
        $offered = fn () => collect($this->getJson('/api/v1/reports')->assertOk()->json('data'))->where('category', 'Marketing')->pluck('name')->values()->all();
        $this->assertSame($names, array_slice($offered(), 0, 6));
        $this->assertSame($names, array_slice(array_column(ReportCatalog::namesFor('marketing'), 'name'), 0, 6));
        $this->assertContains('marketing.reports.export', Permissions::forTemplate('manager', ['marketing']));
        $this->assertContains('marketing.reports.view', Permissions::forTemplate('view_only', ['marketing']));
        $this->assertNotContains('marketing.reports.export', Permissions::forTemplate('view_only', ['marketing']));

        // View Marketing and Reports' View, without View Marketing Reports: none of them.
        $this->asMember(['reports.view', 'marketing.marketing.view', 'sales.values.view']);
        $this->assertSame([], $offered());
        $this->report('campaign-summary')->assertNotFound();
        $this->getJson('/api/v1/reports/marketing/choices')->assertForbidden();

        // Without Sales' values: what was brought is counted, what it came to is not told - and the report of amounts is not theirs.
        $this->asMember(['marketing.reports.view', 'reports.export']);
        $this->assertSame(array_slice($names, 0, 5), array_slice($offered(), 0, 5));
        $this->assertNotContains('Attributed Sales', $offered());
        $this->report('attributed-sales')->assertNotFound();
        $summary = $this->table('campaign-summary');
        $this->assertSame([[6, '33.3', '16.7', 4], 2], [$this->totals($summary), count($summary['summary'])]);
        $this->assertStringNotContainsString('126.00', json_encode([$summary, $this->table('campaign-conversion')]));
        $this->get('/api/v1/reports/marketing-campaign-summary/export?'.http_build_query(self::NOVEMBER), ['Accept' => 'application/json'])->assertForbidden();

        // Export Marketing Data: as CSV, its rows then its totals.
        $this->asMember(['marketing.reports.view', 'marketing.reports.export', 'sales.invoices.view', 'sales.values.view']);
        $csv = $this->get('/api/v1/reports/marketing-attributed-sales/export?'.http_build_query(self::NOVEMBER))->assertOk()->streamedContent();
        $this->assertStringContainsString('Autumn,2,3,13.00,113.00,126.00,42.00', $csv);
        $this->assertStringContainsString('Total,2,5,13.00,203.00,216.00,43.20', $csv);
    }
}
