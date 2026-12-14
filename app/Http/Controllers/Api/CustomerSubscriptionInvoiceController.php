<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Subscriptions\ListRecurringInvoicesRequest;
use App\Http\Resources\Subscriptions\CustomerSubscriptionPeriodResource;
use App\Models\User\CustomerSubscriptionPeriod;
use App\Services\Api\Subscriptions\CustomerSubscriptionBilling;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Recurring invoices (Doc 20 Phase C1): the Recurring Invoices page, a
 * subscription's own, its next period invoiced now, and a period invoiced
 * again once its draft was deleted or its invoice voided - the last two
 * under Generate Invoices.
 */
class CustomerSubscriptionInvoiceController extends Controller
{
    public function __construct(
        protected CustomerSubscriptionBilling $billing,
    ) {}

    public function index(ListRecurringInvoicesRequest $request): JsonResponse
    {
        try {
            $workspace = $this->currentWorkspace($request);
            $periods   = $this->billing->list($workspace, $request->validated(), requested_per_page());
            $today     = $this->billing->today($workspace);

            return response()->json([
                'data'       => collect($periods->items())->map(fn (CustomerSubscriptionPeriod $period) => new CustomerSubscriptionPeriodResource($period, $today)),
                'pagination' => slim_pagination($periods),
            ]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function forSubscription(Request $request, int $id): JsonResponse
    {
        try {
            $workspace = $this->currentWorkspace($request);
            $periods   = $this->billing->periodsOf($workspace, $id, requested_per_page());
            $today     = $this->billing->today($workspace);

            return response()->json([
                'data'       => collect($periods->items())->map(fn (CustomerSubscriptionPeriod $period) => new CustomerSubscriptionPeriodResource($period, $today)),
                'pagination' => slim_pagination($periods),
            ]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function invoiceNow(Request $request, int $id): JsonResponse
    {
        try {
            $period = $this->billing->invoiceNow($this->currentWorkspace($request), $request->user(), $id);

            return response()->json(['message' => $this->madeMessage($period), 'data' => new CustomerSubscriptionPeriodResource($period)], 201);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function invoiceAgain(Request $request, int $id): JsonResponse
    {
        try {
            $period = $this->billing->invoiceAgain($this->currentWorkspace($request), $request->user(), $id);

            return response()->json(['message' => $this->madeMessage($period), 'data' => new CustomerSubscriptionPeriodResource($period)], 201);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    /** "Invoice INV-00012 issued and e-mailed for SUB-00001/2.", as its period went out. */
    private function madeMessage(CustomerSubscriptionPeriod $period): string
    {
        $reference = "{$period->subscription->number}/".($period->sequence + 1);

        return match (true) {
            $period->invoice === null                                         => "Nothing to bill for {$reference}.",
            $period->sent_as === CustomerSubscriptionPeriod::SENT_DRAFT        => "Draft invoice made for {$reference}, for review.",
            $period->sent_as === CustomerSubscriptionPeriod::SENT_EMAILED      => "Invoice {$period->invoice->number} issued and e-mailed for {$reference}.",
            default                                                           => "Invoice {$period->invoice->number} issued for {$reference}.",
        };
    }
}
