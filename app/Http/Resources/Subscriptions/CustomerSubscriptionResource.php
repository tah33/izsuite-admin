<?php

namespace App\Http\Resources\Subscriptions;

use App\Http\Resources\Sales\DocumentEmailResource;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionEvent;
use App\Models\User\CustomerSubscriptionLine;
use App\Services\Api\Subscriptions\CustomerSubscriptionOrders;
use App\Services\Api\Subscriptions\CustomerSubscriptionSources;
use App\Services\Crm\OpportunityDocuments;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A subscription's page (Doc 20 Phases B1 and B2): its customer, plan and
 * the plan version it took, location, salesperson and team, own billing
 * address (none: its customer's) and terms; its lines and the add-ons taken,
 * each with its place in the plan version; its discount and what each period
 * comes to after it; its schedule (CustomerSubscriptionService::schedule());
 * and, once active, who activated it, when, from where and how the customer
 * agreed. Phase E2a: paused, its pause.
 */
class CustomerSubscriptionResource extends JsonResource
{
    /** @param  array<string, mixed>  $schedule */
    public function __construct($resource, private array $schedule = [])
    {
        parent::__construct($resource);
    }

    public function toArray(Request $request): array
    {
        return [
            'id'                 => $this->id,
            'number'             => $this->number,
            'status'             => $this->status,
            // Phase G2a: Past Due - shown as its status, active underneath - and since when.
            'dunning'            => $this->dunning,
            'past_due_on'        => $this->past_due_on?->toDateString(),
            'contact'            => ['id' => $this->contact_id, 'name' => $this->contact?->name],
            // Phase I2b: the quotation or sales order it was made from, for whoever may see that kind.
            'source'             => app(CustomerSubscriptionSources::class)->shownSource($this->resource),
            // Phase I3: the CRM opportunity it was made from, for whoever sees it while CRM is on.
            'opportunity'        => app(OpportunityDocuments::class)->shownLink($this->resource),
            // Phase I4b: the online order it was bought in, for whoever may see that order while eCommerce is on or has records.
            'ecommerce_order'    => ($order = app(CustomerSubscriptionOrders::class)->shownOrder($this->resource)) ? ['id' => $order->id, 'number' => $order->number] : null,
            // Phase E4a: its plan's current version - a newer one than its own offers its new price.
            'plan'               => ['id' => $this->customer_plan_id, 'code' => $this->plan?->code, 'name' => $this->plan?->name, 'version' => $this->plan?->version],
            'plan_version'       => $this->plan_version,
            'location'           => ['id' => $this->location_id, 'name' => $this->location?->name],
            'salesperson'        => $this->salesperson ? ['id' => $this->salesperson->id, 'name' => trim("{$this->salesperson->first_name} {$this->salesperson->last_name}")] : null,
            'sales_team'         => $this->salesTeam ? ['id' => $this->salesTeam->id, 'name' => $this->salesTeam->name] : null,
            'billing_address'    => $this->billing_address,
            'currency'           => $this->currency,
            'start_date'         => $this->start_date?->toDateString(),
            'anchor_date'        => $this->anchor_date?->toDateString(),
            // Phase D1: its trial, and how it ended.
            'trial_end_date'     => $this->trial_end_date?->toDateString(),
            'trial_auto_convert' => $this->trial_auto_convert,
            'trial_charges'      => $this->trial_charges,
            'proration'          => $this->proration,
            'term_periods'       => $this->term_periods,
            'renewal'            => $this->renewal,
            'renewal_price'      => $this->renewal_price,
            'trial_started_at'   => $this->trial_started_at?->toIso8601String(),
            'trial_started_by'   => $this->trialStarter ? trim("{$this->trialStarter->first_name} {$this->trialStarter->last_name}") : null,
            'trial_notice'       => $this->trial_notice,
            'trial_notice_at'    => $this->trial_notice_at?->toIso8601String(),
            'agreed_at'          => $this->agreed_at?->toIso8601String(),
            'ended_at'           => $this->ended_at?->toIso8601String(),
            'ended_by'           => $this->ender ? trim("{$this->ender->first_name} {$this->ender->last_name}") : null,
            'end_reason'         => $this->end_reason,
            // Phase E1: its cancellation - scheduled or made - from when, why, at whose request, its unused days credited or not, by whom.
            'cancels_on'         => $this->cancels_on?->toDateString(),
            'cancel_when'        => $this->cancel_when,
            'cancel_reason'      => $this->cancel_reason,
            'cancel_requested_by' => $this->cancel_requested_by,
            'cancel_credit'      => $this->cancel_credit,
            'cancel_scheduled_by' => $this->cancelScheduler ? trim("{$this->cancelScheduler->first_name} {$this->cancelScheduler->last_name}") : null,
            'cancel_scheduled_at' => $this->cancel_scheduled_at?->toIso8601String(),
            // Phase H2b: scheduled by its customer, from their portal.
            'cancel_from_portal' => (bool) $this->cancel_from_portal,
            'cancel_credit_note' => $this->cancelCreditNote ? ['id' => $this->cancelCreditNote->id, 'number' => $this->cancelCreditNote->number] : null,
            // Phase E2a: the pause it is in - from when, why, the day it is expected to resume, its billing and service access meanwhile, by whom.
            'pause'              => $this->status === CustomerSubscription::PAUSED && $this->pause ? [
                'paused_on'  => $this->pause->paused_on->toDateString(),
                'resumes_on' => $this->pause->resumes_on?->toDateString(),
                'reason'     => $this->pause->reason,
                'billing'    => $this->pause->billing,
                'access'     => $this->pause->access,
                'paused_by'  => $this->pause->pauser ? trim("{$this->pause->pauser->first_name} {$this->pause->pauser->last_name}") : null,
                'paused_at'  => $this->pause->created_at?->toIso8601String(),
                // Phase E2c: with a prorated adjustment, the credit note of its days from the pause - none: nothing credited.
                'credit_note' => $this->pause->creditNote ? ['id' => $this->pause->creditNote->id, 'number' => $this->pause->creditNote->number] : null,
            ] : null,
            'interval_count'     => $this->interval_count,
            'interval_unit'      => $this->interval_unit,
            'timing'             => $this->timing,
            'invoice_method'     => $this->invoice_method,
            'payment_terms'      => $this->payment_terms,
            'customer_reference' => $this->customer_reference,
            'notes'              => $this->notes,
            'discount_type'      => $this->discount_type,
            'discount_value'     => $this->discount_value,
            'discount_amount'    => $this->discount_amount,
            'amount'             => $this->amount,
            'schedule'           => $this->schedule,
            'activated_at'       => $this->activated_at?->toIso8601String(),
            'activated_by'       => $this->activator ? trim("{$this->activator->first_name} {$this->activator->last_name}") : null,
            'activation_source'  => $this->activation_source,
            'agreement'          => $this->agreement,
            'lines'              => $this->lines->map(fn (CustomerSubscriptionLine $line) => $this->line($line))->values()->all(),
            'addons'             => $this->addons->map(fn (CustomerSubscriptionLine $line) => $this->line($line))->values()->all(),
            // Phase D2b: its quantities and add-ons changed, the latest first.
            'changes'            => CustomerSubscriptionChangeResource::collection($this->changes)->resolve($request),
            // Phase H3: its confirmation e-mailed, newest first - queued, sent or failed.
            'emails'             => DocumentEmailResource::collection($this->emails)->resolve($request),
            'history'            => $this->events->map(fn (CustomerSubscriptionEvent $event) => [
                'id'           => $event->id,
                'event'        => $event->event,
                'from_status'  => $event->from_status,
                'to_status'    => $event->to_status,
                'effective_on' => $event->effective_on?->toDateString(),
                'note'         => $event->note,
                'by'           => $event->user ? trim("{$event->user->first_name} {$event->user->last_name}") : null,
                // Phase H2b: by no member, but its customer, from their portal - not the schedule.
                'by_customer'  => (bool) $event->by_customer,
                'at'           => $event->created_at?->toIso8601String(),
            ])->values()->all(),
        ];
    }

    private function line(CustomerSubscriptionLine $line): array
    {
        return [
            'plan_position'     => $line->plan_position,
            'item'              => $line->item?->name,
            'description'       => $line->description,
            'billing_model'     => $line->billing_model,
            'charge_kind'       => $line->charge_kind,
            'usage_metric'      => $line->usageMetric?->name,
            'usage_unit'        => $line->usageMetric?->unit,
            'quantity'          => $line->quantity,
            'included_quantity' => $line->included_quantity,
            'unit_price'        => $line->unit_price,
            'tiers'             => $line->tiers ?? [],
            'discountable'      => $line->discountable,
            'amount'            => $line->amount,
        ];
    }
}
