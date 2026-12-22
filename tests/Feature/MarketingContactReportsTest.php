<?php

namespace Tests\Feature;

use App\Models\Billing\Package;
use App\Models\Billing\PackageVersion;
use App\Models\User\Contact;
use App\Models\User\MarketingCampaign;
use App\Models\User\MarketingCampaignMessage;
use App\Models\User\MarketingSuppression;
use App\Services\Api\Marketing\MarketingUnsubscribeLinks;
use App\Services\Reports\ReportCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\ChecksOutAStore;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\RunsAStorefront;
use Tests\Concerns\SendsCampaigns;
use Tests\Concerns\SignsInMembers;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 21 Phase J2: Marketing's reports on its contacts and what reaching them
 * costs (21.35) - unsubscribes, bounces and complaints, the growth of the
 * audience, the contacts by channel, and the campaign e-mails against the
 * plan's number - on an autumn of ten contacts, seen on 10 December.
 */
class MarketingContactReportsTest extends TestCase
{
    use ChecksOutAStore;
    use OffersSalesLite;
    use RefreshDatabase;
    use RunsAStorefront;
    use SendsCampaigns;
    use SignsInMembers;
    use SignsIntoBusinesses;

    private const SUPPRESSIONS = '/api/v1/business-settings/marketing/suppressions';

    private const TWO_MONTHS = ['date_from' => '2026-11-01', 'date_to' => '2026-12-31'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->openCampaigns();
        $this->autumn();
    }

    /**
     * Asha, Bina, Cara and Farid agree in October, Dina, Esha and Gita in
     * November - Gita until 4 December. On 10 November Autumn goes to the
     * first three and Dina, and is refused for Omar, who never agreed; the
     * journey Welcome writes to Esha, Winter to Cara in December. Asha
     * unsubscribes through Autumn, Bina through an e-mail asking for
     * feedback, Esha through Welcome - on 21 November in Dhaka. In December
     * the team records a bounce, a complaint, an invalid number and one who
     * asked for no more messages; and lets Bina back, who agrees again.
     * Hasan has yet to confirm; Jamal was blocked before he agreed; Ivy is
     * archived.
     */
    private function autumn(): void
    {
        $this->on('2026-10-01');
        $this->agrees('jamal', '2026-11-05', 'paper');
        $this->puts('email', 'jamal@shop.test', 'legal');

        $this->agrees('asha', '2026-10-05', 'web_form');
        $this->agrees('bina', '2026-10-05', 'web_form');
        $this->agrees('cara', '2026-10-05', 'import', ['phone' => '+880 1700-000001']);
        $this->agrees('farid', '2026-10-07', 'web_form');
        $this->agrees('ivy', '2026-10-06', 'web_form', ['is_active' => false]);
        $this->agrees('dina', '2026-11-03', 'in_person', ['phone' => '+880 1700-000002']);
        $this->agrees('esha', '2026-11-19', 'web_form');
        $this->agrees('gita', '2026-11-25', 'event', [], ['expires_on' => '2026-12-04']);
        $this->agrees('hasan', '2026-12-06', 'web_form', [], ['status' => 'pending', 'confirm_sent_at' => '2026-12-06 06:00:00']);
        $this->agrees('omar', null, 'web_form');

        $this->on('2026-11-10');
        $campaign = $this->campaign('Autumn');
        $asha     = $this->mails($campaign, 'asha');
        array_map(fn (string $first) => $this->mails($campaign, $first), ['bina', 'cara', 'dina']);
        $this->mails($campaign, 'omar', MarketingCampaignMessage::FAILED);
        $this->on('2026-11-11');
        $this->unsubscribes('asha', 'campaign', $asha);
        $this->on('2026-11-12');
        $this->unsubscribes('bina', 'feedback');
        $this->on('2026-11-20', '20:00:00');
        $this->journey = DB::table('marketing_journeys')->insertGetId(['workspace_id' => $this->business->id, 'name' => 'Welcome', 'trigger' => 'new_contact', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $this->unsubscribes('esha', 'campaign', $this->mails($this->campaign('Welcome: E-mail 1', ['journey_id' => $this->journey]), 'esha'));

        $this->on('2026-12-01');
        $this->puts('email', 'omar@shop.test', 'bounced');
        $this->puts('email', 'farid@shop.test', 'complaint');
        $this->puts('sms', '+880 1700-000002', 'invalid');
        $this->puts('sms', '+880 1700-000001', 'unsubscribed');
        $this->on('2026-12-02');
        $this->mails($this->campaign('Winter'), 'cara');
        $this->postJson(self::SUPPRESSIONS.'/'.MarketingSuppression::query()->where('address', 'bina@shop.test')->value('id').'/remove', ['reason' => 'She asked for our news again'])->assertOk();
        $this->consent('bina', '2026-12-03', 'phone');
        $this->on('2026-12-10');
    }

    private function on(string $day, string $time = '06:00:00'): void
    {
        $this->travelTo(Carbon::parse("{$day} {$time}", 'UTC'));
    }

    /** Contact {First} Khan, who agreed to Newsletters on $day by $source - or never did. */
    private function agrees(string $first, ?string $day, string $source, array $more = [], array $consent = []): void
    {
        $this->people[$first] = Contact::query()->create([
            'workspace_id' => $this->business->id, 'contact_type' => 'individual', 'role' => 'customer', 'name' => ucfirst($first).' Khan', 'email' => "{$first}@shop.test", 'is_active' => true, ...$more,
        ])->id;

        if ($day !== null) {
            $this->consent($first, $day, $source, $consent);
        }
    }

    private function consent(string $first, string $day, string $source, array $more = []): void
    {
        DB::table('marketing_consents')->insert([
            'workspace_id' => $this->business->id, 'contact_id' => $this->people[$first], 'purpose_id' => $this->newsletters, 'channel' => 'email', 'status' => 'given', 'source' => $source,
            'recorded_at'  => "{$day} 06:00:00", 'created_at' => "{$day} 06:00:00", 'updated_at' => "{$day} 06:00:00", ...$more,
        ]);
    }

    /** $address put on the suppression list now, by the team. */
    private function puts(string $channel, string $address, string $reason): void
    {
        $this->postJson(self::SUPPRESSIONS, ['channel' => $channel, 'address' => $address, 'reason' => $reason])->assertCreated();
    }

    private function campaign(string $name, array $more = []): int
    {
        return MarketingCampaign::query()->create(['workspace_id' => $this->business->id, 'name' => $name, 'channel' => 'email', 'status' => 'sent', ...$more])->id;
    }

    /** Campaign $campaign's e-mail to $first, now: its id. */
    private function mails(int $campaign, string $first, string $status = MarketingCampaignMessage::SENT): int
    {
        $this->message($campaign, $first, $status);

        return MarketingCampaignMessage::query()->latest('id')->value('id');
    }

    /** $first follows the unsubscribe link of an e-mail from $source, now. */
    private function unsubscribes(string $first, string $source, ?int $message = null): void
    {
        $link = app(MarketingUnsubscribeLinks::class)->make($this->business, "{$first}@shop.test", $this->people[$first], 'Rahman Shop', $source, $message);
        $this->post((string) parse_url($link, PHP_URL_PATH))->assertOk();
    }

    private function report(string $key, array $filters = self::TWO_MONTHS): TestResponse
    {
        return $this->getJson("/api/v1/reports/marketing-{$key}?".http_build_query($filters));
    }

    /** @return array{0: array, 1: array, 2: array} its rows and totals, their columns' values alone, and its headline figures */
    private function table(string $key, array $filters = []): array
    {
        $table  = $this->report($key, [...self::TWO_MONTHS, ...$filters])->assertOk()->json('data');
        $keys   = array_column($table['columns'], 'key');
        $values = fn (array $row) => array_values(Arr::only([...array_fill_keys($keys, null), ...$row], $keys));

        return [array_map($values, $table['rows']), $table['totals'] ? $values($table['totals']) : [], array_column($table['summary'], 'value')];
    }

    public function test_unsubscribes_are_put_down_to_what_they_came_through(): void
    {
        [$rows, $totals, $figures] = $this->table('unsubscribes');
        $this->assertSame([
            ['Autumn', 1, '25.0', 1, 0, 0],
            ['E-mails Asking for Feedback', 1, '25.0', 1, 0, 1],
            ['Journey: Welcome', 1, '25.0', 1, 0, 0],
            ['Recorded by Your Team', 1, '25.0', 0, 1, 0],
        ], $rows);
        $this->assertSame(['Total', 4, '100.0', 3, 1, 1], $totals);
        $this->assertSame(['4', '3', '1'], $figures);
        $this->assertSame([['Campaign E-mails', 2], ['E-mails Asking for Feedback', 1], ['Recorded by Your Team', 1]], array_map(fn (array $row) => [$row[0], $row[1]], $this->table('unsubscribes', ['group_by' => 'source'])[0]));
        $this->assertSame([['Nov 2026', 3, 1], ['Dec 2026', 1, 0]], array_map(fn (array $row) => [$row[0], $row[1], $row[5]], $this->table('unsubscribes', ['group_by' => 'month'])[0]));

        // Esha's, at eight in the evening in London, was the next day in Dhaka.
        $days = $this->table('unsubscribes', ['group_by' => 'day', 'date_from' => '2026-11-20', 'date_to' => '2026-11-22'])[0];
        $this->assertSame([['20 Nov 2026', 0], ['21 Nov 2026', 1], ['22 Nov 2026', 0]], array_map(fn (array $row) => [$row[0], $row[1]], $days));

        // One campaign's, or one journey's.
        $this->assertSame([['Autumn', 1, '100.0', 1, 0, 0]], $this->table('unsubscribes', ['campaign_id' => MarketingCampaign::query()->where('name', 'Autumn')->value('id')])[0]);
        $this->assertSame([['Journey: Welcome', 1, '100.0', 1, 0, 0]], $this->table('unsubscribes', ['journey_id' => $this->journey])[0]);

        // The link itself is kept with the entry on the list.
        $this->assertSame(3, MarketingSuppression::query()->whereNotNull('unsubscribe_link_id')->count());

        // A member at one location is not told which campaigns elsewhere are.
        $north = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'North', 'code' => 'NTH'])->id;
        $this->asMember(['marketing.reports.view'], [$north]);
        $this->assertSame([['Campaigns for Other Locations', 2], ['E-mails Asking for Feedback', 1], ['Recorded by Your Team', 1]], array_map(fn (array $row) => [$row[0], $row[1]], $this->table('unsubscribes')[0]));
    }

    public function test_bounces_and_complaints_with_the_e_mails_refused(): void
    {
        [$rows, $totals, $figures] = $this->table('bounces-complaints');
        $this->assertSame([['Abuse Complaint', 1, '25.0', 0], ['Hard Bounce', 1, '25.0', 0], ['Invalid Address', 1, '25.0', 0], ['Refused by the Mail Service', 1, '25.0', null]], $rows);
        $this->assertSame(['Total', 4, '100.0', 0], $totals);
        $this->assertSame(['1', '1', '1', '1'], $figures);
        $this->assertSame([[['E-mail', 1, 1, 0, 1, 3], ['SMS', 0, 0, 1, 0, 1]], ['Total', 1, 1, 1, 1, 4]], array_slice($this->table('bounces-complaints', ['group_by' => 'channel']), 0, 2));
        $this->assertSame([['Nov 2026', 1, 0, 0, 0, 1], ['Dec 2026', 0, 1, 1, 1, 3]], $this->table('bounces-complaints', ['group_by' => 'month'])[0]);

        // None in a period: each reason is there with nothing.
        $this->assertSame([['Abuse Complaint', 0, null, 0], ['Hard Bounce', 0, null, 0], ['Invalid Address', 0, null, 0], ['Refused by the Mail Service', 0, null, null]], $this->table('bounces-complaints', ['date_from' => '2026-10-10', 'date_to' => '2026-10-20'])[0]);
    }

    public function test_the_audience_grows_by_those_who_agree_and_shrinks_by_those_who_leave(): void
    {
        [$rows, $totals, $figures] = $this->table('audience-growth');
        // Four from October - Jamal, blocked before he agreed, and Ivy, archived, are none of them.
        $this->assertSame([['Nov 2026', 3, 2, 1, 5], ['Dec 2026', 0, 2, -2, 3]], $rows);
        $this->assertSame(['Total', 3, 4, -1, 3], $totals);
        $this->assertSame(['3', '3', '4', '-1'], $figures);

        // As many now as the Overview's marketing contacts, whom the statuses by channel count too.
        $this->assertSame(3, $this->getJson('/api/v1/marketing/overview')->assertOk()->json('data.marketing_contacts'));
        $this->assertSame('3', $this->table('contact-status')[2][1]);

        // By day, up to today; Gita's consent held through the fourth.
        $days = $this->table('audience-growth', ['group_by' => 'day', 'date_from' => '2026-12-01', 'date_to' => '2026-12-31'])[0];
        $this->assertCount(10, $days);
        $this->assertSame([['01 Dec 2026', 0, 1, -1, 4], ['02 Dec 2026', 0, 0, 0, 4], ['03 Dec 2026', 0, 0, 0, 4], ['04 Dec 2026', 0, 1, -1, 3]], array_slice($days, 0, 4));

        // How those who joined agreed: Bina, who came back, joined in October.
        [$rows, $totals] = $this->table('audience-growth', ['group_by' => 'source']);
        $this->assertSame([['Event', 1, '33.3', 1, 0], ['In Person', 1, '33.3', 0, 1], ['Website Form', 1, '33.3', 1, 0]], $rows);
        $this->assertSame(['Total', 3, '100.0', 2, 1], $totals);
        $this->assertSame([['Website Form', 3, '75.0', 2, 1], ['Import', 1, '25.0', 0, 1]], $this->table('audience-growth', ['group_by' => 'source', 'date_from' => '2026-10-01', 'date_to' => '2026-10-31'])[0]);
    }

    public function test_the_contacts_by_channel_as_they_stand_today(): void
    {
        $table = $this->report('contact-status', [])->assertOk()->json('data');
        $this->assertSame('As they stand on 10 Dec 2026', $table['period']);
        $this->assertSame([], $table['totals']);
        $rows = collect($table['rows'])->keyBy('group')->map(fn (array $row) => array_values(Arr::except($row, ['group', 'link'])));
        // Subscribed, waiting to confirm, unsubscribed, suppressed, invalid, not set - and the share subscribed.
        $this->assertSame([3, 1, 2, 2, 1, 1, '30.0'], $rows['E-mail']);
        $this->assertSame([0, 0, 1, 0, 1, 8, '0.0'], $rows['SMS']);
        $this->assertSame(['E-mail', 'SMS', 'Messaging Apps', 'Push Notifications', 'Phone Calls'], $rows->keys()->all());
        $this->assertSame(['10', '3', '30.0'], array_column($table['summary'], 'value'));
    }

    public function test_the_e_mails_against_the_plan_and_who_may_see_them(): void
    {
        [$rows, $totals, $figures] = $this->table('communication-cost');
        $this->assertSame([['Nov 2026', 5, 5, 0, '0.00'], ['Dec 2026', 1, 1, 0, '0.00']], $rows);
        $this->assertSame(['Total', 6, 6, 0, '0.00'], $totals);
        $this->assertSame(['6', '0.00', '1', 'No Limit'], $figures);
        $this->assertSame([['Autumn', 4], ['Journey: Welcome', 1], ['Winter', 1]], array_map(fn (array $row) => [$row[0], $row[1]], $this->table('communication-cost', ['group_by' => 'campaign'])[0]));
        Package::query()->whereKey($this->business->package_id)->update(['marketing_email_limit' => 500]);
        PackageVersion::query()->where('package_id', $this->business->package_id)->update(['marketing_email_limit' => 500]);
        $this->assertSame('500', $this->table('communication-cost')[2][3]);

        $names = ['Unsubscribe Report', 'Bounce and Complaint Report', 'Audience Growth', 'Marketing Contact Status', 'Communication Cost'];
        $this->assertSame($names, array_slice(array_column(ReportCatalog::namesFor('marketing'), 'name'), 6, 5));
        $this->asMember(['reports.view', 'marketing.marketing.view']);
        foreach (['unsubscribes', 'bounces-complaints', 'audience-growth', 'contact-status', 'communication-cost'] as $key) {
            $this->report($key)->assertNotFound();
        }
        $this->asMember(['marketing.reports.view']);
        foreach (['unsubscribes', 'bounces-complaints', 'audience-growth', 'contact-status', 'communication-cost'] as $key) {
            $this->assertStringNotContainsString('@shop.test', (string) $this->report($key)->assertOk()->getContent());
        }
    }
}
