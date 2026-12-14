<?php

namespace App\Repositories\User;

use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionPaymentReport;
use App\Models\User\CustomerSubscriptionPeriod;
use App\Models\User\SalesDocument;
use App\Models\User\Workspace;
use Illuminate\Database\Eloquent\Collection;

/** Payments reported through a subscription invoice's link (Doc 20 Phase G3a). */
class CustomerSubscriptionPaymentReportRepository
{
    /** $invoice's report waiting for the business - one at a time - locked to be handled when $lock. */
    public function waitingFor(SalesDocument $invoice, bool $lock = false): ?CustomerSubscriptionPaymentReport
    {
        return CustomerSubscriptionPaymentReport::query()
            ->where('sales_document_id', $invoice->id)
            ->where('status', CustomerSubscriptionPaymentReport::REPORTED)
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->latest('id')
            ->first();
    }

    /** Another business's report answers like one that does not exist. Locked, with its invoice, to be handled. */
    public function findFor(Workspace $workspace, int $id): ?CustomerSubscriptionPaymentReport
    {
        return CustomerSubscriptionPaymentReport::query()
            ->where('workspace_id', $workspace->id)
            ->lockForUpdate()
            ->with('invoice.contact:id,name,email')
            ->find($id);
    }

    public function create(Workspace $workspace, SalesDocument $invoice, array $data): CustomerSubscriptionPaymentReport
    {
        return CustomerSubscriptionPaymentReport::create([
            ...$data,
            'workspace_id'      => $workspace->id,
            'sales_document_id' => $invoice->id,
            'status'            => CustomerSubscriptionPaymentReport::REPORTED,
            'currency'          => $invoice->currency,
        ]);
    }

    public function update(CustomerSubscriptionPaymentReport $report, array $data): void
    {
        $report->update($data);
    }

    /** Whether $invoice is a subscription's recurring invoice - one of its billing periods is billed on it (Phases C1 and C2). */
    public function billsSubscription(SalesDocument $invoice): bool
    {
        return CustomerSubscriptionPeriod::query()->where('sales_document_id', $invoice->id)->exists();
    }

    /** @return Collection<int, CustomerSubscription> the subscriptions $invoice bills - several, once combined - oldest first, with their plans. */
    public function subscriptionsOf(SalesDocument $invoice): Collection
    {
        return CustomerSubscription::query()
            ->whereIn('id', CustomerSubscriptionPeriod::query()->where('sales_document_id', $invoice->id)->select('customer_subscription_id'))
            ->with('plan:id,name')
            ->orderBy('id')
            ->get();
    }
}
