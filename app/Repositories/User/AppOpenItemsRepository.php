<?php

namespace App\Repositories\User;

use App\Enums\DocumentType;
use App\Enums\ExpenseStatus;
use App\Enums\PurchaseStatus;
use App\Enums\SalesDocumentStatus;
use App\Models\User\CatalogProduct;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionPaymentReport;
use App\Models\User\CustomerUsageRecord;
use App\Models\User\Workspace;
use Illuminate\Support\Facades\DB;

/**
 * What is still open in an app's records (Doc 13 section 8): drafts not yet
 * issued or recorded, and documents not yet paid - which turning the app off
 * would leave without their pages until it is on again - and, for
 * Subscriptions, what it does on its own, which stops meanwhile.
 */
class AppOpenItemsRepository
{
    /** @return list<array{label: string, count: int}> the kinds with any, for $family's records */
    public function for(Workspace $workspace, string $family): array
    {
        $counts = match ($family) {
            'sales'     => [
                'Drafts not yet issued' => $workspace->salesDocuments()->where('status', SalesDocumentStatus::Draft)->count(),
                'Unpaid invoices'       => $workspace->salesDocuments()->where('type', DocumentType::Invoice)->where('status', SalesDocumentStatus::Issued)->where('balance_due', '>', 0)->count(),
            ],
            'purchases' => [
                'Draft purchases'  => $workspace->purchases()->where('status', PurchaseStatus::Draft)->count(),
                'Unpaid purchases' => $workspace->purchases()->where('status', PurchaseStatus::Recorded)->where('balance_due', '>', 0)->count(),
            ],
            'expenses'  => [
                'Draft expenses'  => $workspace->expenses()->where('status', ExpenseStatus::Draft)->count(),
                'Unpaid expenses' => $workspace->expenses()->where('status', ExpenseStatus::Recorded)->where('balance_due', '>', 0)->count(),
            ],
            // Doc 20 Phase J4a: a subscription not yet started, usage to approve, a payment a customer told of.
            'subscriptions' => [
                'Draft subscriptions'        => DB::table('customer_subscriptions')->where('workspace_id', $workspace->id)->where('status', CustomerSubscription::DRAFT)->count(),
                'Usage waiting for approval' => DB::table('customer_usage_records')->where('workspace_id', $workspace->id)->where('status', CustomerUsageRecord::PENDING)->count(),
                'Reported payments to check' => DB::table('customer_subscription_payment_reports')->where('workspace_id', $workspace->id)->where('status', CustomerSubscriptionPaymentReport::REPORTED)->count(),
            ],
            default     => [],
        };

        return array_values(array_map(
            fn (string $label) => ['label' => $label, 'count' => $counts[$label]],
            array_keys(array_filter($counts)),
        ));
    }

    /**
     * What Subscriptions does on its own for $workspace (Doc 20 Phase J4a),
     * stopped while it is off: its running subscriptions - invoiced and
     * reminded, their trials, pauses, changes, renewals and cancellations
     * made on their day - the customers with a portal link, the plans on
     * sale online, and the unpaid invoices it made ($appId's), whose
     * payment links take a payment reported.
     *
     * @return array{running: int, portal: int, online: int, unpaid: int}
     */
    public function subscriptionsAtWork(Workspace $workspace, ?int $appId): array
    {
        $running = [CustomerSubscription::TRIALING, CustomerSubscription::ACTIVE, CustomerSubscription::PAUSED, CustomerSubscription::CANCELLATION_SCHEDULED];

        return [
            'running' => DB::table('customer_subscriptions')->where('workspace_id', $workspace->id)->whereIn('status', $running)->count(),
            'portal'  => DB::table('customer_portal_links')->where('workspace_id', $workspace->id)->whereNull('revoked_at')->distinct()->count('contact_id'),
            'online'  => DB::table('catalog_products')->where('workspace_id', $workspace->id)->where('sales_method', CatalogProduct::SUBSCRIPTION)
                ->where('status', CatalogProduct::PUBLISHED)->count(),
            'unpaid'  => $appId === null ? 0 : DB::table('sales_documents')->where('workspace_id', $workspace->id)->where('source_app_id', $appId)
                ->where('type', DocumentType::Invoice->value)->where('status', SalesDocumentStatus::Issued->value)->where('balance_due', '>', 0)->count(),
        ];
    }
}
