<?php

namespace Tests\Feature;

use App\Models\User\MarketingCampaign;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\ChecksOutAStore;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\RunsAStorefront;
use Tests\Concerns\SendsCampaigns;
use Tests\Concerns\SignsInMembers;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 21 Phase I3a: Marketing's Overview (21.4) and its figures on the
 * Dashboard (21.34) - what campaigns and journeys sent in a period, the
 * share the mail service took and the share opened or clicked; what those
 * e-mails brought, by the day and the location of the purchase, each put
 * down to one e-mail; narrowed by campaign or journey, channel, audience,
 * customer group, currency and location; and what each member sees of it.
 */
class MarketingOverviewTest extends TestCase
{
    use ChecksOutAStore;
    use OffersSalesLite;
    use RefreshDatabase;
    use RunsAStorefront;
    use SendsCampaigns;
    use SignsInMembers;
    use SignsIntoBusinesses;

    private const OVERVIEW = '/api/v1/marketing/overview';

    protected function setUp(): void
    {
        parent::setUp();

        $this->openCampaigns();
        $this->campaignSeason();
    }

    private function overview(array $filters = []): array
    {
        return $this->getJson(self::OVERVIEW.'?'.http_build_query($filters))->assertOk()->json('data');
    }

    /** The campaigns' $keys, as $filters narrow them. */
    private function campaigns(array $filters, array $keys = ['sent', 'emails', 'conversions', 'orders', 'invoices', 'sales']): array
    {
        return array_values(Arr::only($this->overview($filters)['campaigns'], $keys));
    }

    public function test_it_adds_up_what_went_out_in_a_period_and_what_it_brought(): void
    {
        $overview = $this->overview();

        // The five who agreed, and the two contacts the guests' orders made.
        $this->assertSame(['2026-11-01', '2026-11-30', 7, 5], [$overview['from'], $overview['to'], $overview['contacts'], $overview['marketing_contacts']]);
        // Six e-mails went, one of them the journey's, and one was refused; Asha's and Bina's were opened or clicked.
        $this->assertSame([
            'sent' => 2, 'emails' => 6, 'journey_emails' => 1, 'failed' => 1, 'engaged' => 2, 'delivery_rate' => 85.7, 'engagement_rate' => 33.3,
            // By Asha's, Cara's and Dina's e-mails and the journey's to Bina: 13 + 13 + 100 + 50 + 40.
            'conversions' => 4, 'orders' => 2, 'invoices' => 5, 'sales' => '216.00', 'currency' => 'USD',
        ], $overview['campaigns']);
        // Loyalty is not on; no feedback was given yet.
        $this->assertNull($overview['loyalty']);
        $this->assertSame(['answers' => 0, 'rating' => ['average' => null, 'count' => 0], 'csat' => ['score' => null, 'count' => 0], 'nps' => ['score' => null, 'count' => 0]], $overview['feedback']);

        // The purchase's day counts, not the e-mail's: on the 24th none went, and Autumn's to Cara and Winter's to Dina brought theirs.
        $day = $this->overview(['date_from' => '2026-11-24', 'date_to' => '2026-11-24'])['campaigns'];
        $this->assertSame([0, 0, null, null, 2, 1, 3, '163.00'], array_values(Arr::only($day, ['sent', 'emails', 'delivery_rate', 'engagement_rate', 'conversions', 'orders', 'invoices', 'sales'])));
        // Before any campaign: nothing, and no rate of nothing.
        $this->assertSame([0, 0, 0, 0, 0, '0.00'], $this->campaigns(['date_from' => '2026-11-01', 'date_to' => '2026-11-20']));

        // A campaign's own come to what its page's results say.
        $results = $this->getJson(self::CAMPAIGNS."/{$this->autumn}/results")->assertOk()->json('data');
        $this->assertSame([1, 4, $results['conversion']['converted'], $results['orders'], $results['invoices'], number_format($results['sales']['amount'], 2, '.', '')], $this->campaigns(['campaign_id' => $this->autumn]));
        $this->assertSame([2, 2, 3, 126], [$results['conversion']['converted'], $results['orders'], $results['invoices'], $results['sales']['amount']]);

        $this->getJson(self::OVERVIEW.'?date_from=2026-11-24')->assertUnprocessable()->assertJsonValidationErrors(['date_to' => 'Choose both dates of the range.']);
        $this->getJson(self::OVERVIEW.'?channel=fax&currency=XYZ&range=ever')->assertUnprocessable()->assertJsonValidationErrors(['channel', 'currency', 'range']);
    }

    public function test_it_is_narrowed_by_campaign_journey_channel_audience_group_and_currency(): void
    {
        $this->assertSame([1, 1, 1, 0, 1, '50.00'], $this->campaigns(['campaign_id' => $this->winter]));
        $this->assertSame([0, 1, 1, 0, 1, '40.00'], $this->campaigns(['journey_id' => $this->journey]));
        $this->assertSame([1, 4, 2, 2, 3, '126.00'], $this->campaigns(['audience_id' => MarketingCampaign::query()->whereKey($this->autumn)->value('audience_id')]));
        $this->assertSame([2, 6, 4, 2, 5, '216.00'], $this->campaigns(['channel' => 'email']));
        $this->assertSame([0, 0, 0, 0, 0, '0.00'], $this->campaigns(['channel' => 'sms']));

        // A customer group's: the e-mails to its customers and what they bought - and the contacts themselves.
        $regulars = $this->postJson('/api/v1/marketing/customer-groups', ['name' => 'Regulars'])->assertCreated()->json('data.id');
        DB::table('customer_group_contacts')->insert(array_map(fn (string $first) => ['customer_group_id' => $regulars, 'contact_id' => $this->people[$first], 'added_at' => now()], ['asha', 'dina']));
        $this->assertSame([2, 3, 2, 1, 2, '63.00'], $this->campaigns(['group_id' => $regulars]));
        $this->assertSame([2, 2], array_values(Arr::only($this->overview(['group_id' => $regulars]), ['contacts', 'marketing_contacts'])));

        // In one currency, its own: those in it alone, not turned into the base one.
        $this->business->forceFill(['additional_currencies' => ['EUR']])->save();
        $this->invoiced($this->people['bina'], '10.00', ['currency' => 'EUR', 'exchange_rate' => '1.5']);
        $this->assertSame([2, 6, 4, 2, 6, '231.00', 'USD'], $this->campaigns([], ['sent', 'emails', 'conversions', 'orders', 'invoices', 'sales', 'currency']));
        $this->assertSame([2, 6, 1, 0, 1, '10.00', 'EUR'], $this->campaigns(['currency' => 'EUR'], ['sent', 'emails', 'conversions', 'orders', 'invoices', 'sales', 'currency']));
        $this->assertSame([2, 6, 4, 2, 5, '216.00', 'USD'], $this->campaigns(['currency' => 'USD'], ['sent', 'emails', 'conversions', 'orders', 'invoices', 'sales', 'currency']));

        // What there is to choose from: campaigns that went out, the latest first, and journeys that sent an e-mail.
        $this->postJson(self::CAMPAIGNS, ['name' => 'Next Year'])->assertCreated();
        $options = $this->getJson(self::OVERVIEW.'/options')->assertOk()->json('data');
        $this->assertSame([['id' => $this->winter, 'name' => 'Winter'], ['id' => $this->autumn, 'name' => 'Autumn']], $options['campaigns']);
        $this->assertSame([[['id' => $this->journey, 'name' => 'Welcome']], [['id' => $regulars, 'name' => 'Regulars']], []], [$options['journeys'], $options['groups'], $options['programmes']]);
        $this->assertSame(['Autumn List', 'Winter List'], array_column($options['audiences'], 'name'));
    }

    public function test_a_location_s_are_its_campaigns_with_the_whole_business_s_and_the_sales_made_at_it(): void
    {
        $dhaka = $this->store->location_id;

        // Winter is North's; Autumn and the journey, the whole business's, reach both. The sales are where they were made.
        $this->assertSame([2, 6, 1, 0, 1, '50.00'], $this->campaigns(['location_id' => $this->north]));
        $this->assertSame([1, 5, 3, 2, 4, '166.00'], $this->campaigns(['location_id' => $dhaka]));

        // A member of North alone: the campaigns for it - not the whole business's - and its sales; nothing of a location not theirs.
        $this->asMember(['marketing.marketing.view', 'sales.invoices.view', 'sales.values.view'], [$this->north]);
        $this->assertSame([1, 1, 1, 0, 1, '50.00'], $this->campaigns([]));
        $this->assertSame([0, 0, 0, 0, 0, '0.00'], $this->campaigns(['location_id' => $dhaka]));
        $this->assertSame([['id' => $this->winter, 'name' => 'Winter']], $this->getJson(self::OVERVIEW.'/options')->assertOk()->json('data.campaigns'));
    }

    public function test_each_member_sees_what_their_role_lets_them(): void
    {
        // Without Sales' values: what they brought is counted, and what it came to is not told - on a campaign's own page neither.
        $this->asMember(['marketing.marketing.view']);
        $overview = $this->overview();
        $this->assertSame([4, 5, null, null], [$overview['campaigns']['conversions'], $overview['campaigns']['invoices'], $overview['campaigns']['sales'], $overview['feedback']]);
        $results = $this->getJson(self::CAMPAIGNS."/{$this->autumn}/results")->assertOk()->json('data');
        $this->assertSame([3, null, [null, null, null]], [$results['invoices'], $results['sales'], array_column($results['latest'], 'value')]);

        // Without Marketing: nothing.
        $this->asMember(['dashboard.view', 'sales.invoices.view', 'sales.values.view']);
        $this->getJson(self::OVERVIEW)->assertForbidden();
        $this->getJson(self::OVERVIEW.'/options')->assertForbidden();
        $this->assertNull($this->getJson('/api/v1/dashboard')->assertOk()->json('data.marketing'));
    }

    public function test_the_dashboard_has_what_is_under_way_and_what_was_brought_over_its_range(): void
    {
        $dashboard = fn (string $filters = '') => $this->getJson("/api/v1/dashboard{$filters}")->assertOk()->json('data');
        $nothing   = ['answers' => 0, 'rating' => ['average' => null, 'count' => 0], 'csat' => ['score' => null, 'count' => 0], 'nps' => ['score' => null, 'count' => 0]];

        // The journey is active; no campaign is, both having gone out. What they brought is a part of the sales, not added to them.
        $shown = $dashboard();
        $this->assertSame(['campaigns' => 0, 'journeys' => 1, 'conversions' => 4, 'orders' => 2, 'invoices' => 5, 'sales' => '216.00', 'currency' => 'USD', 'feedback' => $nothing], $shown['marketing']);
        $this->assertSame(['266.00', null], [$shown['sales']['net_sales'], $shown['loyalty']]);
        $this->assertSame([1, '50.00'], array_values(Arr::only($dashboard("?location_id={$this->north}")['marketing'], ['conversions', 'sales'])));
        $this->assertSame([0, '0.00'], array_values(Arr::only($dashboard('?date_from=2026-11-01&date_to=2026-11-20')['marketing'], ['conversions', 'sales'])));

        // Scheduled, going out or paused: active - one for North there, one for the whole business everywhere; a draft is not.
        MarketingCampaign::query()->whereKey($this->winter)->update(['status' => MarketingCampaign::PAUSED]);
        MarketingCampaign::query()->create(['workspace_id' => $this->business->id, 'name' => 'New Year', 'channel' => 'email', 'status' => MarketingCampaign::SCHEDULED]);
        MarketingCampaign::query()->create(['workspace_id' => $this->business->id, 'name' => 'Next Year', 'channel' => 'email', 'status' => MarketingCampaign::DRAFT]);
        $this->assertSame([2, 2, 1], array_map(fn (string $filters) => $dashboard($filters)['marketing']['campaigns'], ['', "?location_id={$this->north}", "?location_id={$this->store->location_id}"]));

        // Turned off: not on the Dashboard; its Overview stays readable.
        $this->postJson('/api/v1/apps/marketing/deactivate')->assertOk();
        $this->assertNull($dashboard()['marketing']);
        $this->assertSame([2, 6, 4, 2, 5, '216.00'], $this->campaigns([]));
    }
}
