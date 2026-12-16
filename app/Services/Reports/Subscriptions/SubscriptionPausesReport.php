<?php

namespace App\Services\Reports\Subscriptions;

use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionPause;
use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;
use App\Support\Decimal;
use Carbon\CarbonImmutable;

/**
 * Paused Subscriptions (Doc 20 section 20.35 - Phase J3b): each pause begun
 * in the period, and each in force today, by the day it began, opening its
 * subscription: how it stands - paused, resumed, or ended while paused -
 * when it resumed or is to, the days paused, its billing and service access
 * meanwhile, why, and the MRR it holds back today.
 */
class SubscriptionPausesReport extends SubscriptionReport
{
    /** A pause's billing, as Billing says it. */
    private const BILLINGS = [
        CustomerSubscriptionPause::STOP => 'Stopped', CustomerSubscriptionPause::CONTINUE => 'Going on',
        CustomerSubscriptionPause::EXTEND => 'Term extended', CustomerSubscriptionPause::PRORATE => 'Prorated',
    ];

    public function build(Workspace $workspace, array $filters): ReportTable
    {
        $base    = $workspace->base_currency;
        $today   = $this->calendar->today($workspace)->toDateString();
        $pauses  = $this->reports->pauses($workspace, $filters['from'], $filters['to'], $filters);
        $values  = $this->mrr->of($workspace, $pauses);
        $rows    = [];
        $held    = [];
        $counted = ['now' => 0, 'begun' => 0, 'unrated' => 0];

        foreach ($pauses as $pause) {
            $from     = $this->dayOn($pause->paused_on);
            $resumed  = $this->dayOn($pause->resumed_on);
            $standing = match (true) {
                $resumed !== null                               => 'Resumed',
                $pause->status === CustomerSubscription::PAUSED => 'Paused',
                default                                         => 'Ended',
            };
            // Its last day paused: the day before it resumed, today, or the day it was cancelled or expired.
            $last = match ($standing) {
                'Resumed' => CarbonImmutable::parse($resumed)->subDay()->toDateString(),
                'Paused'  => $today,
                default   => $pause->ended_at === null ? $today : $this->dayOf($workspace, (string) $pause->ended_at),
            };
            // Today's recurring charges it keeps from being billed.
            $holding = $standing === 'Paused' && $pause->billing !== CustomerSubscriptionPause::CONTINUE;

            if ($holding) {
                $held[] = $values[(int) $pause->id] ?? '0';
                $counted['unrated'] += $values[(int) $pause->id] === null ? 1 : 0;
            }

            $counted['now']   += $standing === 'Paused' ? 1 : 0;
            $counted['begun'] += $from >= $filters['from'] && $from <= $filters['to'] ? 1 : 0;
            $rows[]            = [
                'number'   => $pause->number,
                'customer' => $pause->contact_name ?? 'Removed',
                'standing' => $standing,
                'paused'   => $from,
                'resumes'  => $resumed ?? ($standing === 'Paused' ? $this->dayOn($pause->resumes_on) : null),
                'days'     => max(0, (int) CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($last)) + 1),
                'billing'  => self::BILLINGS[$pause->billing] ?? $pause->billing,
                'access'   => $pause->access === CustomerSubscriptionPause::SUSPEND ? 'Suspended' : 'Kept',
                'why'      => (string) $pause->reason,
                'mrr'      => $holding ? $values[(int) $pause->id] : null,
                'link'     => "/subscriptions/{$pause->id}",
            ];
        }

        $mrr = Decimal::sum($held);

        return new ReportTable(
            title: $filters['report_name'] ?? 'Paused Subscriptions',
            period: $this->scope($filters),
            columns: [
                $this->column('number', 'Subscription'),
                $this->column('customer', 'Customer'),
                $this->column('standing', 'Standing'),
                $this->column('paused', 'Paused On', 'date'),
                $this->column('resumes', 'Resumes On', 'date'),
                $this->column('days', 'Days Paused', 'number'),
                $this->column('billing', 'Billing'),
                $this->column('access', 'Access'),
                $this->column('why', 'Why'),
                $this->column('mrr', 'MRR Paused', 'money', $base),
            ],
            rows: $rows,
            totals: $rows === [] ? [] : ['number' => 'Total', 'mrr' => $mrr],
            summary: [
                ['label' => 'Paused Now', 'value' => (string) $counted['now'], 'currency' => null, 'type' => 'number'],
                ['label' => 'Begun in Period', 'value' => (string) $counted['begun'], 'currency' => null, 'type' => 'number'],
                ['label' => 'MRR Paused', 'value' => $mrr, 'currency' => $base],
            ],
            notes: array_values(array_filter([
                "Each pause begun in the period, and each in force today, by the day it began, opening its subscription. Standing: paused today, resumed, or ended - cancelled or expired while paused. Resumes On: the day it resumed, or is to by the schedule - none until it is resumed by hand. Days Paused: to the day before it resumed, today, or the day it ended. A Past Due subscription suspended by its rules is paused, its access suspended.",
                "Billing: while it is paused - stopped, going on, its term extended by the days paused, or prorated. MRR Paused: the recurring charges a subscription paused today is not billed for. ".self::MRR,
                $counted['unrated'] > 0 ? "{$counted['unrated']} in a currency without a rate today ".($counted['unrated'] === 1 ? 'is' : 'are').' listed without its MRR.' : null,
            ])),
        );
    }
}
