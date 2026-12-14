<?php

namespace App\Services\Api\Subscriptions;

use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionLine;
use App\Models\User\CustomerSubscriptionPeriod;
use App\Models\User\CustomerUsageMetric;
use App\Models\User\CustomerUsageRecord;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\CustomerSubscriptionRepository;
use App\Repositories\User\CustomerUsageRecordRepository;
use App\Services\Api\Sales\RefusesConflicts;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\BusinessCalendar;
use App\Services\Shared\WorkspaceAccess;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Usage records (Doc 20 section 20.23 - Phase F1): a subscription's usage of
 * the metrics it meters, recorded under Record Usage.
 *
 * - Of one of its metered lines' or usage-based add-ons' metrics, for a day
 *   its usage counts for (CustomerUsagePeriods::billedDays()); its reference,
 *   where given, its own among that metric's usage that counts.
 * - Approved at once when recorded by someone who may approve usage - else
 *   pending until someone who may approves it, or rejects it with why. One
 *   approved is reversed with why. None is changed or deleted: a wrong one
 *   is rejected or reversed, and recorded again.
 * - Each is logged.
 * - Phase F2: none for a day whose usage is billed, nor any waiting for one
 *   approved - its invoice voided, or its draft deleted, first. Usage
 *   invoiced is reversed only so too.
 * - Phase F3: a CSV file's usage (CustomerUsageTransfer) - each row checked
 *   as Record Usage checks it (problems()), then added (import()) as whoever
 *   started the import, at their locations: approved at once where they may
 *   approve usage. The import logs once, not each row.
 */
class CustomerUsageRecords
{
    use RefusesConflicts;

    public const RECORD = 'subscriptions.usage.record';

    public const APPROVE = 'subscriptions.usage.approve';

    public function __construct(
        protected CustomerUsageRecordRepository $records,
        protected CustomerSubscriptionRepository $subscriptions,
        protected CustomerUsagePeriods $periods,
        protected CustomerUsageInvoicing $billing,
        protected BusinessCalendar $calendar,
        protected WorkspaceAccess $access,
    ) {}

    /** The Usage page, at the user's locations. */
    public function list(Workspace $workspace, array $filters, int $perPage): LengthAwarePaginator
    {
        return $this->records->paginateFor($workspace, $filters, $perPage, $this->access->locations());
    }

    /**
     * $data's usage of subscription $id (see RecordCustomerUsageRequest),
     * recorded by $user: approved at once where they may approve usage.
     */
    public function record(Workspace $workspace, int $id, User $user, array $data): CustomerUsageRecord
    {
        $record   = $this->add($workspace, $id, $user, $data, $this->access->locations());
        $approves = $record->isApproved();

        ActivityLogService::record('created', "Recorded usage {$this->named($record)}: {$this->what($workspace, $record)}".($approves ? '' : ', waiting for approval'), $record, ['source' => 'api']);

        return $this->records->loadShown($record);
    }

    /**
     * Phase F3: a CSV import's row - its subscription_id and the fields
     * Record Usage takes - added as $user, who started the import, at their
     * locations: approved at once where they may approve usage. Not logged:
     * the import logs once.
     */
    public function import(Workspace $workspace, User $user, array $data): CustomerUsageRecord
    {
        return $this->add($workspace, (int) $data['subscription_id'], $user, $data, $this->access->locationsOf($user, $workspace));
    }

    /**
     * Phase F3: what keeps a CSV import's row from being added - the checks
     * Record Usage makes, for $user at their locations - by field (its
     * subscription_id, and the fields Record Usage takes): the first found.
     * None: it can be added.
     *
     * @return array<string, string>
     */
    public function problems(Workspace $workspace, User $user, array $data): array
    {
        $subscription = $this->subscriptions->findForUsage($workspace, (int) $data['subscription_id'], $this->access->locationsOf($user, $workspace));

        if ($subscription === null) {
            return ['subscription_id' => 'No subscription at your locations has this number.'];
        }

        try {
            $this->checked($workspace, $subscription, $data);
        } catch (ValidationException $e) {
            return array_map(fn (array $messages) => $messages[0], $e->errors());
        }

        return [];
    }

    /**
     * $data's usage of subscription $id, at $locationIds, recorded by $user -
     * approved at once where they may approve usage - its subscription held,
     * so its numbers go one at a time.
     */
    private function add(Workspace $workspace, int $id, User $user, array $data, ?array $locationIds): CustomerUsageRecord
    {
        $this->subscriptions->findForUsage($workspace, $id, $locationIds) ?? abort(404, 'Subscription not found.');

        $approves = $this->access->allows($user, $workspace, self::APPROVE);

        return DB::transaction(function () use ($workspace, $id, $user, $data, $approves) {
            $subscription         = $this->subscriptions->lockForUsage($workspace, $id);
            [$metric, $reference] = $this->checked($workspace, $subscription, $data);

            return $this->records->create($subscription, [
                'number'          => $this->records->nextNumberOf($subscription),
                'usage_metric_id' => $metric->id,
                'used_on'         => $data['used_on'],
                'quantity'        => $data['quantity'],
                'reference'       => $reference,
                'note'            => blank($data['note'] ?? null) ? null : trim($data['note']),
                'status'          => $approves ? CustomerUsageRecord::APPROVED : CustomerUsageRecord::PENDING,
                'recorded_by'     => $user->id,
                'approved_by'     => $approves ? $user->id : null,
                'approved_at'     => $approves ? now() : null,
            ])->setRelation('subscription', $subscription)->setRelation('metric', $metric);
        });
    }

    /**
     * $data's metric and reference, once it passes the checks recording it
     * makes: a metric $subscription meters, a day its usage counts for and
     * (Phase F2) not billed, and a reference its own. Refused otherwise,
     * under the field.
     *
     * @return array{0: CustomerUsageMetric, 1: ?string}
     */
    private function checked(Workspace $workspace, CustomerSubscription $subscription, array $data): array
    {
        $metric    = $this->meteredMetric($subscription, (int) $data['usage_metric_id']);
        $reference = blank($data['reference'] ?? null) ? null : trim($data['reference']);

        $this->checkDay($workspace, $subscription, $data['used_on']);

        // Phase F2: not for a day whose usage is billed.
        if ($by = $this->billing->billedOn($subscription, $data['used_on'])) {
            throw ValidationException::withMessages(['used_on' => "{$subscription->number}'s usage of {$this->day($workspace, $by->usage_from->toDateString())} to {$this->day($workspace, $by->usage_until->toDateString())} is billed already, {$this->billing->billedWords($by)}: no more is recorded for those days."]);
        }

        if ($reference !== null && ($kept = $this->records->withReference($subscription, $metric->id, $reference))) {
            throw ValidationException::withMessages(['reference' => "Usage {$kept->number} of {$subscription->number}'s {$metric->name} has this reference already."]);
        }

        return [$metric, $reference];
    }

    /** Usage record $id, waiting for approval, approved by $user: it counts. */
    public function approve(Workspace $workspace, int $id, User $user): CustomerUsageRecord
    {
        $record = DB::transaction(function () use ($workspace, $id, $user) {
            $record = $this->lock($workspace, $id);

            if (! $record->isPending()) {
                $this->refuse("Usage {$record->number} of {$record->subscription->number} is {$record->status} already.");
            }

            // Phase F2: not for a day whose usage is billed - unless that invoice is voided, or its draft deleted, first.
            if ($by = $this->billing->billedOn($record->subscription, $record->used_on->toDateString())) {
                $this->refuse("Usage {$record->number} of {$record->subscription->number} is for {$this->day($workspace, $record->used_on->toDateString())}, whose usage is billed already, {$this->billing->billedWords($by)}: reject it".match (true) {
                    $by->status !== CustomerSubscriptionPeriod::INVOICED => '.',
                    $by->invoice->isDraft()                              => ', or delete that draft first.',
                    default                                             => ', or void that invoice first.',
                });
            }

            return $this->records->update($record, ['status' => CustomerUsageRecord::APPROVED, 'approved_by' => $user->id, 'approved_at' => now()]);
        });

        ActivityLogService::record('updated', "Approved usage {$this->named($record)}: {$this->what($workspace, $record)}", $record, ['source' => 'api']);

        return $this->records->loadShown($record);
    }

    /** Usage record $id, waiting for approval, rejected by $user for $reason: it never counts. */
    public function reject(Workspace $workspace, int $id, User $user, string $reason): CustomerUsageRecord
    {
        return $this->close($workspace, $id, $user, $reason, CustomerUsageRecord::REJECTED);
    }

    /** Usage record $id, approved, reversed by $user for $reason: it no longer counts. */
    public function reverse(Workspace $workspace, int $id, User $user, string $reason): CustomerUsageRecord
    {
        return $this->close($workspace, $id, $user, $reason, CustomerUsageRecord::REVERSED);
    }

    /** Rejected - from pending - or reversed - from approved - for $reason. */
    private function close(Workspace $workspace, int $id, User $user, string $reason, string $as): CustomerUsageRecord
    {
        $record = DB::transaction(function () use ($workspace, $id, $user, $reason, $as) {
            $record  = $this->lock($workspace, $id);
            $from    = $as === CustomerUsageRecord::REJECTED ? CustomerUsageRecord::PENDING : CustomerUsageRecord::APPROVED;
            $whose   = "Usage {$record->number} of {$record->subscription->number}";

            if ($record->status !== $from) {
                $this->refuse(match (true) {
                    $record->isApproved() => "{$whose} is approved: reverse it instead.",
                    $record->isPending()  => "{$whose} waits for approval: reject it instead.",
                    default               => "{$whose} is {$record->status} already.",
                });
            }

            // Phase F2: usage invoiced only once that invoice is voided, or its draft deleted.
            if ($record->isInvoiced()) {
                $this->refuse("{$whose} is invoiced, {$this->billing->billedWords($record->billedPeriod)}: ".($record->billedPeriod->invoice->isDraft() ? 'delete that draft' : 'void that invoice').' first to reverse it.');
            }

            return $this->records->update($record, ['status' => $as, 'reason' => trim($reason), 'closed_by' => $user->id, 'closed_at' => now(), 'billed_period_id' => null]);
        });

        ActivityLogService::record('updated', ($as === CustomerUsageRecord::REJECTED ? 'Rejected' : 'Reversed')." usage {$this->named($record)} ({$this->what($workspace, $record)}): {$record->reason}", $record, ['source' => 'api']);

        return $this->records->loadShown($record);
    }

    private function lock(Workspace $workspace, int $id): CustomerUsageRecord
    {
        return $this->records->lockFor($workspace, $id, $this->access->locations()) ?? abort(404, 'Usage not found.');
    }

    /** The metric $metricId, which one of its metered lines or usage-based add-ons meters. */
    private function meteredMetric(CustomerSubscription $subscription, int $metricId): CustomerUsageMetric
    {
        $line = $this->periods->meteredLines($subscription)->first(fn (CustomerSubscriptionLine $line) => (int) $line->usage_metric_id === $metricId);

        return $line?->usageMetric ?? throw ValidationException::withMessages(['usage_metric_id' => "{$subscription->number} does not meter that: choose one of the metrics it meters."]);
    }

    /** Refused unless $day is one $subscription's usage counts for (CustomerUsagePeriods::billedDays()). */
    private function checkDay(Workspace $workspace, CustomerSubscription $subscription, string $day): void
    {
        $today = $this->calendar->today($workspace)->toDateString();
        $days  = $this->periods->billedDays($subscription, $today);

        if ($days === null) {
            $this->refuse(match (true) {
                $subscription->isDraft()    => "{$subscription->number} is a draft: its usage is recorded once it is active.",
                $subscription->isTrialing() => "{$subscription->number} is in its trial: its usage is recorded once it is active.",
                // Started on a day to come.
                ! $subscription->hasEnded() => "{$subscription->number} is billed from {$this->day($workspace, $subscription->start_date->toDateString())}: its usage is recorded from then.",
                default                     => "{$subscription->number} ended without being billed: it has no usage to record.",
            });
        }

        $paused = $this->periods->pausedOn($subscription, $day);
        $why    = match (true) {
            $day > $today          => 'A day to come: usage is recorded once it is used.',
            $day < $days['from']   => "{$subscription->number} is billed from {$this->day($workspace, $days['from'])}: usage before then is not recorded.",
            $day > $days['until']  => "{$subscription->number} was billed until {$this->day($workspace, $days['until'])}: usage after then is not recorded.",
            $paused !== null       => "{$subscription->number} was paused then - from {$this->day($workspace, $paused->paused_on->toDateString())}, its billing not continued: no usage is recorded for its days paused.",
            default                => null,
        };

        if ($why !== null) {
            throw ValidationException::withMessages(['used_on' => $why]);
        }
    }

    /** "3 of subscription SUB-00001". */
    private function named(CustomerUsageRecord $record): string
    {
        return "{$record->number} of subscription {$record->subscription->number}";
    }

    /** "API Calls (API-CALLS), 12,500 on 14 Dec 2026", for the Activity Log. */
    private function what(Workspace $workspace, CustomerUsageRecord $record): string
    {
        return "{$record->metric->name} ({$record->metric->code}), ".CustomerUsagePeriods::quantityWords((string) $record->quantity)." on {$this->day($workspace, $record->used_on->toDateString())}";
    }

    private function day(Workspace $workspace, string $day): string
    {
        return date($workspace->date_format ?: 'd M Y', strtotime($day));
    }
}
