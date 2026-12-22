<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Pos\DeclinePosPaymentRequest;
use App\Http\Resources\Pos\PosOrderPaymentResource;
use App\Services\Api\Pos\PosPendingPayments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Pending POS payments (Doc 18 Phase D2): each confirmed or declined. */
class PosPendingPaymentController extends Controller
{
    public function __construct(
        protected PosPendingPayments $pendingPayments,
    ) {}

    public function confirm(Request $request, int $id): JsonResponse
    {
        try {
            $payment = $this->pendingPayments->confirm($this->currentWorkspace($request), $id);

            return response()->json([
                'message' => "The {$payment->method_name} payment for {$payment->order->number} is confirmed.".match (true) {
                    $payment->completedSale       => ' The sale is completed.',
                    $payment->order->isWaiting() => ' The sale waits for the rest of its payment.',
                    default                       => '',
                },
                'data'    => new PosOrderPaymentResource($payment),
            ]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function decline(DeclinePosPaymentRequest $request, int $id): JsonResponse
    {
        try {
            $payment = $this->pendingPayments->decline($this->currentWorkspace($request), $id, trim($request->validated('reason')));

            return response()->json([
                'message' => "The {$payment->method_name} payment for {$payment->order->number} is declined: ".($payment->order->isWaiting() ? 'take another payment for it, or cancel the sale.' : 'its invoice still owes it.'),
                'data'    => new PosOrderPaymentResource($payment),
            ]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
