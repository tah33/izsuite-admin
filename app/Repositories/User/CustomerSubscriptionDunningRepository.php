<?php

namespace App\Repositories\User;

use App\Enums\DocumentType;
use App\Enums\SalesDocumentStatus;
use App\Models\User\CustomerSubscription;
use App\Models\User\DocumentEmail;
use App\Models\User\SalesDocument;
use App\Models\User\Workspace;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Dunning's queries (Doc 20 Phase G2a, 20.27): the invoices of running
 * subscriptions overdue - issued, past their due day, with a balance, as
 * Sales says (SalesDocumentRules::overdue()) - the reminders they had, and
 * the subscriptions Past Due or to be.
 */
class CustomerSubscriptionDunningRepository
{
    /** Those still chased: an ended subscription's invoices are left to Sales. */
    private const RUNNING = [CustomerSubscription::ACTIVE, CustomerSubscription::PAUSED, CustomerSubscription::CANCELLATION_SCHEDULED];

    /** The businesses with an invoice of a running subscription overdue on $day, or a subscription Past Due. */
    public function workspaceIds(string $day): array
    {
        return $this->overdue(SalesDocument::query(), $day)
            ->whereHas('subscriptionPeriods.subscription', fn (Builder $query) => $query->whereIn('status', self::RUNNING))
            ->distinct()->pluck('workspace_id')
            ->merge(CustomerSubscription::query()->whereNotNull('dunning')->distinct()->pluck('workspace_id'))
            ->unique()->values()->all();
    }

    /** $workspace's invoices of running subscriptions overdue on $day, the longest overdue first. */
    public function overdueInvoices(Workspace $workspace, string $day): Collection
    {
        return $this->overdue(SalesDocument::query()->where('workspace_id', $workspace->id), $day)
            ->whereHas('subscriptionPeriods.subscription', fn (Builder $query) => $query->whereIn('status', self::RUNNING))
            ->orderBy('due_date')->orderBy('id')
            ->get();
    }

    /** Whether $invoice had a payment reminder - by hand, or sent by the schedule - since $since. */
    public function remindedSince(SalesDocument $invoice, CarbonInterface $since): bool
    {
        return DocumentEmail::query()
            ->where('emailable_type', $invoice->getMorphClass())->where('emailable_id', $invoice->id)
            ->where('kind', DocumentEmail::REMINDER)
            ->where('created_at', '>=', $since)
            ->exists();
    }

    /** $workspace's active subscriptions not yet Past Due with an invoice overdue on $day. */
    public function becomingPastDue(Workspace $workspace, string $day): Collection
    {
        return CustomerSubscription::query()
            ->where('workspace_id', $workspace->id)->where('status', CustomerSubscription::ACTIVE)->whereNull('dunning')
            ->whereHas('periods.invoice', fn (Builder $query) => $this->overdue($query, $day))
            ->orderBy('id')
            ->get();
    }

    /** $workspace's subscriptions Past Due - (Phase G2b) or suspended, or ended so. */
    public function pastDue(Workspace $workspace): Collection
    {
        return CustomerSubscription::query()->where('workspace_id', $workspace->id)->whereNotNull('dunning')->orderBy('id')->get();
    }

    /** Phase G2b: $workspace's subscriptions its rules act on - Past Due, active or paused (suspended, or by hand); one to be cancelled ends on its day. */
    public function dunned(Workspace $workspace): Collection
    {
        return CustomerSubscription::query()->where('workspace_id', $workspace->id)
            ->whereIn('status', [CustomerSubscription::ACTIVE, CustomerSubscription::PAUSED])->whereNotNull('dunning')
            ->orderBy('id')
            ->get();
    }

    /** The subscriptions Past Due that $invoice bills - a combined invoice, several. */
    public function pastDueBilledOn(SalesDocument $invoice): Collection
    {
        return CustomerSubscription::query()
            ->where('workspace_id', $invoice->workspace_id)->whereNotNull('dunning')
            ->whereHas('periods', fn (Builder $query) => $query->where('sales_document_id', $invoice->id))
            ->orderBy('id')
            ->get();
    }

    /** $subscription's invoice overdue longest on $day - none when none is. */
    public function oldestOverdueOf(CustomerSubscription $subscription, string $day): ?SalesDocument
    {
        return $this->overdue(SalesDocument::query()->where('workspace_id', $subscription->workspace_id), $day)
            ->whereHas('subscriptionPeriods', fn (Builder $query) => $query->where('customer_subscription_id', $subscription->id))
            ->orderBy('due_date')->orderBy('id')
            ->first(['id', 'number', 'due_date', 'currency', 'balance_due']);
    }

    /** Issued invoices past their due day on $day with a balance. */
    private function overdue(Builder $query, string $day): Builder
    {
        return $query->where('type', DocumentType::Invoice->value)
            ->where('status', SalesDocumentStatus::Issued->value)
            ->where('balance_due', '>', 0)
            ->whereNotNull('due_date')->where('due_date', '<', $day);
    }
}
