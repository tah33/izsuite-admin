<?php

namespace App\Services\Reports\Marketing;

use App\Models\User\MarketingCampaign;
use App\Models\User\Workspace;
use App\Repositories\User\ExpenseReportRepository;
use App\Repositories\User\LocationRepository;
use App\Repositories\User\MarketingAttributionRepository;
use App\Repositories\User\MarketingContactReportRepository;
use App\Repositories\User\MarketingReportRepository;
use App\Repositories\User\PurchaseReportRepository;
use App\Repositories\User\SalesReportRepository;
use App\Services\Api\Marketing\MarketingPurchases;
use App\Services\Api\Marketing\MarketingSendingControls;
use App\Services\Reports\Concerns\GroupsByPeriod;
use App\Services\Reports\Report;
use App\Services\Reports\ReportPeriod;
use App\Services\Reports\SalesFigures;
use App\Services\Shared\BusinessCalendar;
use App\Services\Shared\WorkspaceAccess;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * One of Marketing's reports (Doc 21 section 21.35). On its campaigns (Phase
 * J1): the campaign e-mails of a period, by the business's days - a journey's
 * e-mails together as the journey's - what was done with them since, and what
 * they brought, as Marketing's Overview counts it (MarketingPurchases). By
 * location a campaign's own, a sale's its own; narrowed to one campaign or
 * journey. Nothing here is a sale of its own. On its contacts and what
 * reaching them costs (Phase J2): counted for the whole business, as a
 * contact has no location, and none of them named.
 */
abstract class MarketingReport extends Report
{
    // Its rows by period, every one of the range, or biggest first.
    use GroupsByPeriod;

    /** The note on what opens and clicks can say. */
    protected const ESTIMATE = "Opens and clicks are counted while Settings → Marketing track them, each e-mail once. An open is its picture being loaded: some mail apps load every picture by themselves, others none, so opens are an estimate.";

    public function __construct(
        SalesReportRepository $sales,
        SalesFigures $figures,
        ReportPeriod $period,
        PurchaseReportRepository $purchases,
        ExpenseReportRepository $expenses,
        protected MarketingReportRepository $marketing,
        protected MarketingContactReportRepository $contacts,
        protected MarketingAttributionRepository $attribution,
        protected MarketingPurchases $brought,
        protected LocationRepository $locations,
        protected BusinessCalendar $calendar,
        protected WorkspaceAccess $access,
        protected MarketingSendingControls $controls,
    ) {
        parent::__construct($sales, $figures, $period, $purchases, $expenses);
    }

    /** The period a report covers, and the campaign or journey it is narrowed to. */
    protected function scope(array $filters): string
    {
        return $this->between($filters).(isset($filters['campaign_name']) ? " · {$filters['campaign_name']}" : '');
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} the first and last moments of the period's business days, in UTC */
    protected function instants(Workspace $workspace, array $filters): array
    {
        $zone = $this->calendar->timezone($workspace);

        return [CarbonImmutable::parse($filters['from'], $zone)->startOfDay()->utc(), CarbonImmutable::parse($filters['to'], $zone)->endOfDay()->utc()];
    }

    /** The business's day $moment fell on: a time, or "2026-11-21 06:00" in UTC. */
    protected function dayOf(Workspace $workspace, CarbonInterface|string $moment): string
    {
        return CarbonImmutable::parse($moment, 'UTC')->setTimezone($this->calendar->timezone($workspace))->toDateString();
    }

    /**
     * What $campaign is counted under: itself, or the journey it is an e-mail
     * of - or, one at none of the user's locations, together with any other.
     *
     * @return array{0: string, 1: string, 2: ?string} a key, its name and its page
     */
    protected function sourceOf(MarketingCampaign $campaign, array $filters): array
    {
        return match (true) {
            ! $this->covers($campaign, $filters) => ['others', 'Campaigns for Other Locations', null],
            $campaign->journey_id !== null       => ["journey:{$campaign->journey_id}", 'Journey: '.$campaign->journey->name, "/marketing/journeys/{$campaign->journey_id}"],
            default                              => ["campaign:{$campaign->id}", $campaign->name, "/marketing/campaigns/{$campaign->id}"],
        };
    }

    /** Whether $campaign's e-mails are among those $filters count, by its own location, as ReadsCampaignEmails reads them. */
    protected function covers(MarketingCampaign $campaign, array $filters): bool
    {
        return ($filters['location_ids'] === null || in_array($campaign->location_id, $filters['location_ids'], true))
            && (empty($filters['location_id']) || $campaign->location_id === null || $campaign->location_id === (int) $filters['location_id']);
    }

    /**
     * The period's e-mails and what was done with them since, grouped $by
     * campaign, day, week or month: of each group how many have each status
     * and each engagement, and by campaign its audience, its page and the day
     * its first e-mail of the period went.
     *
     * @return array<string, array<string, mixed>> by the group's key
     */
    protected function counted(Workspace $workspace, array $filters, string $by = 'campaign'): array
    {
        [$from, $to] = $this->instants($workspace, $filters);
        $timed       = in_array($by, self::PERIODS, true);
        $emails      = $this->marketing->emails($workspace, $from, $to, $filters, $timed ? 'minute' : null);
        $engagements = $this->marketing->engagements($workspace, $from, $to, $filters, $timed);
        $campaigns   = $timed ? collect() : $this->marketing->campaigns($emails->pluck('campaign_id')->unique()->values()->all());
        $blank       = array_fill_keys(['sent', 'failed', 'skipped', 'cancelled', 'queued', 'open', 'click', 'visit', 'unsubscribe'], 0);
        $rows        = $this->periodRows($filters, $by, $blank);

        $keyOf = function (object $row) use ($workspace, $filters, $by, $timed, $campaigns, $blank, &$rows): string {
            if ($timed) {
                return $this->period->bucket($this->dayOf($workspace, $row->part), $by, $filters['week_start'] ?? null);
            }

            $campaign            = $campaigns->get($row->campaign_id);
            [$key, $name, $link] = $this->sourceOf($campaign, $filters);
            $rows[$key] ??= ['group' => $name, 'audience' => $campaign->audience?->name, 'link' => $link, 'first_at' => null, ...$blank];

            return $key;
        };

        foreach ($emails as $row) {
            $key = $keyOf($row);
            $rows[$key][$row->status] += (int) $row->emails;

            if (! $timed && $row->status === 'sent') {
                $rows[$key]['first_at'] = min($rows[$key]['first_at'] ?? $row->first_at, $row->first_at);
            }
        }

        foreach ($engagements as $row) {
            $rows[$keyOf($row)][$row->type] += (int) $row->emails;
        }

        return $rows;
    }

    /**
     * What the e-mails that went in the period have led to since, at the
     * user's locations or the one chosen, grouped $by as counted() groups
     * them - of the e-mails it counts: those that led to a sale or an order,
     * the orders, the invoices, the customers new with one of them, and what
     * the invoices came to in the base currency.
     *
     * @return array{rows: array<string, array{conversions: int, orders: int, invoices: int, new_customers: int, sales: string}>, total: array{conversions: int, orders: int, invoices: int, new_customers: int, sales: string}}
     */
    protected function led(Workspace $workspace, array $filters, string $by = 'campaign'): array
    {
        [$from, $to] = $this->instants($workspace, $filters);
        $purchases   = $this->brought->ofEmails($workspace, $from, $to, $this->saleLocations($filters), $this->source($filters));
        $campaigns   = $this->marketing->campaigns($purchases->pluck('campaign_id')->unique()->values()->all());
        $purchases   = $purchases->filter(fn (array $purchase) => $this->covers($campaigns->get($purchase['campaign_id']), $filters));
        $grouped     = $purchases->groupBy(fn (array $purchase) => $by === 'campaign'
            ? $this->sourceOf($campaigns->get($purchase['campaign_id']), $filters)[0]
            : $this->period->bucket($this->dayOf($workspace, $purchase['sent_at']), $by, $filters['week_start'] ?? null));
        $figures     = fn (Collection $purchases) => [
            'conversions'   => $purchases->pluck('message_id')->unique()->count(),
            'orders'        => $purchases->where('kind', 'order')->count(),
            'invoices'      => $purchases->whereNotNull('invoice')->count(),
            'new_customers' => $this->brought->newCustomers($workspace, $purchases),
            'sales'         => Decimal::sum($purchases->pluck('invoice.base')->filter(fn ($amount) => $amount !== null)),
        ];

        return ['rows' => $grouped->map($figures)->all(), 'total' => $figures($purchases)];
    }

    /** Where the sales counted were made: the user's locations - any, for null - or the one chosen among them. */
    protected function saleLocations(array $filters): ?array
    {
        return $this->access->locationsAt(isset($filters['location_id']) ? (int) $filters['location_id'] : null);
    }

    /** The campaign or journey the report is narrowed to. */
    protected function source(array $filters): array
    {
        return array_intersect_key($filters, ['campaign_id' => true, 'journey_id' => true]);
    }

    /** Whether the user may see what sales come to: else a report counts them without amounts. */
    protected function seesSales(): bool
    {
        return $this->access->seesValues('sales');
    }

    /** The note on what sales are put down to an e-mail. */
    protected function attributed(Workspace $workspace): string
    {
        $days = $this->attribution->days($workspace->id);

        return "A sale is put down to one e-mail: the one whose link brought the order, else the latest the customer had within {$days} ".($days === 1 ? 'day' : 'days').' before it. Its value is read from its issued invoice, before tax and less its credit notes, in the base currency: a part of your sales, never more of them.';
    }

    /** $rows' $keys added up, as whole numbers. */
    protected function counts(array $rows, array $keys): array
    {
        return collect($keys)->mapWithKeys(fn (string $key) => [$key => (int) array_sum(array_column($rows, $key))])->all();
    }
}
