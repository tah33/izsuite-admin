<?php

namespace Tests\Feature;

use App\Models\Admin\Currency;
use App\Models\User\FeedbackAnswer;
use App\Models\User\FeedbackRequest;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Services\Reports\ReportCatalog;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\AsksForFeedback;
use Tests\Concerns\MakesSalesDocuments;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 21 Phase J4: Marketing's reports on the feedback customers gave (21.35)
 * - the summary, the Net Promoter Score and the Customer Satisfaction Score:
 * by what it is about, template, location, day, week or month, or answer by
 * answer, the same as the Feedback page has them, and for whom they are.
 */
class MarketingFeedbackReportsTest extends TestCase
{
    use AsksForFeedback;
    use MakesSalesDocuments;
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const SEASON = ['date_from' => '2026-11-01', 'date_to' => '2026-12-31'];

    private User $user;

    private Workspace $business;

    private int $karim;

    private int $template;

    private int $second;

    private int $uptown;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->seed(RoleSeeder::class);
        Currency::firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'symbol' => '$', 'is_default' => true, 'is_active' => true]);
        $this->offerSalesLite();
        $this->travelTo('2026-12-22 06:00:00');
        $this->user     = $this->signIn(User::factory()->create(['first_name' => 'Nadia', 'last_name' => 'Karim']));
        $this->business = $this->businessOf($this->user);
        $this->business->forceFill(['base_currency' => 'USD'])->save();
        $this->setUpSales();
        $this->turnMarketingOn();
        $this->karim    = $this->person('Karim Rahman');
        $this->template = $this->template();
        $this->second   = $this->template(['name' => 'Second']);
        $this->uptown   = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Uptown', 'code' => 'UPT'])->id;
        $this->season();
    }

    /** The feedback of November and December, and those asked for it. */
    private function season(): void
    {
        $this->given('2026-11-03', ['rating' => 5, 'csat' => 5, 'nps' => 10]);
        $this->given('2026-11-12', ['rating' => 4, 'csat' => 3, 'nps' => 8], ['about' => 'delivery']);
        // Bad, by someone who can be reached and did not say no: to get back to.
        $this->given('2026-11-30', ['rating' => 2, 'csat' => 2, 'nps' => 3], ['contact_id' => $this->karim, 'comment' => 'The handle broke']);
        $this->given('2026-12-01', ['csat' => 1, 'nps' => 0], ['template_id' => $this->second, 'is_anonymous' => true]);
        $this->given('2026-12-20', ['nps' => 9], ['template_id' => $this->second, 'about' => 'business', 'source' => 'link']);
        // Words alone: no score, no mood.
        $this->given('2026-12-20', [], ['template_id' => $this->second, 'about' => 'business', 'source' => 'link', 'comment' => 'Nice shop']);
        $this->given('2026-12-22', ['rating' => 5, 'csat' => 4, 'nps' => 10], ['location_id' => $this->uptown]);

        // Four asked in the two months, three of them answered: half past midnight on 1 November in Dhaka is still October in UTC, and on 1 January December.
        foreach ([['2026-10-31 18:30:00', 'answered'], ['2026-11-10 05:00:00', 'answered'], ['2026-12-05 05:00:00', 'sent'], ['2026-12-31 17:30:00', 'answered'], ['2026-12-31 18:30:00', 'answered'], [null, 'queued']] as [$sent, $status]) {
            FeedbackRequest::query()->create(['workspace_id' => $this->business->id, 'template_id' => $this->template, 'contact_id' => $this->karim, 'address' => 'karim@example.test', 'about' => 'sale', 'status' => $status, 'sent_at' => $sent]);
        }
    }

    /** Feedback given on $day with $scores - those given of rating, csat and nps - about a sale unless $fields say otherwise. */
    private function given(string $day, array $scores, array $fields = []): void
    {
        FeedbackAnswer::query()->create(['workspace_id' => $this->business->id, 'template_id' => $this->template, 'source' => 'request', 'about' => 'sale', ...$scores, 'mood' => FeedbackAnswer::moodOf($scores), 'answered_on' => $day, ...$fields]);
    }

    private function report(string $key, array $filters = []): TestResponse
    {
        return $this->getJson("/api/v1/reports/marketing-{$key}?".http_build_query([...self::SEASON, ...$filters]));
    }

    /**
     * Its rows and totals, each the values of its columns in their order, and
     * its headline figures by their label.
     *
     * @return array{0: list<list<mixed>>, 1: list<mixed>, 2: array<string, string>, 3: ?array}
     */
    private function table(string $key, array $filters = []): array
    {
        $table  = $this->report($key, $filters)->assertOk()->json('data');
        $blank  = array_fill_keys(array_column($table['columns'], 'key'), null);
        $values = fn (array $row) => array_values(Arr::only([...$blank, ...$row], array_keys($blank)));

        return [array_map($values, $table['rows']), $table['totals'] ? $values($table['totals']) : [], array_column($table['summary'], 'value', 'label'), $table['chart']];
    }

    public function test_the_summary_adds_feedback_up_by_what_it_is_about_and_through_time(): void
    {
        [$rows, $totals, $figures, $chart] = $this->table('feedback-summary');
        // Answers, share, good, neither, bad, stars, satisfied, and those who would recommend less those who would not.
        $this->assertSame([
            ['Sale', 4, '57.1', 2, 0, 2, '4.0', '50.0', 0],
            ['The Business', 2, '28.6', 1, 0, 0, null, null, 100],
            ['Delivery', 1, '14.3', 0, 1, 0, '4.0', '0.0', 0],
        ], $rows);
        $this->assertSame(['Total', 7, '100.0', 3, 1, 2, '4.0', '40.0', 17], $totals);
        $this->assertSame(['Answers' => '7', 'Response Rate' => '75.0', 'Average Rating' => '4.0', 'Satisfaction Score' => '40.0', 'Net Promoter Score' => '17', 'To Follow Up' => '1'], $figures);
        $this->assertNull($chart);

        // The Feedback page has the same, in whole percent.
        $page = $this->getJson(self::FEEDBACK.'/summary?from=2026-11-01&to=2026-12-31')->assertOk()->json('data');
        $this->assertSame([7, 75, '4.0', 40, 17, 1], [$page['answers'], $page['response_rate'], $page['rating']['average'], $page['csat']['score'], $page['nps']['score'], $page['to_follow_up']]);

        // By month, without the share; a period without any shows too.
        [$rows, $totals, , $chart] = $this->table('feedback-summary', ['group_by' => 'month', 'date_from' => '2026-10-01']);
        $this->assertSame([['Oct 2026', 0, 0, 0, 0, null, null, null], ['Nov 2026', 3, 1, 1, 1, '3.7', '33.3', 0], ['Dec 2026', 4, 2, 0, 1, '5.0', '50.0', 33]], $rows);
        $this->assertSame(['Total', 7, 3, 1, 2, '4.0', '40.0', 17], $totals);
        $this->assertSame(['label' => 'group', 'value' => 'answers'], $chart);
        $this->assertSame([1, 1, 0], array_column($this->table('feedback-summary', ['group_by' => 'day', 'date_from' => '2026-11-30', 'date_to' => '2026-12-02'])[0], 1));
        $this->assertSame([2, 1], array_column($this->table('feedback-summary', ['group_by' => 'week', 'date_from' => '2026-12-14', 'date_to' => '2026-12-27'])[0], 1));

        $this->assertSame([['After a Sale', 4], ['Second', 3]], array_map(fn (array $row) => array_slice($row, 0, 2), $this->table('feedback-summary', ['group_by' => 'template'])[0]));
        $this->assertSame([['No Location', 6], ['Uptown', 1]], array_map(fn (array $row) => array_slice($row, 0, 2), $this->table('feedback-summary', ['group_by' => 'location'])[0]));
    }

    public function test_the_net_promoter_score_takes_those_who_would_not_recommend_from_those_who_would(): void
    {
        [$rows, $totals, $figures, $chart] = $this->table('net-promoter-score');
        $this->assertSame([['Nov 2026', 3, 1, 1, 1, '33.3', '33.3', 0], ['Dec 2026', 3, 2, 0, 1, '66.7', '33.3', 33]], $rows);
        $this->assertSame(['Total', 6, 3, 1, 2, '50.0', '33.3', 17], $totals);
        $this->assertSame(['Net Promoter Score' => '17', 'Answers' => '6', 'Promoters' => '3', 'Detractors' => '2'], $figures);
        $this->assertSame(['label' => 'group', 'value' => 'nps'], $chart);

        // Only those who answered it are counted, and a score can go below nothing.
        $this->assertSame([['Sale', 4, 2, 0, 2, '50.0', '50.0', 0], ['Delivery', 1, 0, 1, 0, '0.0', '0.0', 0], ['The Business', 1, 1, 0, 0, '100.0', '0.0', 100]], $this->table('net-promoter-score', ['group_by' => 'about'])[0]);
        $this->assertSame([['Second', 1, 0, 0, 1, '0.0', '100.0', -100]], $this->table('net-promoter-score', ['group_by' => 'template', 'date_from' => '2026-12-01', 'date_to' => '2026-12-05'])[0]);

        // Mark by mark, from the best.
        [$rows, $totals, $figures] = $this->table('net-promoter-score', ['group_by' => 'score']);
        $this->assertSame(['10', '9', '8', '7', '6', '5', '4', '3', '2', '1', '0'], array_column($rows, 0));
        $this->assertSame([['10', 'Promoters', 2, '33.3'], ['9', 'Promoters', 1, '16.7'], ['8', 'Passives', 1, '16.7'], ['7', 'Passives', 0, '0.0'], ['6', 'Detractors', 0, '0.0']], array_slice($rows, 0, 5));
        $this->assertSame([2, 1], [$rows[7][2] + $rows[10][2], $rows[10][2]]);
        $this->assertSame(['Total', null, 6, '100.0'], $totals);
        $this->assertSame(['17', '6', '3', '2'], array_values($figures));

        // No one asked: no score, rather than one of nought.
        [$rows, $totals, $figures] = $this->table('net-promoter-score', ['date_from' => '2026-10-01', 'date_to' => '2026-10-31']);
        $this->assertSame([[['Oct 2026', 0, 0, 0, 0, null, null, null]], null, ['Answers', 'Promoters', 'Detractors']], [$rows, $totals[7], array_keys($figures)]);
        $this->assertSame([[], []], array_slice($this->table('net-promoter-score', ['date_from' => '2026-10-01', 'date_to' => '2026-10-31', 'group_by' => 'score']), 0, 2));
    }

    public function test_the_satisfaction_score_is_the_share_who_were_satisfied(): void
    {
        [$rows, $totals, $figures, $chart] = $this->table('customer-satisfaction');
        $this->assertSame([['Nov 2026', 3, 1, 1, 1, '33.3'], ['Dec 2026', 2, 1, 0, 1, '50.0']], $rows);
        $this->assertSame(['Total', 5, 2, 1, 2, '40.0'], $totals);
        $this->assertSame(['Satisfaction Score' => '40.0', 'Answers' => '5', 'Satisfied' => '2', 'Unsatisfied' => '2'], $figures);
        $this->assertSame(['label' => 'group', 'value' => 'csat'], $chart);

        $this->assertSame([['Sale', 4, 2, 0, 2, '50.0'], ['Delivery', 1, 0, 1, 0, '0.0']], $this->table('customer-satisfaction', ['group_by' => 'about'])[0]);
        [$rows, $totals] = $this->table('customer-satisfaction', ['group_by' => 'score', 'date_from' => '2026-12-01']);
        $this->assertSame([['Very Satisfied', 0, '0.0'], ['Satisfied', 1, '50.0'], ['Neither', 0, '0.0'], ['Unsatisfied', 0, '0.0'], ['Very Unsatisfied', 1, '50.0']], $rows);
        $this->assertSame(['Total', 2, '100.0'], $totals);

        $this->report('customer-satisfaction', ['group_by' => 'day', 'date_from' => '2020-01-01'])->assertUnprocessable()->assertJsonValidationErrors('group_by');
    }

    public function test_a_location_narrows_them_and_they_are_for_those_who_see_feedback(): void
    {
        $names   = ['Feedback Summary', 'Net Promoter Score', 'Customer Satisfaction Score'];
        $keys    = ['feedback-summary', 'net-promoter-score', 'customer-satisfaction'];
        $offered = fn () => collect($this->getJson('/api/v1/reports')->assertOk()->json('data'))->where('category', 'Marketing')->pluck('name')->intersect($names)->values()->all();
        $this->assertSame($names, $offered());
        $this->assertSame($names, array_slice(array_column(ReportCatalog::namesFor('marketing'), 'name'), 11));

        $one = [['Sale', 1, '100.0', 1, 0, 0, '5.0', '100.0', 100]];
        $this->assertSame($one, $this->table('feedback-summary', ['location_id' => $this->uptown])[0]);

        // Neither who gave it nor their words are in any of them.
        foreach ($keys as $key) {
            $said = (string) $this->report($key)->assertOk()->getContent();
            $this->assertStringNotContainsString('Karim', $said);
            $this->assertStringNotContainsString('handle broke', $said);
        }

        // View Marketing Reports alone: not theirs, as the Feedback page is not.
        Sanctum::actingAs($this->member(['marketing.reports.view']));
        $this->assertSame([], $offered());
        foreach ($keys as $key) {
            $this->report($key)->assertNotFound();
        }

        // With View Feedback, at Uptown alone: what was said there - and no download without Export Marketing Data.
        Sanctum::actingAs($this->member(['marketing.reports.view', 'marketing.feedback.view', 'reports.export'], [$this->uptown]));
        $this->assertSame($names, $offered());
        $this->assertSame($one, $this->table('feedback-summary')[0]);
        $this->assertSame([0, 1], array_column($this->table('net-promoter-score')[0], 1));
        $export = '/api/v1/reports/marketing-net-promoter-score/export?'.http_build_query(self::SEASON);
        $this->get($export, ['Accept' => 'application/json'])->assertForbidden();

        Sanctum::actingAs($this->member(['marketing.reports.view', 'marketing.reports.export', 'marketing.feedback.view']));
        $csv = $this->get($export)->assertOk()->streamedContent();
        $this->assertStringContainsString('Nov 2026,3,1,1,1,33.3,33.3,0', str_replace('"', '', $csv));
        $this->assertStringContainsString('Total,6,3,1,2,50.0,33.3,17', $csv);
    }
}
