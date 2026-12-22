<?php

namespace App\Repositories\User;

use App\Models\User\AccountTransfer;
use App\Models\User\CrmLead;
use App\Models\User\CrmOpportunity;
use App\Models\User\CustomerAdvance;
use App\Models\User\Expense;
use App\Models\User\ExpensePayment;
use App\Models\User\FeedbackAnswer;
use App\Models\User\FeedbackRequest;
use App\Models\User\MarketingCampaign;
use App\Models\User\PaymentAccount;
use App\Models\User\Purchase;
use App\Models\User\SalesAllocation;
use App\Models\User\SalesDelivery;
use App\Models\User\SalesDocument;
use App\Models\User\SalesPayment;
use App\Models\User\SalesReturn;
use App\Models\User\SupplierPayment;
use App\Models\User\Workspace;
use App\Support\RouteRecords;

/**
 * Where a business's records are (Doc 12 section 21), by the kinds of
 * RouteRecords: what LocationAccess checks a member's locations against.
 */
class RecordLocationRepository
{
    private const MODELS = [
        RouteRecords::SALES_DOCUMENT   => SalesDocument::class,
        RouteRecords::SALES_PAYMENT    => SalesPayment::class,
        RouteRecords::PURCHASE         => Purchase::class,
        RouteRecords::SUPPLIER_PAYMENT => SupplierPayment::class,
        RouteRecords::EXPENSE          => Expense::class,
        RouteRecords::EXPENSE_PAYMENT  => ExpensePayment::class,
        RouteRecords::PAYMENT_ACCOUNT  => PaymentAccount::class,
        RouteRecords::CRM_LEAD         => CrmLead::class,
        RouteRecords::CRM_OPPORTUNITY  => CrmOpportunity::class,
        RouteRecords::SALES_DELIVERY   => SalesDelivery::class,
        RouteRecords::SALES_RETURN     => SalesReturn::class,
        RouteRecords::CUSTOMER_ADVANCE => CustomerAdvance::class,
        RouteRecords::MARKETING_CAMPAIGN => MarketingCampaign::class,
        RouteRecords::FEEDBACK_ANSWER    => FeedbackAnswer::class,
        RouteRecords::FEEDBACK_REQUEST   => FeedbackRequest::class,
    ];

    /**
     * The location record $id of $kind is at - for a transfer, its two
     * accounts'; for credit applied to an invoice, the invoice's - with null
     * for none; null when the business has no such record.
     *
     * @return list<int|null>|null
     */
    public function locationsOf(Workspace $workspace, string $kind, int $id): ?array
    {
        if ($kind === RouteRecords::SALES_ALLOCATION) {
            $allocation = SalesAllocation::query()
                ->where('workspace_id', $workspace->id)
                ->with('invoice:id,location_id')
                ->find($id, ['id', 'invoice_id']);

            return $allocation ? [$allocation->invoice?->location_id] : null;
        }

        if ($kind === RouteRecords::ACCOUNT_TRANSFER) {
            $transfer = AccountTransfer::query()
                ->where('workspace_id', $workspace->id)
                ->with(['fromAccount:id,location_id', 'toAccount:id,location_id'])
                ->find($id, ['id', 'from_account_id', 'to_account_id']);

            return $transfer ? [$transfer->fromAccount?->location_id, $transfer->toAccount?->location_id] : null;
        }

        $record = (self::MODELS[$kind])::query()->where('workspace_id', $workspace->id)->find($id, ['id', 'location_id']);

        return $record ? [$record->location_id] : null;
    }
}
