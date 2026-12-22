<?php

namespace App\Services\Reports\Loyalty;

use App\Models\User\LoyaltyProgramme;
use App\Models\User\Workspace;
use App\Repositories\User\ExpenseReportRepository;
use App\Repositories\User\LoyaltyReportRepository;
use App\Repositories\User\PurchaseReportRepository;
use App\Repositories\User\SalesReportRepository;
use App\Services\Reports\Concerns\GroupsByPeriod;
use App\Services\Reports\Report;
use App\Services\Reports\ReportPeriod;
use App\Services\Reports\SalesFigures;
use App\Services\Shared\BusinessCalendar;
use App\Services\Shared\WorkspaceAccess;
use Illuminate\Support\Collection;

/**
 * One of Loyalty's reports on its members and points (Doc 21 section 21.35 -
 * Phase J3a), from the point ledger, by the business's days: of the
 * programmes seen at the user's locations, or at the one chosen, and of one
 * programme where it is narrowed to it - as Loyalty's Overview counts them.
 * Points are no money: what they are worth, or took off a sale, is said
 * beside them. No member is named.
 */
abstract class LoyaltyReport extends Report
{
    // Its rows by period, every one of the range, or biggest first.
    use GroupsByPeriod;

    /** The channels sales earn and spend points in. */
    protected const CHANNELS = ['sales' => 'Sales Invoices', 'pos' => 'Point of Sale', 'store' => 'Online Store', 'subscriptions' => 'Subscriptions'];

    /** The kinds of movement that give new points. */
    protected const EARNED = ['sale', 'joining', 'birthday', 'by_hand', 'journey', 'referral'];

    protected const NO_TIER = 'No Tier';

    /** The days ahead in which points about to expire are counted. */
    protected const SOON = 30;

    /** The kinds of movement that take points: they count as what they took. */
    private const TAKING = ['taken_back', 'taken_away', 'redeemed', 'lapsed', 'closed'];

    public function __construct(
        SalesReportRepository $sales,
        SalesFigures $figures,
        ReportPeriod $period,
        PurchaseReportRepository $purchases,
        ExpenseReportRepository $expenses,
        protected LoyaltyReportRepository $loyalty,
        protected BusinessCalendar $calendar,
        protected WorkspaceAccess $access,
    ) {
        parent::__construct($sales, $figures, $period, $purchases, $expenses);
    }

    /** What the queries are narrowed to: the programmes at the location chosen - or the user's - and one programme alone. */
    protected function narrowed(array $filters): array
    {
        return ['location_ids' => $this->access->locationsAt(isset($filters['location_id']) ? (int) $filters['location_id'] : null), 'programme_id' => $filters['programme_id'] ?? null];
    }

    /** The period a report covers, and the programme it is narrowed to. */
    protected function scope(array $filters): string
    {
        return $this->between($filters).$this->ofProgramme($filters);
    }

    protected function ofProgramme(array $filters): string
    {
        return isset($filters['programme_name']) ? " · {$filters['programme_name']}" : '';
    }

    /**
     * The period's movements of points as $filters narrow them, by $by - a
     * programme, a tier, or a day, week or month: for each group its rows of
     * LoyaltyReportRepository::moved(), under the group's key.
     *
     * @return Collection<int|string, Collection>
     */
    protected function moved(Workspace $workspace, array $filters, string $by): Collection
    {
        $timed = in_array($by, self::PERIODS, true);

        return $this->loyalty->moved($workspace, $this->narrowed($filters), $filters['from'], $filters['to'], $timed ? 'day' : $by)
            ->groupBy(fn (object $row) => $timed ? $this->period->bucket($row->day, $by, $filters['week_start'] ?? null) : $this->keyOf($row, $by));
    }

    /** What $row is counted under: its programme, or its tier in its programme. */
    protected function keyOf(object $row, string $by): int|string
    {
        return $by === 'tier' ? "{$row->programme_id}:{$row->tier_id}" : (int) $row->programme_id;
    }

    /** The points $movements of $kinds added, or took - less than none where more was put right the other way: a sale's points corrected, a credit note voided. */
    protected function points(Collection $movements, array $kinds): int
    {
        return (int) $movements->whereIn('kind', $kinds)->sum(fn (object $row) => in_array($row->kind, self::TAKING, true) ? -$row->points : $row->points);
    }

    /**
     * A report's rows by $by: a programme's name and page, or every period of
     * the range, with what $figures makes of its movements.
     *
     * @param  callable(Collection): array  $figures
     */
    protected function grouped(Workspace $workspace, array $filters, string $by, callable $figures): array
    {
        $rows       = $this->periodRows($filters, $by, $figures(collect()));
        $programmes = $by === 'programme' ? $this->loyalty->programmes($workspace, $this->narrowed($filters)) : collect();

        foreach ($this->moved($workspace, $filters, $by) as $key => $movements) {
            $rows[$key] = [...($rows[$key] ?? $this->programme($programmes->get($key))), ...$figures($movements)];
        }

        return $rows;
    }

    /**
     * The start of a row for each tier of $programmes, by programme name, its
     * first level first, and for its members of no tier, last - under the
     * keys of keyOf().
     */
    protected function tierRows(Workspace $workspace, array $filters, Collection $programmes): array
    {
        $tiers = $this->loyalty->tiers($workspace, $this->narrowed($filters))->groupBy('programme_id');
        $rows  = [];

        foreach ($programmes->sortBy(fn (LoyaltyProgramme $programme) => mb_strtolower($programme->name)) as $programme) {
            foreach ($tiers->get($programme->id, collect()) as $tier) {
                $rows["{$programme->id}:{$tier->id}"] = [...$this->programme($programme), 'group' => $tier->name, 'programme' => $programme->name];
            }

            $rows["{$programme->id}:"] = [...$this->programme($programme), 'group' => self::NO_TIER, 'programme' => $programme->name];
        }

        return $rows;
    }

    /** A row's start for $programme: its name, leading to its page. */
    protected function programme(?LoyaltyProgramme $programme): array
    {
        return ['group' => $programme?->name ?? 'Another Programme', 'link' => $programme ? "/loyalty/programmes/{$programme->id}" : null];
    }

    /** Whether the user sees what sales come to: Sales' values. */
    protected function seesSales(): bool
    {
        return $this->access->seesValues('sales');
    }

    /** The totals of $rows' $keys, each a count. */
    protected function counts(array $rows, array $keys): array
    {
        return collect($keys)->mapWithKeys(fn (string $key) => [$key => (int) array_sum(array_column($rows, $key))])->all();
    }

    /** A headline figure that is a number. */
    protected function figure(string $label, int $value): array
    {
        return ['label' => $label, 'value' => (string) $value, 'currency' => null, 'type' => 'number'];
    }
}
