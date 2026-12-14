<?php

namespace App\Repositories\User;

use App\Enums\SalesDocumentStatus;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionPeriod;
use App\Models\User\SalesDocument;
use App\Models\User\Workspace;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Customer subscriptions' billing periods and the invoices made for them
 * (Doc 20 Phase C1): each one a business's, seen at the locations the user
 * may see - its subscription's.
 */
class CustomerSubscriptionPeriodRepository
{
    /** What a listed period shows of its invoice. */
    private const INVOICE = 'invoice:id,type,number,status,payment_status,currency,location_id,due_date,net_total,grand_total,balance_due';

    /** Phase D2b: a change's own row's change, for its reference "SUB-00001/Change 1". */
    private const CHANGE = 'billedChanges:id,number,billed_period_id';

    /** Phase C2: the periods a combined invoice bills besides - each by its subscription's number and its own. */
    /** Doc 20 Phase G3a: its invoice's payment reported through its link, while it waits. */
    private const REPORT = 'invoice.subscriptionPaymentReport';

    private const SHARING = ['invoice.subscriptionPeriods:id,sales_document_id,customer_subscription_id,kind,sequence', 'invoice.subscriptionPeriods.subscription:id,number'];

    /**
     * The Recurring Invoices page, the latest billing day first: searched by
     * subscription number, customer or invoice number; filtered by how it
     * stands (standing()) and whether it was made late - at $locationIds
     * (null: every one).
     */
    public function paginateFor(Workspace $workspace, array $filters, int $perPage, ?array $locationIds): LengthAwarePaginator
    {
        return CustomerSubscriptionPeriod::query()
            ->where('workspace_id', $workspace->id)
            ->whereHas('subscription', fn (Builder $query) => $query->when($locationIds !== null, fn (Builder $query) => $query->whereIn('location_id', $locationIds)))
            ->with(['subscription:id,number,contact_id', 'subscription.contact:id,name', self::INVOICE, self::REPORT, ...self::SHARING, self::CHANGE, 'maker:id,first_name,last_name'])
            ->when($filters['search'] ?? null, fn (Builder $query, string $search) => $query->where(fn (Builder $query) => $query
                ->whereHas('subscription', fn (Builder $query) => $query->where('number', 'like', "%{$search}%")
                    ->orWhereHas('contact', fn (Builder $query) => $query->where('name', 'like', "%{$search}%")))
                ->orWhereHas('invoice', fn (Builder $query) => $query->where('number', 'like', "%{$search}%"))))
            ->when($filters['status'] ?? null, fn (Builder $query, string $status) => $this->standing($query, $status, $filters['today'] ?? now()->toDateString()))
            ->when($filters['late'] ?? false, fn (Builder $query) => $query->where('late', true))
            ->orderByDesc('bill_on')
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    /** $subscription's own, the latest first. */
    public function paginateOf(CustomerSubscription $subscription, int $perPage): LengthAwarePaginator
    {
        // Phase E4a: the plan each was billed on.
        return $subscription->periods()->with([self::INVOICE, self::REPORT, ...self::SHARING, self::CHANGE, 'maker:id,first_name,last_name', 'plan:id,name'])->paginate($perPage);
    }

    public function findFor(Workspace $workspace, int $id, ?array $locationIds): ?CustomerSubscriptionPeriod
    {
        return CustomerSubscriptionPeriod::query()
            ->where('workspace_id', $workspace->id)
            ->whereHas('subscription', fn (Builder $query) => $query->when($locationIds !== null, fn (Builder $query) => $query->whereIn('location_id', $locationIds)))
            ->find($id);
    }

    /** $subscription's latest period - the one invoiced last, or failed - none before its first: its trial's one-time charges are not one. */
    public function latestOf(CustomerSubscription $subscription): ?CustomerSubscriptionPeriod
    {
        return $subscription->periods()->where('kind', CustomerSubscriptionPeriod::PERIOD)->first();
    }

    /** Phase D2b: whether its first invoice - which bills its one-time lines - has been made: any period of it invoiced, or with nothing to bill - not a change's, nor (E2c) a resume's. */
    public function billedAny(CustomerSubscription $subscription): bool
    {
        return CustomerSubscriptionPeriod::query()
            ->where('customer_subscription_id', $subscription->id)
            ->whereNotIn('kind', [CustomerSubscriptionPeriod::CHANGE, CustomerSubscriptionPeriod::RESUME])
            ->whereIn('status', [CustomerSubscriptionPeriod::INVOICED, CustomerSubscriptionPeriod::NOTHING])
            ->exists();
    }

    /** Its row $id - read again under its subscription's lock. */
    public function findOf(CustomerSubscription $subscription, int $id): ?CustomerSubscriptionPeriod
    {
        return CustomerSubscriptionPeriod::query()->where('customer_subscription_id', $subscription->id)->find($id);
    }

    /** Phase D1: its trial's one-time charges as they are invoiced as it starts - a row of their own, with no number. */
    public function saveSetup(CustomerSubscription $subscription, array $data): CustomerSubscriptionPeriod
    {
        $period = new CustomerSubscriptionPeriod(['customer_subscription_id' => $subscription->id, 'kind' => CustomerSubscriptionPeriod::SETUP, 'sequence' => null]);

        $period->workspace_id = $subscription->workspace_id;
        $period->fill($data)->save();

        return $period;
    }

    public function findBySequence(CustomerSubscription $subscription, int $sequence): ?CustomerSubscriptionPeriod
    {
        return CustomerSubscriptionPeriod::query()->where('customer_subscription_id', $subscription->id)->where('kind', CustomerSubscriptionPeriod::PERIOD)->where('sequence', $sequence)->first();
    }

    /** Phase D2a: its partial days' row, invoiced on their own - none yet. */
    public function partialOf(CustomerSubscription $subscription): ?CustomerSubscriptionPeriod
    {
        return CustomerSubscriptionPeriod::query()->where('customer_subscription_id', $subscription->id)->where('kind', CustomerSubscriptionPeriod::PARTIAL)->first();
    }

    /** Its row for $at (CustomerSubscriptionPeriods::at()): a period by its number, or (Phase D2a) its partial days', or (Phase F2) its last usage's. */
    public function findAt(CustomerSubscription $subscription, array $at): ?CustomerSubscriptionPeriod
    {
        return match ($at['kind']) {
            CustomerSubscriptionPeriod::PARTIAL => $this->partialOf($subscription),
            CustomerSubscriptionPeriod::USAGE   => $this->usageRowOf($subscription),
            default                             => $this->findBySequence($subscription, $at['sequence']),
        };
    }

    /** Phase F2: its last usage's row, billed on an invoice of its own once it ended - none yet. */
    public function usageRowOf(CustomerSubscription $subscription): ?CustomerSubscriptionPeriod
    {
        return CustomerSubscriptionPeriod::query()->where('customer_subscription_id', $subscription->id)->where('kind', CustomerSubscriptionPeriod::USAGE)->first();
    }

    /**
     * Phase F2: its billing periods numbered $sequences, by number - each with
     * the metered lines it was invoiced with.
     *
     * @param  list<int>  $sequences
     * @return \Illuminate\Support\Collection<int, CustomerSubscriptionPeriod>
     */
    public function periodsOf(CustomerSubscription $subscription, array $sequences): \Illuminate\Support\Collection
    {
        return $sequences === [] ? collect() : CustomerSubscriptionPeriod::query()
            ->where('customer_subscription_id', $subscription->id)
            ->where('kind', CustomerSubscriptionPeriod::PERIOD)
            ->whereIn('sequence', $sequences)
            ->get(['id', 'sequence', 'usage_lines'])
            ->keyBy('sequence');
    }

    /** Phase F2: its rows whose invoices bill usage - the days each bills - the earliest first, each with its invoice. */
    public function usageRangesOf(CustomerSubscription $subscription): \Illuminate\Support\Collection
    {
        return CustomerSubscriptionPeriod::query()
            ->where('customer_subscription_id', $subscription->id)
            ->whereNotNull('usage_until')
            ->with('invoice:id,number,status')
            ->orderBy('usage_from')
            ->get(['id', 'customer_subscription_id', 'kind', 'sequence', 'status', 'sales_document_id', 'usage_from', 'usage_until']);
    }

    /** Phase F2: its row whose invoice bills the usage of $day - with its invoice - none: none does. */
    public function usageRangeOn(CustomerSubscription $subscription, string $day): ?CustomerSubscriptionPeriod
    {
        return CustomerSubscriptionPeriod::query()
            ->where('customer_subscription_id', $subscription->id)
            ->where('usage_from', '<=', $day)
            ->where('usage_until', '>=', $day)
            ->with('invoice:id,number,status')
            ->first();
    }

    /** Phase F2: the last day whose usage one of its invoices bills - none: none bills any. */
    public function usageUntilOf(CustomerSubscription $subscription): ?string
    {
        $last = CustomerSubscriptionPeriod::query()->where('customer_subscription_id', $subscription->id)->max('usage_until');

        return $last === null ? null : substr((string) $last, 0, 10);
    }

    /** Its row for $at as $data says - made, or the one it has (a failed one tried again). */
    public function save(CustomerSubscription $subscription, array $at, array $data): CustomerSubscriptionPeriod
    {
        $period = $this->findAt($subscription, $at) ?? new CustomerSubscriptionPeriod(['customer_subscription_id' => $subscription->id, 'kind' => $at['kind'], 'sequence' => $at['sequence']]);

        $period->workspace_id = $subscription->workspace_id;
        $period->fill([...$data, ...$this->billedOn($subscription)])->save();

        return $period;
    }

    /** Phase D2b: a change's charges as they are invoiced at once - a row of their own, with no number. */
    public function saveChange(CustomerSubscription $subscription, array $data, string $kind = CustomerSubscriptionPeriod::CHANGE): CustomerSubscriptionPeriod
    {
        $period = new CustomerSubscriptionPeriod(['customer_subscription_id' => $subscription->id, 'kind' => $kind, 'sequence' => null]);

        $period->workspace_id = $subscription->workspace_id;
        $period->fill([...$data, ...$this->billedOn($subscription)])->save();

        return $period;
    }

    public function update(CustomerSubscriptionPeriod $period, array $data): CustomerSubscriptionPeriod
    {
        $period->update($data);

        return $period;
    }

    /**
     * Phase E2a: its periods kept as not billed - begun while it was paused,
     * its billing stopped - that begin on or after $from, taken back as it
     * is resumed from then. Returns the first one's number, none if none.
     */
    public function dropPausedFrom(CustomerSubscription $subscription, string $from): ?int
    {
        $query = CustomerSubscriptionPeriod::query()
            ->where('customer_subscription_id', $subscription->id)
            ->where('kind', CustomerSubscriptionPeriod::PERIOD)
            ->where('status', CustomerSubscriptionPeriod::PAUSED)
            ->where('starts_on', '>=', $from);
        $first = (clone $query)->min('sequence');

        $query->delete();

        return $first === null ? null : (int) $first;
    }

    /** Phase E2a: how many of its periods beginning from $from to the day before $until are kept as not billed. */
    public function countPaused(CustomerSubscription $subscription, string $from, string $until): int
    {
        return CustomerSubscriptionPeriod::query()
            ->where('customer_subscription_id', $subscription->id)
            ->where('kind', CustomerSubscriptionPeriod::PERIOD)
            ->where('status', CustomerSubscriptionPeriod::PAUSED)
            ->where('starts_on', '>=', $from)
            ->where('starts_on', '<', $until)
            ->count();
    }

    public function loadShown(CustomerSubscriptionPeriod $period): CustomerSubscriptionPeriod
    {
        return $period->load(['subscription:id,number,contact_id', 'subscription.contact:id,name', self::INVOICE, ...self::SHARING, self::CHANGE, 'maker:id,first_name,last_name']);
    }

    /**
     * How it stands: review - its invoice a draft; issued - its invoice
     * issued; void - its invoice voided, or its draft deleted; failed; or
     * nothing - nothing to bill.
     */
    private function standing(Builder $query, string $status, string $today): Builder
    {
        return match ($status) {
            // Doc 20 Phase G1: issued with a balance due - and, overdue, past its due day, as Sales says (SalesDocumentRules::overdue()).
            'unpaid'  => $query->where('status', CustomerSubscriptionPeriod::INVOICED)->whereHas('invoice', fn (Builder $query) => $this->owing($query)),
            'overdue' => $query->where('status', CustomerSubscriptionPeriod::INVOICED)->whereHas('invoice', fn (Builder $query) => $this->owing($query)->where('due_date', '<', $today)),
            // Phase G3a: with a payment reported through its link, waiting - while it has something to pay.
            'reported' => $query->where('status', CustomerSubscriptionPeriod::INVOICED)->whereHas('invoice', fn (Builder $query) => $this->owing($query)->whereHas('subscriptionPaymentReport')),
            'review' => $query->where('status', CustomerSubscriptionPeriod::INVOICED)->whereHas('invoice', fn (Builder $query) => $query->where('status', SalesDocumentStatus::Draft->value)),
            'issued' => $query->where('status', CustomerSubscriptionPeriod::INVOICED)->whereHas('invoice', fn (Builder $query) => $query->whereNotIn('status', [SalesDocumentStatus::Draft->value, SalesDocumentStatus::Void->value])),
            'void'   => $query->where('status', CustomerSubscriptionPeriod::INVOICED)->where(fn (Builder $query) => $query->whereNull('sales_document_id')
                ->orWhereHas('invoice', fn (Builder $query) => $query->where('status', SalesDocumentStatus::Void->value))),
            default  => $query->where('status', $status),
        };
    }

    /** Doc 20 Phase G1: an issued invoice with a balance due. */
    private function owing(Builder $query): Builder
    {
        return $query->where('status', SalesDocumentStatus::Issued->value)->where('balance_due', '>', 0);
    }

    /** Phase E4a: the plan and version it is billed on - its subscription's as it is kept (20.19). */
    private function billedOn(CustomerSubscription $subscription): array
    {
        return ['customer_plan_id' => $subscription->customer_plan_id, 'plan_version' => $subscription->plan_version];
    }

    /**
     * Doc 20 Phase H1: the issued invoices that bill $subscriptionIds - the
     * latest $limit, the latest first - each with the subscriptions it bills.
     *
     * @return Collection<int, SalesDocument>
     */
    public function invoicesOf(array $subscriptionIds, int $limit): Collection
    {
        return $this->issuedOf($subscriptionIds)
            ->with(['subscriptionPeriods:id,sales_document_id,customer_subscription_id', 'subscriptionPeriods.subscription:id,number'])
            ->orderByDesc('document_date')->orderByDesc('id')
            ->limit($limit)
            ->get(self::PORTAL_COLUMNS);
    }

    /** Doc 20 Phase H1: how many issued invoices bill $subscriptionIds. */
    public function countInvoicesOf(array $subscriptionIds): int
    {
        return $this->issuedOf($subscriptionIds)->count();
    }

    /**
     * Doc 20 Phase H1: the issued invoices billing $subscriptionIds that
     * have something to pay.
     *
     * @return Collection<int, SalesDocument>
     */
    public function owingOf(array $subscriptionIds): Collection
    {
        return $this->issuedOf($subscriptionIds)->where('balance_due', '>', 0)->get(self::PORTAL_COLUMNS);
    }

    /** Doc 20 Phase H1: invoice $invoiceId, if it is issued and bills one of $subscriptionIds. */
    public function invoiceOf(array $subscriptionIds, int $invoiceId): ?SalesDocument
    {
        return $this->issuedOf($subscriptionIds)->find($invoiceId);
    }

    /** What the portal reads of an invoice. */
    private const PORTAL_COLUMNS = ['id', 'workspace_id', 'type', 'status', 'number', 'document_date', 'due_date', 'currency', 'grand_total', 'balance_due', 'payment_status'];

    private function issuedOf(array $subscriptionIds): Builder
    {
        return SalesDocument::query()
            ->whereIn('id', CustomerSubscriptionPeriod::query()->whereIn('customer_subscription_id', $subscriptionIds)->whereNotNull('sales_document_id')->select('sales_document_id'))
            ->where('status', SalesDocumentStatus::Issued);
    }
}
