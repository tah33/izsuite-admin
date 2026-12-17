<?php

namespace App\Repositories\User;

use App\Models\User\Contact;
use App\Models\User\CustomerPlan;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionLine;
use App\Models\User\CustomerSubscriptionPause;
use App\Models\User\CustomerSubscriptionPeriod;
use App\Models\User\CustomerUsageMetric;
use App\Models\User\CustomerUsageRecord;
use App\Models\User\EcommerceOrder;
use App\Models\User\Item;
use App\Models\User\Location;
use App\Models\User\Workspace;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;

/**
 * Customer subscriptions (Doc 20 Phase B1) belong to one business, each at
 * one of its locations: every lookup is scoped to the business, and to the
 * locations the user may see, so another's subscription is simply not found.
 */
class CustomerSubscriptionRepository
{
    /** Kept by their schedule (Phase C1): active, to be cancelled (E1), or paused (E2a) - billed as before, or its periods kept as not billed. */
    private const ON_SCHEDULE = [CustomerSubscription::ACTIVE, CustomerSubscription::CANCELLATION_SCHEDULED, CustomerSubscription::PAUSED];

    private const SHOWN_WITH = [
        'contact:id,name,is_active',
        'plan:id,code,name,status,version',
        'location:id,name,is_active',
        'salesperson:id,first_name,last_name',
        'salesTeam:id,name',
        'activator:id,first_name,last_name',
        'trialStarter:id,first_name,last_name',
        'ender:id,first_name,last_name',
        // Phase E4b: who confirmed its next term by hand.
        'renewer:id,first_name,last_name',
        'events.user:id,first_name,last_name',
        // Doc 20 Phase H3: its confirmation e-mailed, newest first.
        'emails.sender:id,first_name,last_name',
        'lines.item:id,name,is_active', 'lines.usageMetric:id,name,unit,is_active',
        'addons.item:id,name,is_active', 'addons.usageMetric:id,name,unit,is_active',
        // Phase D2b: its changes, with who made or cancelled them and what billed them.
        'changes.maker:id,first_name,last_name', 'changes.canceller:id,first_name,last_name',
        'changes.creditNote:id,number', 'changes.billedPeriod:id,kind,sales_document_id', 'changes.billedPeriod.invoice:id,number',
        // Phase E3a: a plan change's plans, left and taken.
        'changes.fromPlan:id,name', 'changes.toPlan:id,name',
        // Phase E4a: who recorded a price change's answer.
        'changes.answerer:id,first_name,last_name',
        // Phase E1: who scheduled its cancellation, and the credit note of its unused days.
        'cancelScheduler:id,first_name,last_name', 'cancelCreditNote:id,number',
        // Phase E2a: the pause it is in, with who paused it; (E2b) its billing's re-anchorings; (E2c) its credit note, and its pauses' charges.
        'pause.pauser:id,first_name,last_name', 'pause.creditNote:id,number', 'anchors', 'planAnchors', 'stoppedPauses',
    ];

    /**
     * The Subscriptions page, newest first: searched by number, customer or
     * plan, filtered by status, plan and (Phase I2a) customer, at $locationIds (null: every one) -
     * each with whether a line of it is metered.
     */
    public function paginateFor(Workspace $workspace, array $filters, int $perPage, ?array $locationIds): LengthAwarePaginator
    {
        return CustomerSubscription::query()
            ->select(['id', 'number', 'contact_id', 'customer_plan_id', 'currency', 'status', 'dunning', 'interval_count', 'interval_unit', 'timing', 'amount', 'next_invoice_date', 'trial_end_date', 'cancels_on'])
            ->withExists(['lines as has_usage' => fn (Builder $query) => $query->where('billing_model', CustomerPlan::METERED)])
            // Phase E2a: a paused one's billing meanwhile, and the day it resumes.
            ->with(['contact:id,name', 'plan:id,code,name', 'pause:id,customer_subscription_id,resumes_on,billing'])
            ->where('workspace_id', $workspace->id)
            ->when($locationIds !== null, fn (Builder $query) => $query->whereIn('location_id', $locationIds))
            ->when($filters['search'] ?? null, fn (Builder $query, string $search) => $query->where(fn (Builder $query) => $query
                ->where('number', 'like', "%{$search}%")
                ->orWhereHas('contact', fn (Builder $query) => $query->where('name', 'like', "%{$search}%"))
                ->orWhereHas('plan', fn (Builder $query) => $query->where('name', 'like', "%{$search}%")->orWhere('code', 'like', "%{$search}%"))))
            ->when($filters['status'] ?? null, fn (Builder $query, string $status) => $this->withStatus($query, $status))
            ->when($filters['plan_id'] ?? null, fn (Builder $query, int|string $plan) => $query->where('customer_plan_id', (int) $plan))
            ->when($filters['contact_id'] ?? null, fn (Builder $query, int|string $contact) => $query->where('contact_id', (int) $contact))
            ->when($filters['opportunity_id'] ?? null, fn (Builder $query, int|string $opportunity) => $query->where('opportunity_id', (int) $opportunity))
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    /** Phase G2a: Past Due is an active subscription's, shown as its status - Active, one not Past Due. */
    /**
     * Doc 21 Phase B3a: the contacts - their ids - with a subscription, not a
     * draft, on one of $planIds and in one of $statuses as shown - any, for
     * either left empty.
     */
    public function holders(Workspace $workspace, array $planIds, array $statuses): Builder
    {
        return CustomerSubscription::query()
            ->where('workspace_id', $workspace->id)
            ->where('status', '!=', CustomerSubscription::DRAFT)
            ->when($planIds !== [], fn (Builder $query) => $query->whereIn('customer_plan_id', $planIds))
            ->when($statuses !== [], fn (Builder $query) => $query->where(function (Builder $any) use ($statuses) {
                foreach ($statuses as $status) {
                    $any->orWhere(fn (Builder $one) => $this->withStatus($one, $status));
                }
            }))
            ->select('contact_id');
    }

    private function withStatus(Builder $query, string $status): Builder
    {
        return match ($status) {
            CustomerSubscription::PAST_DUE  => $query->where('status', CustomerSubscription::ACTIVE)->where('dunning', CustomerSubscription::PAST_DUE),
            CustomerSubscription::ACTIVE    => $query->where('status', CustomerSubscription::ACTIVE)->whereNull('dunning'),
            // Phase G2b: Suspended, paused underneath - Paused, one not suspended.
            CustomerSubscription::SUSPENDED => $query->where('status', CustomerSubscription::PAUSED)->where('dunning', CustomerSubscription::SUSPENDED),
            CustomerSubscription::PAUSED    => $query->where('status', CustomerSubscription::PAUSED)->where(fn (Builder $paused) => $paused->whereNull('dunning')->orWhere('dunning', '!=', CustomerSubscription::SUSPENDED)),
            default                         => $query->where('status', $status),
        };
    }

    public function findFor(Workspace $workspace, int $id, ?array $locationIds): ?CustomerSubscription
    {
        return CustomerSubscription::query()
            ->where('workspace_id', $workspace->id)
            ->when($locationIds !== null, fn (Builder $query) => $query->whereIn('location_id', $locationIds))
            ->with(self::SHOWN_WITH)
            ->find($id);
    }

    public function loadShown(CustomerSubscription $subscription): CustomerSubscription
    {
        return $subscription->load(self::SHOWN_WITH);
    }

    /**
     * Doc 20 Phase H3: $subscription with what its confirmation shows - its
     * customer and location whole, its plan, its lines and add-ons with their
     * items and metrics, and what its schedule reads for its period and term.
     */
    public function loadForDocument(CustomerSubscription $subscription): CustomerSubscription
    {
        return $subscription->load([
            'contact', 'location', 'plan:id,name',
            'lines.item:id,name', 'lines.usageMetric:id,name,unit', 'addons.item:id,name', 'addons.usageMetric:id,name,unit',
            'pause', 'anchors', 'planAnchors', 'stoppedPauses',
        ]);
    }

    /** Phase F1: its subscription $id at $locationIds, with what its usage is read against - its lines and add-ons with their metrics, its pauses and re-anchorings. */
    /**
     * Doc 20 Phase H1: the subscriptions of customer $contactId that have
     * begun - none a draft - for their portal, oldest first, with what their
     * schedule reads.
     *
     * @return Collection<int, CustomerSubscription>
     */
    public function ofCustomer(Workspace $workspace, int $contactId): Collection
    {
        return CustomerSubscription::query()
            ->where('workspace_id', $workspace->id)
            ->where('contact_id', $contactId)
            ->where('status', '!=', CustomerSubscription::DRAFT)
            ->with(['plan', 'lines.item:id,name', 'lines.usageMetric:id,name,unit', 'addons.item:id,name', 'addons.usageMetric:id,name,unit',
                'pause', 'anchors', 'planAnchors', 'stoppedPauses', 'waitingChange'])
            ->orderBy('id')
            ->get();
    }

    /**
     * Doc 20 Phase H1: the ids of customer $contactId's subscriptions that
     * have begun.
     *
     * @return list<int>
     */
    public function idsOfCustomer(Workspace $workspace, int $contactId): array
    {
        return CustomerSubscription::query()
            ->where('workspace_id', $workspace->id)
            ->where('contact_id', $contactId)
            ->where('status', '!=', CustomerSubscription::DRAFT)
            ->pluck('id')->all();
    }

    /** Doc 20 Phase H2a: customer $contactId's subscription $id, one that has begun - none: not theirs. */
    public function findOfCustomer(Workspace $workspace, int $contactId, int $id): ?CustomerSubscription
    {
        return CustomerSubscription::query()
            ->where('workspace_id', $workspace->id)
            ->where('contact_id', $contactId)
            ->where('status', '!=', CustomerSubscription::DRAFT)
            ->with(['plan:id,name', 'contact:id,name', 'anchors', 'planAnchors', 'stoppedPauses', 'pause', 'waitingChange'])
            ->find($id);
    }

    public function findForUsage(Workspace $workspace, int $id, ?array $locationIds): ?CustomerSubscription
    {
        return CustomerSubscription::query()
            ->where('workspace_id', $workspace->id)
            ->when($locationIds !== null, fn (Builder $query) => $query->whereIn('location_id', $locationIds))
            ->with(['lines.usageMetric:id,code,name,unit', 'addons.usageMetric:id,code,name,unit', 'pauses', 'anchors', 'planAnchors'])
            ->find($id);
    }

    /** Doc 20 Phase F3: the business's subscription numbered $number at $locationIds (null: every one) - its id and number - for an import of usage. */
    public function numberedFor(Workspace $workspace, string $number, ?array $locationIds): ?CustomerSubscription
    {
        return CustomerSubscription::query()
            ->where('workspace_id', $workspace->id)
            ->when($locationIds !== null, fn (Builder $query) => $query->whereIn('location_id', $locationIds))
            ->where('number', $number)
            ->first(['id', 'number']);
    }

    /** Made for the business, so its workspace is never read from $data. */
    public function create(Workspace $workspace, array $data): CustomerSubscription
    {
        $subscription               = new CustomerSubscription($data);
        $subscription->workspace_id = $workspace->id;
        $subscription->save();

        return $subscription;
    }

    public function update(CustomerSubscription $subscription, array $data): CustomerSubscription
    {
        $subscription->update($data);

        return $subscription;
    }

    /**
     * Its lines and add-ons as given, in place of the ones it had: a draft's
     * are made again from its plan version each time it is saved.
     *
     * @param  list<array<string, mixed>>  $lines
     */
    public function replaceLines(CustomerSubscription $subscription, array $lines): void
    {
        $subscription->allLines()->delete();

        foreach ($lines as $line) {
            $subscription->allLines()->create(Arr::except($line, 'id'));
        }

        $subscription->unsetRelation('lines')->unsetRelation('addons')->unsetRelation('allLines');
    }

    /** Phase D2b: an active subscription's line changed in place - its id kept, as its invoices' lines name it. */
    public function updateLine(CustomerSubscriptionLine $line, array $data): CustomerSubscriptionLine
    {
        $line->update($data);

        return $line;
    }

    /** Phase D2b: an add-on it takes from now on. */
    public function addLine(CustomerSubscription $subscription, array $data): CustomerSubscriptionLine
    {
        return $subscription->allLines()->create(Arr::except($data, 'id'));
    }

    /** Phase D2b: an add-on it no longer takes - its invoices' lines keep what they billed. */
    public function removeLine(CustomerSubscriptionLine $line): void
    {
        $line->delete();
    }

    /** Phase D2b: done with its lines changed - read afresh when next asked for. */
    public function forgetLines(CustomerSubscription $subscription): void
    {
        $subscription->unsetRelation('lines')->unsetRelation('addons')->unsetRelation('allLines');
    }

    /** Phase E3a: moved to another plan - its plan read afresh when next asked for. */
    public function forgetPlan(CustomerSubscription $subscription): void
    {
        $subscription->unsetRelation('plan');
    }

    public function delete(CustomerSubscription $subscription): void
    {
        $subscription->delete();
    }

    /**
     * The plans a new subscription may take - the active ones, by name - and
     * $keep, the one a draft has, whatever its status now.
     */
    public function plansFor(Workspace $workspace, ?int $keep = null): Collection
    {
        return CustomerPlan::query()
            ->where('workspace_id', $workspace->id)
            ->where(fn (Builder $query) => $query->where('status', CustomerPlan::ACTIVE)->when($keep, fn (Builder $query, int $id) => $query->orWhere('id', $id)))
            ->orderBy('name')
            ->orderBy('id')
            ->get(['id', 'code', 'name', 'status', 'currency', 'interval_count', 'interval_unit', 'timing', 'version', 'payment_terms', 'trial_days']);
    }

    /**
     * Phase E3a: the plans $subscription may move to - active, in its
     * currency - its own aside, by name. Phase E3b: billed at any interval
     * and timing, each saying how.
     */
    public function plansToChangeTo(Workspace $workspace, CustomerSubscription $subscription): Collection
    {
        return CustomerPlan::query()
            ->where('workspace_id', $workspace->id)
            ->where('status', CustomerPlan::ACTIVE)
            ->where('id', '!=', $subscription->customer_plan_id)
            ->where('currency', $subscription->currency)
            ->orderBy('name')
            ->orderBy('id')
            ->get(['id', 'code', 'name', 'version', 'interval_count', 'interval_unit', 'timing']);
    }

    /**
     * Phase E4a: $plan's subscriptions on an earlier version than its own,
     * at $locationIds - active, in their trial, paused or to be cancelled -
     * with what a price change reads: their lines, waiting change, pauses
     * and re-anchorings. $ids: those alone.
     *
     * @return Collection<int, CustomerSubscription>
     */
    public function onEarlierVersions(Workspace $workspace, CustomerPlan $plan, ?array $locationIds, ?array $ids = null): Collection
    {
        return CustomerSubscription::query()
            ->where('workspace_id', $workspace->id)
            ->where('customer_plan_id', $plan->id)
            ->when($ids === null, fn (Builder $query) => $query->where('plan_version', '<', (int) $plan->version))
            ->when($ids !== null, fn (Builder $query) => $query->whereIn('id', $ids))
            ->whereIn('status', [CustomerSubscription::ACTIVE, CustomerSubscription::TRIALING, CustomerSubscription::PAUSED, CustomerSubscription::CANCELLATION_SCHEDULED])
            ->when($locationIds !== null, fn (Builder $query) => $query->whereIn('location_id', $locationIds))
            ->with(['contact:id,name,email', 'lines.item:id,name,unit', 'addons.item:id,name,unit', 'waitingChange', 'stoppedPauses', 'pause', 'anchors', 'planAnchors'])
            ->orderBy('number')
            ->get();
    }

    /** Phase E3b: its billing just begun again by a plan change - its re-anchorings read again, inside the transaction holding it. */
    public function loadPlanAnchors(CustomerSubscription $subscription): CustomerSubscription
    {
        return $subscription->load('planAnchors');
    }

    public function planFor(Workspace $workspace, int $id): ?CustomerPlan
    {
        return CustomerPlan::query()->where('workspace_id', $workspace->id)->find($id);
    }

    /** Doc 20 Phase I2b: the subscriptions made from sales document $documentId, at $locationIds (null: every one), the first first. */
    public function madeFrom(Workspace $workspace, int $documentId, ?array $locationIds): Collection
    {
        return CustomerSubscription::query()->where('workspace_id', $workspace->id)->where('source_document_id', $documentId)
            ->when($locationIds !== null, fn (Builder $query) => $query->whereIn('location_id', $locationIds))
            ->orderBy('id')
            ->get(['id', 'number']);
    }

    /** Doc 20 Phase I4b: the subscriptions bought in online order $order, the first first - what its pages show of each. */
    public function ofOrder(EcommerceOrder $order): Collection
    {
        return CustomerSubscription::query()->where('workspace_id', $order->workspace_id)->where('ecommerce_order_id', $order->id)
            ->orderBy('id')
            ->get(['id', 'number', 'status', 'dunning', 'customer_plan_id', 'location_id', 'timing', 'next_invoice_date', 'cancels_on']);
    }

    public function contactFor(Workspace $workspace, int $id): ?Contact
    {
        return Contact::query()->where('workspace_id', $workspace->id)->find($id, ['id', 'name', 'role', 'is_active', 'merged_into_id', 'customer_payment_terms']);
    }

    public function locationFor(Workspace $workspace, int $id): ?Location
    {
        return Location::query()->where('workspace_id', $workspace->id)->find($id, ['id', 'name', 'is_active']);
    }

    /** The items among $ids, by id, with whether each is active - (Phase E3a) and their unit, as a plan change's lines name them. */
    public function itemsFor(Workspace $workspace, array $ids): Collection
    {
        return Item::query()->where('workspace_id', $workspace->id)->whereIn('id', $ids)->get(['id', 'name', 'unit', 'is_active'])->keyBy('id');
    }

    /** Phase D2b: the items among $ids, by id, as an invoice line takes them - their unit and sales tax. */
    public function billedItemsFor(Workspace $workspace, array $ids): Collection
    {
        return Item::query()->where('workspace_id', $workspace->id)->whereIn('id', $ids)->get(['id', 'name', 'unit', 'sales_tax_id'])->keyBy('id');
    }

    /** The usage metrics among $ids, by id, with whether each is active. */
    public function metricsFor(Workspace $workspace, array $ids): Collection
    {
        return CustomerUsageMetric::query()->where('workspace_id', $workspace->id)->whereIn('id', $ids)->get(['id', 'name', 'is_active'])->keyBy('id');
    }

    public function usesItem(Item $item): bool
    {
        return CustomerSubscription::query()->whereHas('allLines', fn (Builder $query) => $query->where('item_id', $item->id))->exists();
    }

    public function usesContact(Contact $contact): bool
    {
        return CustomerSubscription::query()->where('contact_id', $contact->id)->exists();
    }

    /** Doc 20 Phase J4b: whether any subscription - a draft among them - is billed from $location. */
    public function usesLocation(Location $location): bool
    {
        return CustomerSubscription::query()->where('location_id', $location->id)->exists();
    }

    /**
     * Phase C1: the businesses with an active subscription due to be
     * invoiced by $upTo - the latest "today" any business can have, as each
     * keeps its own.
     *
     * @return list<int>
     */
    public function billableWorkspaceIds(string $upTo): array
    {
        return CustomerSubscription::query()
            ->whereIn('status', self::ON_SCHEDULE)
            ->where('next_invoice_date', '<=', $upTo)
            ->distinct()
            ->orderBy('workspace_id')
            ->pluck('workspace_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * $workspace's active subscriptions due to be invoiced by its $today, the
     * longest due first - wherever they are: the schedule sees every location.
     *
     * @return list<int>
     */
    public function dueIn(Workspace $workspace, string $today): array
    {
        return CustomerSubscription::query()
            ->where('workspace_id', $workspace->id)
            ->whereIn('status', self::ON_SCHEDULE)
            ->where('next_invoice_date', '<=', $today)
            ->orderBy('next_invoice_date')
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Its subscription $id, held until the transaction ends - so the schedule
     * and someone invoicing it by hand never bill it at once - with what its
     * invoices are made from: its customer, location, lines and their items.
     */
    public function lockForBilling(Workspace $workspace, int $id): ?CustomerSubscription
    {
        return CustomerSubscription::query()
            ->where('workspace_id', $workspace->id)
            ->lockForUpdate()
            // Phase E2a: its pauses whose billing was stopped - a period beginning inside one is not billed; (E2b) its re-anchorings.
            // Phase E4a: its waiting change, as a price change reads it.
            ->with(['contact', 'location:id,name,is_active', 'lines.item:id,name,unit,sales_tax_id', 'addons.item:id,name,unit,sales_tax_id', 'stoppedPauses', 'pause', 'anchors', 'planAnchors', 'waitingChange'])
            ->find($id);
    }

    /**
     * Phase E2a: the businesses with a paused subscription to resume by
     * $upTo - the latest "today" any business can have.
     *
     * @return list<int>
     */
    public function resumeWorkspaceIds(string $upTo): array
    {
        return CustomerSubscription::query()
            ->where('status', CustomerSubscription::PAUSED)
            ->whereHas('pause', fn (Builder $query) => $query->where('resumes_on', '<=', $upTo))
            ->distinct()
            ->orderBy('workspace_id')
            ->pluck('workspace_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** @return list<int> Phase E2a: $workspace's paused subscriptions to resume by its $today, the longest due first */
    public function resumesDue(Workspace $workspace, string $today): array
    {
        return CustomerSubscription::query()
            ->where('workspace_id', $workspace->id)
            ->where('status', CustomerSubscription::PAUSED)
            ->whereHas('pause', fn (Builder $query) => $query->where('resumes_on', '<=', $today))
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** Phase E2a: its pause kept, as it is paused. */
    public function createPause(CustomerSubscription $subscription, array $data): CustomerSubscriptionPause
    {
        $pause               = new CustomerSubscriptionPause(['customer_subscription_id' => $subscription->id, ...$data]);
        $pause->workspace_id = $subscription->workspace_id;
        $pause->save();

        return $pause;
    }

    public function updatePause(CustomerSubscriptionPause $pause, array $data): CustomerSubscriptionPause
    {
        $pause->update($data);

        return $pause;
    }

    /**
     * Phase F1: its subscription $id, held until the transaction ends - so
     * its usage is numbered one at a time - with what usage is recorded
     * against: its lines and add-ons with their metrics, its pauses, and (its
     * term's end, once expired) its re-anchorings.
     */
    public function lockForUsage(Workspace $workspace, int $id): ?CustomerSubscription
    {
        return CustomerSubscription::query()
            ->where('workspace_id', $workspace->id)
            ->lockForUpdate()
            ->with(['lines.usageMetric:id,code,name,unit', 'addons.usageMetric:id,code,name,unit', 'pauses', 'anchors', 'planAnchors'])
            ->find($id);
    }

    /** Phase E2a: its pauses read again - one just ended, or (E2b) its billing just re-anchored - inside the transaction holding it. */
    public function loadPauses(CustomerSubscription $subscription): CustomerSubscription
    {
        return $subscription->load(['stoppedPauses', 'pause', 'anchors', 'planAnchors']);
    }

    /**
     * Phase E2c: its pauses whose charge - the rest of a period begun while
     * it was paused - $period's invoice bills: those it billed before (made
     * again once voided), and, for a billing period, those waiting for its
     * next invoice - claimed by it, inside the transaction making it, so no
     * other invoice bills them again. The earliest first.
     *
     * @return Collection<int, CustomerSubscriptionPause>
     */
    public function claimPauseCharges(CustomerSubscription $subscription, CustomerSubscriptionPeriod $period, bool $waiting): Collection
    {
        if ($waiting) {
            CustomerSubscriptionPause::query()->where('customer_subscription_id', $subscription->id)
                ->whereNotNull('charge_days')->whereNull('charge_period_id')
                ->update(['charge_period_id' => $period->id]);
        }

        return CustomerSubscriptionPause::query()->where('charge_period_id', $period->id)->orderBy('id')->get();
    }

    /**
     * Phase F2: the businesses with an ended subscription whose approved
     * usage is not billed, and whose last usage is not invoiced yet.
     *
     * @return list<int>
     */
    public function lastUsageWorkspaceIds(): array
    {
        return $this->endingWithUsage(CustomerSubscription::query())
            ->distinct()
            ->orderBy('workspace_id')
            ->pluck('workspace_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** @return list<int> Phase F2: $workspace's ended subscriptions whose approved usage is not billed, and whose last usage is not invoiced yet */
    public function endedWithUsageIds(Workspace $workspace): array
    {
        return $this->endingWithUsage(CustomerSubscription::query()->where('workspace_id', $workspace->id))
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Phase E1: the businesses with a subscription whose cancellation day has
     * come by $upTo - the latest "today" any business can have.
     *
     * @return list<int>
     */
    public function cancellationWorkspaceIds(string $upTo): array
    {
        return CustomerSubscription::query()
            ->where('status', CustomerSubscription::CANCELLATION_SCHEDULED)
            ->where('cancels_on', '<=', $upTo)
            ->distinct()
            ->orderBy('workspace_id')
            ->pluck('workspace_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Phase F2: ended, with approved usage no invoice billed - of a day after
     * the last one billed: one an invoice since voided billed waits for it to
     * be invoiced again - and no last usage's row but a failed one.
     */
    private function endingWithUsage(Builder $query): Builder
    {
        return $query
            ->whereIn('status', [CustomerSubscription::CANCELLED, CustomerSubscription::EXPIRED])
            ->whereHas('usageRecords', fn (Builder $query) => $query
                ->where('status', CustomerUsageRecord::APPROVED)
                ->whereNull('billed_period_id')
                ->whereNotExists(fn ($billed) => $billed->selectRaw('1')
                    ->from('customer_subscription_periods as billed')
                    ->whereColumn('billed.customer_subscription_id', 'customer_usage_records.customer_subscription_id')
                    ->whereColumn('billed.usage_until', '>=', 'customer_usage_records.used_on')))
            ->whereDoesntHave('periods', fn (Builder $query) => $query->where('kind', CustomerSubscriptionPeriod::USAGE)->where('status', '!=', CustomerSubscriptionPeriod::FAILED));
    }

    /** @return list<int> Phase E1: $workspace's subscriptions to be cancelled by its $today */
    public function cancellationsDue(Workspace $workspace, string $today): array
    {
        return CustomerSubscription::query()
            ->where('workspace_id', $workspace->id)
            ->where('status', CustomerSubscription::CANCELLATION_SCHEDULED)
            ->where('cancels_on', '<=', $today)
            ->orderBy('cancels_on')
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Phase D2b: its subscription $id with what a change is worked out from -
     * its plan, lines and their items - at $locationIds (null: every one).
     */
    public function forChanging(Workspace $workspace, int $id, ?array $locationIds): ?CustomerSubscription
    {
        return CustomerSubscription::query()
            ->where('workspace_id', $workspace->id)
            ->when($locationIds !== null, fn (Builder $query) => $query->whereIn('location_id', $locationIds))
            // Phase E3a: its plan's code and name, as a plan change names the plan it leaves.
            ->with(['plan:id,workspace_id,code,name', 'lines.item:id,name,unit,sales_tax_id', 'addons.item:id,name,unit,sales_tax_id', 'pause', 'anchors', 'planAnchors'])
            ->find($id);
    }

    /**
     * Phase D1: the businesses with a trial ending by $upTo - or told it
     * ends that far ahead - at most a run's worth of days ahead of any
     * business's today.
     *
     * @return list<int>
     */
    public function trialWorkspaceIds(string $upTo): array
    {
        return CustomerSubscription::query()
            ->where('status', CustomerSubscription::TRIALING)
            ->where('trial_end_date', '<=', $upTo)
            ->distinct()
            ->orderBy('workspace_id')
            ->pluck('workspace_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** @return list<int> $workspace's trials ending after $today and by $by, not yet told so - the soonest first. */
    public function trialNoticesDue(Workspace $workspace, string $today, string $by): array
    {
        return CustomerSubscription::query()
            ->where('workspace_id', $workspace->id)
            ->where('status', CustomerSubscription::TRIALING)
            ->whereNull('trial_notice')
            ->where('trial_end_date', '>', $today)
            ->where('trial_end_date', '<=', $by)
            ->orderBy('trial_end_date')
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** @return list<int> $workspace's trials ended by $today - their end come - the longest ended first. */
    public function trialsEnded(Workspace $workspace, string $today): array
    {
        return CustomerSubscription::query()
            ->where('workspace_id', $workspace->id)
            ->where('status', CustomerSubscription::TRIALING)
            ->where('trial_end_date', '<=', $today)
            ->orderBy('trial_end_date')
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Phase E4b: the businesses with a subscription whose term may end by
     * $upTo - its renewal day not yet worked out, or by then: renewed or
     * expired by the latest "today" any business can have, or its customer
     * reminded that far ahead.
     *
     * @return list<int>
     */
    public function renewalWorkspaceIds(string $upTo): array
    {
        return $this->withTermRunning(CustomerSubscription::query())
            ->where(fn (Builder $query) => $query->whereNull('renews_on')->orWhere('renews_on', '<=', $upTo))
            ->distinct()
            ->orderBy('workspace_id')
            ->pluck('workspace_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** @return list<int> Phase E4b: $workspace's subscriptions whose term may have ended by $today - their renewal day not yet worked out, or come - the soonest first. */
    public function renewalsDue(Workspace $workspace, string $today): array
    {
        return $this->withTermRunning(CustomerSubscription::query()->where('workspace_id', $workspace->id))
            ->where(fn (Builder $query) => $query->whereNull('renews_on')->orWhere('renews_on', '<=', $today))
            ->orderBy('renews_on')
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** @return list<int> Phase E4b: $workspace's subscriptions renewing - or ending - after $today and by $by, their customer not yet reminded this term - the soonest first. */
    public function renewalNoticesDue(Workspace $workspace, string $today, string $by): array
    {
        return $this->withTermRunning(CustomerSubscription::query()->where('workspace_id', $workspace->id))
            ->where('renews_on', '>', $today)
            ->where('renews_on', '<=', $by)
            ->where(fn (Builder $query) => $query->whereNull('renewal_notice_term')->orWhereColumn('renewal_notice_term', '!=', 'term_number'))
            ->orderBy('renews_on')
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** Phase E4b: $query's subscriptions with a term running - active or paused; one whose cancellation is scheduled is not renewed. */
    private function withTermRunning(Builder $query): Builder
    {
        return $query->whereNotNull('term_periods')->whereIn('status', [CustomerSubscription::ACTIVE, CustomerSubscription::PAUSED]);
    }

    /** Phase C2: its subscription $id with its customer, read - not held - to tell which can share an invoice; (E2a) and its pauses that stopped its billing, the one it is in, and (E2b) its re-anchorings. */
    public function billingOf(Workspace $workspace, int $id): ?CustomerSubscription
    {
        return CustomerSubscription::query()->where('workspace_id', $workspace->id)->with(['contact', 'stoppedPauses', 'pause', 'anchors', 'planAnchors'])->find($id);
    }
}
