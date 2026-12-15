<?php

namespace App\Services\Api\Subscriptions;

use App\Models\User\Contact;
use App\Models\User\CustomerPlan;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionEvent;
use App\Models\User\EcommerceOrder;
use App\Models\User\EcommerceOrderLine;
use App\Models\User\SalesDocument;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\CustomerPlanRepository;
use App\Repositories\User\CustomerSubscriptionEventRepository;
use App\Repositories\User\CustomerSubscriptionRepository;
use App\Repositories\User\CustomerSubscriptionSettingRepository;
use App\Services\Shared\ActivityLogService;
use App\Services\User\Apps\WorkspaceApps;
use App\Services\User\Workspaces\WorkspaceSequence;

/**
 * Subscriptions bought at the storefront (Doc 20 Phase I4a, section 20.34).
 *
 * As an online order is confirmed - its invoice issued - each of its lines
 * that bought a plan becomes a subscription for the order's customer at the
 * order's location: active from the day it is confirmed and anchored on it,
 * on the plan's version bought at that version's quantities, invoiced as
 * Settings → Subscriptions says. Its first period - with its one-time
 * charges - is billed by the order's invoice, which the customer paid for
 * at checkout: the schedule bills from the next.
 *
 * What stops it stops the order's confirmation (EcommerceOrderChecks):
 * Subscriptions off, or the plan or version bought gone, or an item it
 * bills inactive.
 */
class CustomerSubscriptionOrders
{
    public function __construct(
        protected CustomerSubscriptionRepository $subscriptions,
        protected CustomerPlanRepository $plans,
        protected CustomerSubscriptionSettingRepository $settings,
        protected CustomerSubscriptionEventRepository $events,
        protected CustomerSubscriptionLineMaker $lineMaker,
        protected CustomerSubscriptionPeriods $periods,
        protected WorkspaceSequence $sequence,
    ) {}

    /**
     * What stops $order's lines that bought a plan becoming subscriptions,
     * each titled by $title (EcommerceOrderChecks::title) - none for an
     * order that bought none.
     *
     * @param  callable(EcommerceOrderLine): string  $title
     * @return list<string>
     */
    public function problems(Workspace $workspace, EcommerceOrder $order, callable $title): array
    {
        $lines = $this->planLines($order);

        if ($lines === []) {
            return [];
        }

        if (! WorkspaceApps::for($workspace)->has('subscriptions')) {
            return ["{$title($lines[0])} is a subscription: turn on Subscriptions to confirm the order."];
        }

        $problems = [];

        foreach ($lines as $line) {
            $bought = $this->bought($workspace, $line);

            if ($bought === null) {
                $problems[] = "The plan {$title($line)} was bought on is no longer among the business's plans.";

                continue;
            }

            $items = $this->plans->itemsFor($workspace, array_map(fn (array $part) => (int) $part['item_id'], $bought['snapshot']['lines'] ?? []));

            foreach ($items as $item) {
                if (! $item->is_active) {
                    $problems[] = "{$item->name}, on the plan {$bought['plan']->name}, is inactive in Items: make it active, then confirm the order.";
                }
            }
        }

        return $problems;
    }

    /**
     * Inside the transaction confirming $order - its checks passed, $invoice
     * issued on $today to $contact - a subscription made for each line that
     * bought a plan: none for an order that bought none.
     *
     * @return list<CustomerSubscription>
     */
    public function make(Workspace $workspace, User $user, EcommerceOrder $order, Contact $contact, SalesDocument $invoice, string $today): array
    {
        $made = [];

        foreach ($this->planLines($order) as $line) {
            $bought = $this->bought($workspace, $line) ?? abort(409, "The plan {$line->title} was bought on is no longer among the business's plans.");
            $made[] = $this->madeFrom($workspace, $user, $order, $contact, $invoice, $today, $bought['plan'], $bought['snapshot'], (int) $line->plan_version);
        }

        return $made;
    }

    /** The subscription $order bought on $plan's version $version, its first period billed by $invoice. */
    private function madeFrom(Workspace $workspace, User $user, EcommerceOrder $order, Contact $contact, SalesDocument $invoice, string $today, CustomerPlan $plan, array $snapshot, int $version): CustomerSubscription
    {
        $versionLines = $snapshot['lines'] ?? [];
        $lines        = $this->lineMaker->linesOf($versionLines, array_map(fn (array $line) => ['quantity' => $line['quantity'] ?? '1'], $versionLines));
        $terms        = isset($snapshot['term_periods']);
        $settings     = $this->settings->forWorkspace($workspace);

        $subscription = $this->subscriptions->create($workspace, [
            'number'             => $settings->subscription_prefix.sprintf('%05d', $this->sequence->next($workspace->id, CustomerSubscription::NUMBER_SEQUENCE)),
            'status'             => CustomerSubscription::ACTIVE,
            'contact_id'         => $contact->id,
            'customer_plan_id'   => $plan->id,
            'plan_version'       => $version,
            'location_id'        => $order->location_id,
            'ecommerce_order_id' => $order->id,
            'currency'           => $snapshot['currency'] ?? $plan->currency,
            'start_date'         => $today,
            'anchor_date'        => $today,
            'trial_end_date'     => null,
            'trial_auto_convert' => (bool) ($snapshot['trial_auto_convert'] ?? true),
            'trial_charges'      => $snapshot['trial_charges'] ?? CustomerPlan::TRIAL_CHARGES_AFTER,
            'proration'          => $snapshot['proration'] ?? CustomerPlan::PRORATE_NONE,
            'term_periods'       => $snapshot['term_periods'] ?? null,
            'renewal'            => $terms ? ($snapshot['renewal'] ?? CustomerPlan::RENEWAL_AUTOMATIC) : CustomerPlan::RENEWAL_AUTOMATIC,
            'renewal_price'      => $terms ? ($snapshot['renewal_price'] ?? CustomerPlan::RENEWAL_PRICE_KEEP) : CustomerPlan::RENEWAL_PRICE_KEEP,
            'interval_count'     => (int) ($snapshot['interval_count'] ?? $plan->interval_count),
            'interval_unit'      => $snapshot['interval_unit'] ?? $plan->interval_unit,
            'timing'             => $snapshot['timing'] ?? $plan->timing,
            'invoice_method'     => $settings->default_invoice_method,
            'discount_type'      => null,
            'discount_value'     => null,
            'discount_amount'    => '0.00',
            'amount'             => $this->lineMaker->recurring($lines),
            'activated_at'       => now(),
            'activated_by'       => $user->id,
            'activation_source'  => CustomerSubscription::SOURCE_ORDER,
            'agreement'          => "Bought online in order {$order->number}.",
            'agreed_at'          => $order->placed_at ?? now(),
            'created_by'         => $user->id,
            'updated_by'         => $user->id,
        ]);
        $this->subscriptions->replaceLines($subscription, $lines);
        $subscription = $this->subscriptions->loadShown($subscription);

        // Its first period, paid for with the order: billed by the order's invoice, so the schedule bills from the next.
        $period = $this->periods->begin($subscription, $this->periods->at($subscription, 0), $today, false, $user);
        $this->periods->finish($subscription, $period, $invoice, false);
        $this->subscriptions->update($subscription, ['next_invoice_date' => $this->periods->billOnAfter($subscription, 0)]);
        $this->events->record($subscription, CustomerSubscriptionEvent::ACTIVATED, CustomerSubscription::DRAFT, $today, "Bought online in order {$order->number}.", $user);

        ActivityLogService::record('created', "Added subscription {$subscription->number} for {$contact->name} on {$plan->name} ({$plan->code}), active, bought online in order {$order->number}", $subscription, ['source' => 'api']);

        return $subscription;
    }

    /** $order's lines that bought a plan. @return list<EcommerceOrderLine> */
    private function planLines(EcommerceOrder $order): array
    {
        return $order->lines->filter(fn (EcommerceOrderLine $line) => $line->kind === EcommerceOrderLine::PRODUCT && $line->plan_version !== null)->values()->all();
    }

    /** The plan $line bought and its version's terms - none when either is gone. @return array{plan: CustomerPlan, snapshot: array}|null */
    private function bought(Workspace $workspace, EcommerceOrderLine $line): ?array
    {
        $plan    = $line->customer_plan_id ? $this->plans->findFor($workspace, $line->customer_plan_id) : null;
        $version = $plan ? $this->plans->findVersion($plan, (int) $line->plan_version) : null;

        return $version ? ['plan' => $plan, 'snapshot' => $version->snapshot ?? []] : null;
    }
}
