<?php

namespace App\Services\Api\Subscriptions;

use App\Models\User\Workspace;
use App\Repositories\User\CustomerSubscriptionOverviewRepository;
use App\Repositories\User\CustomerSubscriptionRepository;
use App\Services\Reports\ReportPeriod;
use App\Services\Shared\BusinessCalendar;
use App\Services\Shared\WorkspaceAccess;
use App\Services\User\Apps\WorkspaceApps;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Customer Subscriptions now and in a period (Doc 20 sections 20.4 and 20.32
 * - Phase I1), for its Overview and the Dashboard's Subscriptions card: at
 * the locations the user may use - or one of them - in the base currency.
 *
 * Now: MRR - each subscription billed now, its recurring charges as they
 * come to in a month, at today's rate (CustomerSubscriptionMrr) - and ARR,
 * MRR × 12; how many run, are to be cancelled, in a trial, paused, Past Due
 * and suspended; the billing periods whose invoice failed. In the period:
 * those made active and the MRR they add, trials begun and made active;
 * those ended - cancelled or expired - their MRR, and the churn rate, of
 * those active as it began; the invoices the app issued, at their base value
 * as sales count, and the missed periods it caught up. The Overview lists
 * terms ending in the next 30 days, the longest Past Due and the failed
 * invoices; both show the plans that bring the most MRR. The Overview's
 * period is This Month unless told; the Dashboard's, its own.
 */
class CustomerSubscriptionOverviewService
{
    /** How many of each the Overview lists, and how many top plans the Dashboard shows. */
    private const LISTED = 5;

    private const DASHBOARD_PLANS = 3;

    /** How far ahead the Overview looks for terms ending. */
    private const RENEWAL_DAYS = 30;

    public function __construct(
        protected CustomerSubscriptionOverviewRepository $overview,
        protected CustomerSubscriptionMrr $mrr,
        protected ReportPeriod $period,
        protected BusinessCalendar $calendar,
        protected WorkspaceAccess $access,
        protected CustomerSubscriptionRepository $subscriptions,
    ) {}

    /** The Overview: $input is validated (see CustomerSubscriptionOverviewRequest) - its range, and a custom one's days. */
    public function overview(Workspace $workspace, array $input): array
    {
        [$from, $to] = $this->period->range($workspace, $input['range'] ?? null, $input['date_from'] ?? null, $input['date_to'] ?? null);

        return $this->figures($workspace, $from, $to, null, true);
    }

    /**
     * Its figures from $from to $to (the business's days) at $locationId of
     * the user's - all of them, for null - with, when $lists, what the
     * Overview lists.
     */
    public function figures(Workspace $workspace, string $from, string $to, ?int $locationId, bool $lists): array
    {
        $timezone  = $this->calendar->timezone($workspace);
        $start     = CarbonImmutable::parse($from, $timezone)->startOfDay()->utc();
        $end       = CarbonImmutable::parse($to, $timezone)->endOfDay()->utc();
        $today     = $this->calendar->today($workspace);
        $locations = $this->locations($locationId);
        $appId     = WorkspaceApps::for($workspace)->row('subscriptions')?->app_id;

        $billing   = $this->overview->billing($workspace, $locations);
        $values    = $this->mrr->of($workspace, $billing);
        $mrr       = $this->mrr->total($values);
        $activated = $this->overview->activated($workspace, $start, $end, $locations);
        $ended     = $this->overview->ended($workspace, $start, $end, $locations);
        $atStart   = $this->overview->activeAt($workspace, $start, $locations);

        return [
            'from'      => $from,
            'to'        => $to,
            'currency'  => $workspace->base_currency,
            'lists'     => $lists,
            'mrr'       => [...$mrr, 'arr' => Decimal::round(bcmul($mrr['total'], '12', 2)), 'subscriptions' => $billing->count()],
            'standing'  => $this->overview->standing($workspace, $locations),
            'activated' => [
                'count'     => $activated->count(),
                'converted' => $activated->whereNotNull('trial_started_at')->count(),
                'trials'    => $this->overview->trialsBegun($workspace, $start, $end, $locations),
                'mrr'       => $this->mrr->total($this->mrr->of($workspace, $activated))['total'],
            ],
            'ended'     => [
                'count'     => $ended->count(),
                'active_at_start' => $atStart,
                'rate'      => $atStart > 0 ? number_format($ended->count() * 100 / $atStart, 1, '.', '') : null,
                'mrr'       => $this->mrr->total($this->mrr->of($workspace, $ended))['total'],
            ],
            'invoiced'  => [
                ...($appId ? $this->overview->invoiced($workspace, $from, $to, $locations, $appId) : ['count' => 0, 'total' => '0.00']),
                'caught_up' => $this->overview->caughtUp($workspace, $from, $to, $locations),
            ],
            'failed'    => $this->overview->failed($workspace, $locations, $lists ? self::LISTED : 0),
            'renewing'  => $lists ? $this->overview->renewing($workspace, $today->toDateString(), $today->addDays(self::RENEWAL_DAYS)->toDateString(), $locations, self::LISTED) : null,
            'past_due'  => $lists ? $this->overview->pastDue($workspace, $locations, self::LISTED) : null,
            'top_plans' => $this->topPlans($billing, $values, $lists ? self::LISTED : self::DASHBOARD_PLANS),
        ];
    }

    /**
     * Phase I2a: what customer $contactId's subscriptions at the user's
     * locations bring each month now - their MRR, as the Overview counts it,
     * and how many of theirs are billed now - for their contact page.
     *
     * @return array{currency: string, mrr: array{total: string, unrated: int}, subscriptions: int}
     */
    public function customer(Workspace $workspace, int $contactId): array
    {
        abort_if($this->subscriptions->contactFor($workspace, $contactId) === null, 404, 'Contact not found.');

        $billing = $this->overview->billing($workspace, $this->access->locations(), $contactId);

        return ['currency' => $workspace->base_currency, 'mrr' => $this->mrr->total($this->mrr->of($workspace, $billing)), 'subscriptions' => $billing->count()];
    }

    /**
     * The $limit plans bringing the most MRR now: each its name, how many of
     * the subscriptions billed now are on it, and their MRR - those of a
     * currency without a rate today counted, not added.
     *
     * @param  array<int, string|null>  $values
     */
    private function topPlans(Collection $billing, array $values, int $limit): array
    {
        return $billing->groupBy('customer_plan_id')
            ->map(fn (Collection $rows) => [
                'name'          => $rows->first()->plan,
                'subscriptions' => $rows->count(),
                'mrr'           => $this->mrr->total($rows->mapWithKeys(fn ($row) => [(int) $row->id => $values[(int) $row->id]])->all())['total'],
            ])
            ->sort(fn (array $a, array $b) => bccomp($b['mrr'], $a['mrr'], 2) ?: strcmp((string) $a['name'], (string) $b['name']))
            ->take($limit)
            ->values()
            ->all();
    }

    /** The user's locations - every one, for null - or $locationId of them alone. */
    private function locations(?int $locationId): ?array
    {
        $allowed = $this->access->locations();

        if ($locationId === null) {
            return $allowed;
        }

        return $allowed === null || in_array($locationId, $allowed, true) ? [$locationId] : [];
    }
}
