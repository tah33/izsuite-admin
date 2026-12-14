<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Subscriptions\RecordReportedPaymentRequest;
use App\Http\Requests\Api\Subscriptions\RefuseReportedPaymentRequest;
use App\Http\Resources\Subscriptions\CustomerSubscriptionPaymentReportResource;
use App\Services\Api\Subscriptions\CustomerSubscriptionPaymentReports;
use Illuminate\Http\JsonResponse;

/**
 * A payment reported through a subscription invoice's link, answered (Doc 20
 * Phase G3a) under Record Payments: recorded as it reached the business, or
 * marked not received.
 */
class CustomerSubscriptionPaymentReportController extends Controller
{
    public function __construct(
        protected CustomerSubscriptionPaymentReports $reports,
    ) {}

    public function record(RecordReportedPaymentRequest $request, int $id): JsonResponse
    {
        try {
            [$report, $payment] = $this->reports->record($this->currentWorkspace($request), $request->user(), $id, $request->validated());

            return response()->json([
                'message' => "Payment recorded. Receipt {$payment->number}.",
                'data'    => new CustomerSubscriptionPaymentReportResource($report),
            ]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function notReceived(RefuseReportedPaymentRequest $request, int $id): JsonResponse
    {
        try {
            [$report, $told] = $this->reports->notReceived($this->currentWorkspace($request), $request->user(), $id, $request->validated('reason'));
            $customer         = $report->invoice->contact?->name ?? 'The customer';

            return response()->json([
                'message' => 'Marked not received. '.($told ? "{$customer} is e-mailed why, with the link to pay." : "{$customer} could not be e-mailed: tell them yourself."),
                'data'    => new CustomerSubscriptionPaymentReportResource($report),
            ]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
