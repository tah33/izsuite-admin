<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Sales\PayByGiftCardRequest;
use App\Http\Resources\Loyalty\LoyaltyGiftCardPaymentResource;
use App\Services\Api\Loyalty\LoyaltyGiftCardPayments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Doc 21 Phase H2a: gift cards taken as a payment on Sales invoices (section
 * 21.27) - paid under Record Payments while the Loyalty app is on, given
 * back to the card under Reverse Payments.
 */
class SalesGiftCardPaymentController extends Controller
{
    public function __construct(
        protected LoyaltyGiftCardPayments $giftCardPayments,
    ) {}

    public function store(PayByGiftCardRequest $request, int $id): JsonResponse
    {
        try {
            $payment = $this->giftCardPayments->pay($this->currentWorkspace($request), $request->user(), $id, $request->validated());

            return response()->json(['message' => "Paid by gift card {$payment->giftCard?->number}.", 'data' => new LoyaltyGiftCardPaymentResource($payment)], 201);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function giveBack(Request $request, int $id, int $payment): JsonResponse
    {
        try {
            $given = $this->giftCardPayments->giveBack($this->currentWorkspace($request), $request->user(), $id, $payment);

            return response()->json(['message' => "Given back to gift card {$given->giftCard?->number}.", 'data' => new LoyaltyGiftCardPaymentResource($given)]);
        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }
}
