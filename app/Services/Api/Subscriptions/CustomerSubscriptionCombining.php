<?php

namespace App\Services\Api\Subscriptions;

use App\Exceptions\SubscriptionInvoiceRefused;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionPeriod;
use App\Models\User\Workspace;
use App\Repositories\User\CustomerSubscriptionRepository;
use App\Repositories\User\SalesDocumentRepository;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Invoice consolidation (Doc 20 section 20.14 - Phase C2): while Settings →
 * Customer Subscriptions combines invoices, the schedule bills a customer's
 * subscriptions due the same day on one invoice, where they are alike in all
 * it holds - billing day, currency, location, payment terms, billing
 * address, salesperson and sales team, the customer's reference, how it
 * goes out, and whether their day was missed. A customer's subscriptions
 * share its tax treatment and the business's way with prices and tax, so
 * they are always compatible in tax. Each line keeps its own billing period,
 * and through it its subscription. Those alike with no other are invoiced
 * one by one (CustomerSubscriptionBilling).
 *
 * Round after round - a subscription's missed periods each in a round of
 * its own, by their billing day - each group in one transaction holding all
 * its subscriptions, taken in the order of their ids. One that fails keeps
 * each of its periods failed, with why, and is tried again, combined, on the
 * next run. Its invoice is e-mailed, and told in the Activity Log, once.
 */
class CustomerSubscriptionCombining
{
    public function __construct(
        protected CustomerSubscriptionRepository $subscriptions,
        protected SalesDocumentRepository $salesDocuments,
        protected CustomerSubscriptionPeriods $reckon,
        protected CustomerSubscriptionInvoicing $invoicing,
        protected CustomerSubscriptionChanges $changes,
        protected CustomerSubscriptionPlanChanges $planChanges,
        protected CustomerSubscriptionRenewals $renewals,
    ) {}

    /**
     * $workspace's due periods combined where they may be.
     *
     * @return array{billed: int, failed: list<int>} the periods billed, and the subscriptions whose combined invoice failed - not tried again alone this run
     */
    public function run(Workspace $workspace, string $today): array
    {
        $billed = 0;
        $failed = [];

        for ($round = 0; $round < CustomerSubscriptionBilling::MOST_A_RUN; $round++) {
            $groups = $this->groups($workspace, $today, $failed);

            if ($groups === []) {
                break;
            }

            foreach ($groups as $ids) {
                $made = $this->together($workspace, $ids, $today);

                if ($made === null) {
                    $failed = [...$failed, ...$ids];
                } else {
                    $billed += $made;
                }
            }
        }

        return ['billed' => $billed, 'failed' => $failed];
    }

    /**
     * The due subscriptions alike in what one invoice of their next periods
     * holds, two or more together - but those in $skip.
     *
     * @return list<list<int>>
     */
    private function groups(Workspace $workspace, string $today, array $skip): array
    {
        $groups = [];

        foreach ($this->subscriptions->dueIn($workspace, $today) as $id) {
            $subscription = in_array($id, $skip, true) ? null : $this->subscriptions->billingOf($workspace, $id);
            $key          = $subscription ? $this->key($workspace, $subscription, $today) : null;

            if ($key !== null) {
                $groups[$key][] = $id;
            }
        }

        return array_values(array_filter($groups, fn (array $ids) => count($ids) > 1));
    }

    /** What its next period's invoice would hold, as one key - none while it is not active or not due. */
    private function key(Workspace $workspace, CustomerSubscription $subscription, string $today): ?string
    {
        if (! $subscription->onSchedule() || ! $subscription->next_invoice_date) {
            return null;
        }

        $at = $this->reckon->next($subscription);

        // Phase E1: nothing from the day it is cancelled; (E2a) a period begun while its billing was stopped is kept as not billed, on its own;
        // (E2b) nothing from a pause that extends its term, till it resumes.
        if ($at['bill_on'] > $today || $this->reckon->cancelledBy($subscription, $at) || $this->reckon->endedBy($subscription, $at) || $this->reckon->pausedFor($subscription, $at) || $this->reckon->heldFor($subscription, $at)) {
            return null;
        }

        // Phase E3b: a plan change billed otherwise due by it begins its billing again - its period worked out afresh, on its own.
        if ($this->planChanges->beginsAgainBy($subscription, $at)) {
            return null;
        }

        $late    = $this->reckon->late($workspace, $subscription, $at, $today);
        $address = $subscription->billing_address;

        if ($address !== null) {
            ksort($address);
        }

        return json_encode([
            $subscription->contact_id, $at['bill_on'], $subscription->currency, $subscription->location_id,
            $this->invoicing->termsOf($workspace, $subscription), $address, $subscription->salesperson_id, $subscription->sales_team_id,
            $subscription->customer_reference, $this->reckon->asDraft($workspace, $subscription, $late) ? CustomerSubscription::INVOICE_DRAFT : $subscription->invoice_method, $late,
        ]);
    }

    /**
     * $ids' next periods on one invoice, inside a transaction holding all
     * their subscriptions: those still due and alike, two or more - else
     * none (0), each left to be invoiced on its own. Null: it failed, each
     * period kept failed with why.
     */
    private function together(Workspace $workspace, array $ids, string $today): ?int
    {
        sort($ids);
        $due = [];

        try {
            $periods = DB::transaction(function () use ($workspace, $ids, $today, &$due) {
                $alike = [];

                foreach ($ids as $id) {
                    $subscription = $this->subscriptions->lockForBilling($workspace, $id);
                    $key          = $subscription ? $this->key($workspace, $subscription, $today) : null;

                    if ($key !== null) {
                        $alike[$key][] = $subscription;
                    }
                }

                // Changed since they were grouped: the most of them still alike, if two or more.
                usort($alike, fn (array $one, array $other) => count($other) <=> count($one));
                $group = $alike[0] ?? [];

                if (count($group) < 2) {
                    return [];
                }

                $parts = [];

                foreach ($group as $subscription) {
                    $at                     = $this->reckon->next($subscription);

                    // Phase E4c: its renewed term's first period - its plan's current prices taken first, where it takes them at renewal.
                    $this->renewals->priceDue($workspace, $subscription, $at, $today, false);

                    // Phase D2b: its change for this period's start made first - (E3a) a plan change whose day came before it, from that day.
                    $this->changes->applyDue($workspace, $subscription, $at, $today, false);
                    $this->planChanges->makeDue($workspace, $subscription, $at, $today);

                    $due[$subscription->id] = $at;
                    $parts[]                = [$subscription, $this->reckon->begin($subscription, $at, $today, $this->reckon->late($workspace, $subscription, $at, $today), null)];
                }

                $draft   = $this->reckon->asDraft($workspace, $group[0], $parts[0][1]->late);
                $invoice = $this->invoicing->makeFor($workspace, $parts, $today, ! $draft, null);
                $billing = $invoice ? $this->salesDocuments->subscriptionPeriodIdsOf($invoice) : [];

                return array_map(function (array $part) use ($invoice, $billing, $draft) {
                    [$subscription, $period] = $part;

                    $this->subscriptions->update($subscription, ['next_invoice_date' => $this->reckon->billOnAfter($subscription, $period->sequence)]);

                    // A period none of whose lines bill anything stays off the invoice: Nothing to Bill.
                    return $this->reckon->finish($subscription, $period, in_array($period->id, $billing, true) ? $invoice : null, $draft);
                }, $parts);
            });
        } catch (Throwable $e) {
            if (! $e instanceof SubscriptionInvoiceRefused) {
                report($e);
            }

            foreach ($due as $id => $at) {
                $this->reckon->failed($workspace, $id, $at, $e, null, true);
            }

            return null;
        }

        if ($periods === []) {
            return 0;
        }

        $invoiced = array_values(array_filter($periods, fn (CustomerSubscriptionPeriod $period) => $period->status === CustomerSubscriptionPeriod::INVOICED));

        if ($invoiced !== []) {
            $this->reckon->sent($workspace, $invoiced, null);
        }

        foreach (array_filter($periods, fn (CustomerSubscriptionPeriod $period) => $period->status === CustomerSubscriptionPeriod::NOTHING) as $period) {
            $this->reckon->sent($workspace, [$period], null);
        }

        return count($periods);
    }
}
