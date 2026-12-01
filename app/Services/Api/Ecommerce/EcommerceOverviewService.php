<?php

namespace App\Services\Api\Ecommerce;

use App\Models\User\Workspace;
use App\Repositories\User\EcommerceOverviewRepository;
use App\Services\Reports\ReportPeriod;
use App\Services\Shared\BusinessCalendar;
use App\Services\Shared\WorkspaceAccess;
use App\Support\Decimal;
use Carbon\CarbonImmutable;

/**
 * eCommerce in a period (Doc 19 sections 19.3 and 19.40 - Phase J1), for its
 * Overview and the Dashboard's eCommerce card: at the locations the user may
 * use - or one of them - in the base currency. The orders placed, cancelled
 * ones apart; its sales - its orders' issued invoices, by their days, as
 * 19.40 says only valid issued invoices count - how many, their total and the
 * average order; the orders waiting now for payment and for delivery; carts
 * abandoned, and recovered; returns asked for and refunds made; and the
 * products that took the most. The Overview's period is This Month unless
 * told; the Dashboard's, its own.
 */
class EcommerceOverviewService
{
    /** How many orders waiting the Overview lists; how many top products it and the Dashboard show. */
    private const WAITING_SHOWN = 5;

    private const TOP_SHOWN = 5;

    private const DASHBOARD_TOP = 3;

    public function __construct(
        protected EcommerceOverviewRepository $overview,
        protected ReportPeriod $period,
        protected BusinessCalendar $calendar,
        protected WorkspaceAccess $access,
    ) {}

    /** The Overview: $input is validated (see EcommerceOverviewRequest) - its range, and a custom one's days. */
    public function overview(Workspace $workspace, array $input): array
    {
        [$from, $to] = $this->period->range($workspace, $input['range'] ?? null, $input['date_from'] ?? null, $input['date_to'] ?? null);

        return $this->figures($workspace, $from, $to, null, true);
    }

    /**
     * Its figures from $from to $to (the business's days) at $locationId of
     * the user's - all of them, for null - with the orders waiting, when
     * $lists, as the Overview lists them.
     */
    public function figures(Workspace $workspace, string $from, string $to, ?int $locationId, bool $lists): array
    {
        $timezone  = $this->calendar->timezone($workspace);
        $start     = CarbonImmutable::parse($from, $timezone)->startOfDay()->utc();
        $end       = CarbonImmutable::parse($to, $timezone)->endOfDay()->utc();
        $locations = $this->locations($locationId);
        $sales     = $this->overview->sales($workspace, $from, $to, $locations);
        $shown     = $lists ? self::WAITING_SHOWN : 0;

        return [
            'from'                => $from,
            'to'                  => $to,
            'currency'            => $workspace->base_currency,
            'orders'              => $this->overview->orders($workspace, $start, $end, $locations),
            'sales'               => [...$sales, 'average' => $sales['count'] > 0 ? Decimal::round(bcdiv($sales['total'], (string) $sales['count'], 4)) : '0.00'],
            'awaiting_payment'    => $this->overview->awaitingPayment($workspace, $locations, $shown),
            'awaiting_fulfilment' => $this->overview->awaitingFulfilment($workspace, $locations, $shown),
            'carts'               => $this->overview->carts($workspace, $start, $end, $locations),
            'returns'             => $this->overview->returns($workspace, $start, $end, $locations),
            'top_products'        => $this->overview->topProducts($workspace, $from, $to, $locations, $lists ? self::TOP_SHOWN : self::DASHBOARD_TOP)->all(),
            'lists'               => $lists,
        ];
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
