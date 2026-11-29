<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Ecommerce\QuoteEcommerceRefundRequest;
use App\Http\Requests\Api\Ecommerce\RefundEcommerceOrderRequest;
use App\Http\Requests\Api\Ecommerce\ReviewEcommerceRefundRequest;
use App\Http\Resources\Ecommerce\EcommerceOrderResource;
use App\Http\Resources\Ecommerce\EcommerceRefundQuoteResource;
use App\Http\Resources\Ecommerce\EcommerceRefundReviewResource;
use App\Models\User\EcommerceRefund;
use App\Services\Api\Ecommerce\EcommerceOrderRefunds;
use Illuminate\Http\JsonResponse;

/**
 * An online order's refund (Doc 19 Phase I2a), under Process Refunds: where
 * one starts - from the order, or one of its received returns - what it
 * would credit as its form is filled in, and the refund made.
 */
class EcommerceRefundController extends Controller
{
    public function __construct(
        protected EcommerceOrderRefunds $refunds,
    ) {}

    public function show(ReviewEcommerceRefundRequest $request, int $id): JsonResponse
    {
        try {
            $returnId = $request->validated('return_id');
            $review   = $this->refunds->review($this->currentWorkspace($request), $id, $returnId === null ? null : (int) $returnId);

            return response()->json(['data' => new EcommerceRefundReviewResource($review)]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function quote(QuoteEcommerceRefundRequest $request, int $id): JsonResponse
    {
        try {
            $quote = $this->refunds->quote($this->currentWorkspace($request), $id, $request->validated('lines'));

            return response()->json(['data' => new EcommerceRefundQuoteResource($quote)]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    public function store(RefundEcommerceOrderRequest $request, int $id): JsonResponse
    {
        try {
            ['order' => $order, 'refund' => $refund, 'revoked' => $revoked] = $this->refunds->refund($this->currentWorkspace($request), $request->user(), $id, $request->validated());

            return response()->json(['message' => $this->said($refund, $revoked), 'data' => new EcommerceOrderResource($order)]);

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

    /** What the page says of $refund: what it credited, and what went back - or stays as credit - and (Phase I2b) whose access it revoked. */
    private function said(EcommerceRefund $refund, array $revoked): string
    {
        $currency = $refund->currency;
        $back     = bccomp((string) $refund->refunded, '0', 2) > 0 ? "{$currency} {$refund->refunded} paid back by {$refund->method_name}" : 'nothing paid back';
        $kept     = bccomp((string) $refund->kept, '0', 2) > 0 ? ", {$currency} {$refund->kept} kept as the customer's credit" : '';
        $access   = $revoked !== [] ? ' Access to '.implode(', ', $revoked).' is revoked.' : '';

        return "Refunded {$currency} {$refund->total}: {$back}{$kept}.{$access} The customer is e-mailed.";
    }
}
