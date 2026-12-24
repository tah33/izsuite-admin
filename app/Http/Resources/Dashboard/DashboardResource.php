<?php

namespace App\Http\Resources\Dashboard;

use App\Http\Resources\Ecommerce\EcommerceOverviewResource;
use App\Http\Resources\Loyalty\LoyaltyFiguresResource;
use App\Http\Resources\Marketing\MarketingFiguresResource;
use App\Http\Resources\Pos\PosOverviewResource;
use App\Http\Resources\Subscriptions\CustomerSubscriptionOverviewResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The Dashboard (Doc 02): the range it covers, Sales Lite's cards and
 * outstanding invoices - null while Sales is off - the Purchases card - null
 * while Purchases is off - the Expenses card - null while Expenses is off -
 * the Transaction Overview, with a series for each app on, the newest
 * transactions of all of them, and the payment accounts' balances at the
 * end of the range. Totals are in the base currency; each listed record in
 * its own. Since Doc 17 Phase G4, CRM's figures - null while CRM is off. A
 * part the user's role may not see is null too, or left out of the chart
 * and the transactions. Wraps DashboardService::summary().
 */
class DashboardResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $sales = $this->resource['sales'];
        $crm   = $this->resource['crm'];
        $money = fn (array $value) => ['amount' => $value['total'], 'unrated' => $value['unrated']];

        return [
            'from'      => $this->resource['from'],
            'to'        => $this->resource['to'],
            'as_of'     => $this->resource['as_of'],
            'sales'     => $sales ? [
                'net_sales'         => $sales['net_sales'],
                'invoices'          => $sales['invoices'],
                'received'          => $sales['received'],
                'outstanding'       => $sales['outstanding'],
                'outstanding_count' => $sales['outstanding_count'],
                'overdue'           => $sales['overdue'],
                'overdue_count'     => $sales['overdue_count'],
                'outstanding_rows'  => array_map(fn (array $row) => [
                    'id'             => $row['id'],
                    'number'         => $row['number'],
                    'customer'       => $row['customer'],
                    'due_date'       => $row['due_date'],
                    'outstanding'    => $row['outstanding'],
                    'currency'       => $row['currency'],
                    'payment_status' => $row['payment_status'],
                    'overdue'        => $row['days_overdue'] > 0,
                ], $sales['outstanding_rows']),
                // The full Sales app's Sales Pipeline (Doc 16 Phase H1): each {count, value}, null for a kind the role does not see.
                'pipeline'          => $sales['pipeline'] ?? null,
            ] : null,
            'purchases' => $this->resource['purchases'],
            'expenses'  => $this->resource['expenses'],
            'chart'     => $this->resource['chart'],
            // Null for a role that may open none of these kinds.
            'recent'    => $this->resource['recent'] === null ? null : array_map(fn (array $row) => array_diff_key($row, ['created' => true]), $this->resource['recent']),
            'accounts'  => $this->resource['accounts'],
            // Phase G4: the leads' figures null without them, the activities' for someone who may not view activities; values with how many were left out for want of a rate.
            'crm'       => $crm ? [
                'closing_soon_days' => $crm['closing_soon_days'],
                'leads'             => $crm['leads'],
                'open'              => ['count' => $crm['open']['count'], 'value' => $money($crm['open']['value']), 'weighted' => $money($crm['open']['weighted'])],
                'closing_soon'      => $crm['closing_soon'],
                'activities'        => $crm['activities'],
            ] : null,
            // Doc 18 Phase G2: POS today, as its Overview shows it.
            'pos'       => isset($this->resource['pos']) ? (new PosOverviewResource($this->resource['pos']))->toArray($request) : null,
            // Doc 19 Phase J1: eCommerce over the range, as its Overview counts it - its figures, without its lists.
            'ecommerce' => isset($this->resource['ecommerce']) ? (new EcommerceOverviewResource($this->resource['ecommerce']))->toArray($request) : null,
            // Doc 20 Phase I1: Subscriptions now and over the range, as its Overview counts them - its figures and top plans, without its lists.
            'subscriptions' => isset($this->resource['subscriptions']) ? (new CustomerSubscriptionOverviewResource($this->resource['subscriptions']))->toArray($request) : null,
            // Doc 21 Phase I3a: Marketing's and Loyalty's, now and over the range, as their Overviews count them.
            'marketing' => isset($this->resource['marketing']) ? new MarketingFiguresResource($this->resource['marketing']) : null,
            'loyalty'   => isset($this->resource['loyalty']) ? new LoyaltyFiguresResource($this->resource['loyalty']) : null,
        ];
    }
}
