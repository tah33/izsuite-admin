<?php

namespace App\Http\Resources\Billing;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The business's subscription as Settings shows it (Doc 13 section 11): its
 * plan and status - free, trialing, awaiting_payment, active, past_due,
 * grace, cancellation_scheduled, downgraded in its first period on a lower
 * plan, and, back on the free one, suspended or cancelled, with the plan it
 * left, when and how - the subscription it is paying for - its cycle,
 * trial, paid period, grace and a renewal paid ahead - and the invoice it
 * has still to pay, the plans to compare it with - its own marked, each with
 * the trial the business would have - its billing details, null until first
 * saved, the limits it is over - and those it will be, on the plan it moves
 * to - and whether it can pay by card, with its saved card.
 *
 * @property array{package: array|null, status: string, subscription: mixed, renewed_until: mixed, open_invoice: mixed, packages: list<array>, details: mixed, excess: ?array, coming: ?array} $resource
 */
class SubscriptionOverviewResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $subscription = $this->resource['subscription'];

        return [
            'package'         => $this->resource['package'] ? [
                'name'             => $this->resource['package']['name'],
                'removes_branding' => $this->resource['package']['removes_branding'],
            ] : null,
            'status'          => $this->resource['status'],
            'left'            => $this->resource['left'] ? [
                'package' => $this->resource['left']->leftPackage?->name,
                'on'      => $this->resource['left']->left_on->toDateString(),
                'as'      => $this->resource['left']->left_as,
            ] : null,
            'subscription'    => $subscription ? [
                'package'          => $subscription->package?->name,
                'cycle'            => $subscription->cycle,
                'trial_ends_on'    => $subscription->trial_ends_on?->toDateString(),
                'period_starts_on' => $subscription->period_starts_on?->toDateString(),
                'period_ends_on'   => $subscription->period_ends_on?->toDateString(),
                // In grace (Phase C2a): its last day; the next, back to Billing Starter.
                'grace_ends_on'    => $subscription->grace_ends_on?->toDateString(),
                // A renewal paid ahead: the plan is paid up to this day.
                'renewed_until'    => $this->resource['renewed_until']?->toDateString(),
                // A move down (Phase C2b), as the paid period ends.
                'scheduled_change' => $subscription->scheduledPackage ? [
                    'package' => $subscription->scheduledPackage->name,
                    'cycle'   => $subscription->scheduled_cycle,
                    'on'      => $subscription->period_ends_on?->copy()->addDay()->toDateString(),
                ] : null,
                // What its plan costs it, before credits and tax - and a new price izSuite applied, from its day (Doc 15 Phase C3a).
                'price'            => $subscription->price !== null ? ['currency' => $subscription->paysIn(), 'amount' => (string) $subscription->price] : null,
                'next_price'       => $subscription->next_price !== null && $subscription->next_price_from ? [
                    'amount' => (string) $subscription->next_price,
                    'from'   => $subscription->next_price_from->toDateString(),
                ] : null,
            ] : null,
            'open_invoice'    => $this->resource['open_invoice'] ? new SubscriptionInvoiceResource($this->resource['open_invoice'], toPay: true) : null,
            // The saved card's last try for it that did not go through (Phase D3): declined, to confirm, or processing.
            'last_charge'     => $this->resource['last_charge'] ? [
                'status' => $this->resource['last_charge']->status,
                'card'   => $this->resource['last_charge']->card,
                'reason' => $this->resource['last_charge']->note,
                'on'     => $this->resource['last_charge']->attempted_on?->toDateString(),
            ] : null,
            'packages'        => PackageOfferResource::collection($this->resource['packages']),
            'details'         => $this->resource['details'] ? new BillingDetailsResource($this->resource['details']) : null,
            // Over a user or location limit (Doc 13 section 14): each passed, used of its limit, and whether this user chooses what stays.
            'excess'          => $this->resource['excess'] ? [
                'users'      => $this->usedOf($this->resource['excess']['users']),
                'locations'  => $this->usedOf($this->resource['excess']['locations']),
                'can_choose' => $this->resource['excess']['can_choose'],
            ] : null,
            // Over a limit of the plan it moves to (Doc 12 section 25): used of it, what becomes then of those chosen to go, and whether that is enough.
            'coming'          => $this->resource['coming'] ? [...$this->resource['coming'], 'on' => $this->resource['coming']['on']->toDateString()] : null,
            // Paying by card on Stripe's page (Phase D2): whether it is on, and the card saved for it.
            'card_payments'   => $this->resource['card_payments'],
            'card'            => $this->resource['card'] ? [
                'brand'     => $this->resource['card']->brandName(),
                'last4'     => $this->resource['card']->last4,
                'exp_month' => $this->resource['card']->exp_month,
                'exp_year'  => $this->resource['card']->exp_year,
            ] : null,
            // izSuite's credit not used yet, by currency, to come off the next invoices (Doc 15 Phase C2b).
            'credits'         => collect($this->resource['credits'] ?? [])->map(fn (string $amount, string $currency) => ['currency' => $currency, 'amount' => $amount])->values()->all(),
        ];
    }

    /** @return array{used: int, limit: int}|null */
    private function usedOf(?array $count): ?array
    {
        return $count ? ['used' => $count['used'], 'limit' => $count['limit']] : null;
    }
}
