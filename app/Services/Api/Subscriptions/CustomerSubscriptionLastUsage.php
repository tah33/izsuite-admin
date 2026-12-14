<?php

namespace App\Services\Api\Subscriptions;

use App\Models\User\CustomerSubscriptionPeriod;
use App\Models\User\Workspace;
use App\Repositories\User\CustomerSubscriptionPeriodRepository;
use App\Repositories\User\CustomerSubscriptionRepository;
use App\Repositories\User\CustomerUsageRecordRepository;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * An ended subscription's last usage (Doc 20 section 20.23 - Phase F2): its
 * days' usage not billed on one of its periods' invoices - its last
 * period's, billed in advance - billed on an invoice of its own
 * ("SUB-00001/Usage", kind usage) by the schedule's first run after its
 * last billed day once it has approved usage there. Made, told and e-mailed
 * as a period's invoice is - one that fails kept as failed, and tried again
 * - and invoiced again the same way once voided, though it has ended.
 */
class CustomerSubscriptionLastUsage
{
    public function __construct(
        protected CustomerSubscriptionRepository $subscriptions,
        protected CustomerSubscriptionPeriodRepository $periods,
        protected CustomerUsageRecordRepository $records,
        protected CustomerSubscriptionPeriods $reckon,
        protected CustomerSubscriptionInvoicing $invoicing,
        protected CustomerUsageInvoicing $usage,
    ) {}

    /** $workspace's ended subscriptions' last usage invoiced, on $today: how many were. */
    public function run(Workspace $workspace, string $today): int
    {
        $billed = 0;

        foreach ($this->subscriptions->endedWithUsageIds($workspace) as $subscriptionId) {
            // One subscription's trouble - a failed invoice is kept on its row - never stops the others'.
            try {
                $billed += $this->bill($workspace, $subscriptionId, $today) ? 1 : 0;
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $billed;
    }

    /** $subscriptionId's last usage invoiced, where it has approved usage still to bill. */
    private function bill(Workspace $workspace, int $subscriptionId, string $today): bool
    {
        $at = null;

        try {
            $period = DB::transaction(function () use ($workspace, $subscriptionId, $today, &$at) {
                $subscription = $this->subscriptions->lockForBilling($workspace, $subscriptionId);
                $kept         = $subscription ? $this->periods->usageRowOf($subscription) : null;
                $days         = $subscription && ($kept === null || $kept->status === CustomerSubscriptionPeriod::FAILED) ? $this->usage->lastDays($subscription, $today) : null;

                if ($days === null || ! $this->records->approvedIn($subscription, $days[0], $days[1])) {
                    return null;
                }

                $at     = ['kind' => CustomerSubscriptionPeriod::USAGE, 'sequence' => null, 'starts_on' => $days[0], 'ends_on' => $days[1], 'bill_on' => CarbonImmutable::parse($days[1])->addDay()->toDateString()];
                $draft  = $this->reckon->asDraft($workspace, $subscription, false);
                $period = $this->reckon->begin($subscription, $at, $today, false, null);

                return $this->reckon->finish($subscription, $period, $this->invoicing->make($workspace, $subscription, $period, $today, ! $draft, null), $draft);
            });
        } catch (Throwable $e) {
            if ($at === null) {
                throw $e;
            }

            $this->reckon->failed($workspace, $subscriptionId, $at, $e, null);

            return false;
        }

        if ($period === null) {
            return false;
        }

        $this->reckon->sent($workspace, [$period], null);

        return true;
    }
}
