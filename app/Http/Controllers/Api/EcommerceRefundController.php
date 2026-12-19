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
use App\Services\Api\Ecommerce\EcommerceRefundReceipts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * An online order's refund (Doc 19 Phase I2a), under Process Refunds: where
 * one starts - from the order, or one of its received returns - what it
 * would credit as its form is filled in, and the refund made. Phase J2c: a
 * refund's receipt, under View Orders.
 */
class EcommerceRefundController extends Controller
{
    public function __construct(
        protected EcommerceOrderRefunds $refunds,
        protected EcommerceRefundReceipts $receipts,
    ) {}

    /** Phase J2c: refund $refund of order $id's receipt, as a PDF - shown, or downloaded with ?download=1. */
    public function receipt(Request $request, int $id, int $refund): Response
    {
        try {
            [$filename, $pdf] = $this->receipts->pdf($this->currentWorkspace($request), $id, $refund);

            return $this->pdfResponse($filename, $pdf, $request->boolean('download'));

        } catch (\Throwable $e) {
            report($e);
            throw $e;
        }
    }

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

    /** What the page says of $refund: what it credited, and what went back - to the gift cards that paid it (Doc 21 Phase H2f), then in money - or stays as credit - and (Phase I2b) whose access it revoked. */
    private function said(EcommerceRefund $refund, array $revoked): string
    {
        $currency = $refund->currency;
        $numbers  = array_column($refund->gift_cards ?? [], 'number');
        $cards    = bccomp((string) $refund->gift_card_refunded, '0', 2) > 0 ? "{$currency} {$refund->gift_card_refunded} given back to gift card".(count($numbers) > 1 ? 's ' : ' ').implode(', ', $numbers) : '';
        $money    = bccomp((string) $refund->refunded, '0', 2) > 0 ? "{$currency} {$refund->refunded} paid back by {$refund->method_name}" : '';
        $back     = implode(', ', array_filter([$cards, $money])) ?: 'nothing paid back';
        $kept     = bccomp((string) $refund->kept, '0', 2) > 0 ? ", {$currency} {$refund->kept} kept as the customer's credit" : '';
        $access   = $revoked !== [] ? ' Access to '.implode(', ', $revoked).' is revoked.' : '';

        return "Refunded {$currency} {$refund->total}: {$back}{$kept}.{$access} The customer is e-mailed.";
    }
}
