<?php

namespace App\Services\Api\Pos;

use App\Enums\SalesDocumentStatus;
use App\Models\User\PosOrder;
use App\Models\User\PosOrderPayment;
use App\Models\User\PosPaymentMethod;
use App\Models\User\PosSession;
use App\Models\User\SalesDocument;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\Shared\RowLockRepository;
use App\Repositories\User\PosOrderRepository;
use App\Repositories\User\PosReturnRepository;
use App\Repositories\User\SalesDocumentRepository;
use App\Services\Api\Loyalty\LoyaltyCouponSales;
use App\Services\Api\Loyalty\LoyaltyPointSales;
use App\Services\Api\Loyalty\LoyaltyReferralSales;
use App\Services\Api\Sales\RefusesConflicts;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\WorkspaceAccess;
use Illuminate\Support\Facades\DB;

/**
 * A sale waiting for its payment cancelled (Doc 18 section 18.10), with why,
 * by whoever may confirm pending payments. It was no sale, and leaves
 * nothing behind but its number (section 18.20):
 *
 * - what was taken for it is given back: cash from the drawer of the session
 *   that took it - or, that one closed, of the user's own open one - and what
 *   waited to be confirmed is declined. None of it was in an account;
 * - the credit, the exchange's and the gift cards' value it took go back to
 *   where they came from, its coupon is a use no more, its points return to
 *   their member and the referral it carried is ruled out;
 * - its invoice is void, and the order cancelled.
 */
class PosSaleCancellation
{
    use RefusesConflicts;

    public function __construct(
        protected PosOrderAccess $orderAccess,
        protected PosOrderRepository $orders,
        protected PosReturnRepository $returns,
        protected SalesDocumentRepository $salesDocuments,
        protected RowLockRepository $rows,
        protected PosCounter $counter,
        protected PosCustomerCredit $credit,
        protected PosGiftCards $giftCards,
        protected LoyaltyCouponSales $couponSales,
        protected LoyaltyPointSales $pointSales,
        protected LoyaltyReferralSales $referralSales,
        protected WorkspaceAccess $access,
    ) {}

    public function cancel(Workspace $workspace, int $id, string $reason): PosOrder
    {
        $order = $this->orderAccess->find($workspace, $id);
        $user  = $this->access->user();

        DB::transaction(function () use ($workspace, $user, $order, $reason): void {
            $locked = $this->orders->withPayments($this->orders->lock($order));

            if (! $locked->isWaiting()) {
                $this->refuse($locked->status === PosOrder::CANCELLED ? "{$order->number} is cancelled already." : "{$order->number} is completed: it is returned, not cancelled.");
            }

            foreach ($locked->payments as $payment) {
                $this->giveBack($workspace, $user, $locked, $payment);
            }

            $this->release($workspace, $user, $locked, $this->rows->lock($locked->invoice), $reason);
            $this->orders->update($locked, ['status' => PosOrder::CANCELLED, 'cancelled_at' => now(), 'cancelled_by' => $user->id, 'cancel_reason' => $reason]);
        });

        $order = $this->orders->loadShown($this->orderAccess->find($workspace, $id));

        ActivityLogService::record('updated', "Cancelled {$order->number}, waiting for its payment: {$reason}", $order->invoice, ['source' => 'api', 'status' => PosOrder::CANCELLED]);

        return $order;
    }

    /** $payment of the sale: declined where it waits still, given back where it was taken. */
    private function giveBack(Workspace $workspace, User $user, PosOrder $order, PosOrderPayment $payment): void
    {
        $closed = ['closed_by' => $user->id, 'closed_at' => now()];

        if ($payment->isPending()) {
            $this->orders->updatePayment($payment, ['status' => PosOrderPayment::DECLINED, 'decline_reason' => 'Its sale was cancelled', ...$closed]);
        } elseif ($payment->status === PosOrderPayment::COMPLETED) {
            $this->orders->updatePayment($payment, [
                'status'              => PosOrderPayment::RETURNED,
                'returned_session_id' => $payment->method_type === PosPaymentMethod::CASH ? $this->drawer($workspace, $order, $payment) : null,
                ...$closed,
            ]);
        }
    }

    /** The session whose drawer gives $payment's cash back: the one that took it, while it is open - else the user's own. */
    private function drawer(Workspace $workspace, PosOrder $order, PosOrderPayment $payment): int
    {
        if ($payment->session?->status === PosSession::OPEN) {
            return $payment->session->id;
        }

        $mine = $this->counter->session($workspace);

        if ($mine?->currency !== $order->currency) {
            $this->refuse("{$order->number}'s cash, {$order->currency} {$payment->amount}, was counted as its session closed: open a session of your own in {$order->currency} to give it back from.");
        }

        return $mine->id;
    }

    /** All that the sale held given back, and its invoice void. */
    private function release(Workspace $workspace, User $user, PosOrder $order, SalesDocument $invoice, string $reason): void
    {
        $why = "Sale {$order->number} was cancelled";

        $this->credit->release($user, $invoice, $why);

        if (bccomp((string) $order->gift_card_amount, '0', 2) > 0) {
            $this->giftCards->restore($workspace, $user, $invoice, (string) $order->gift_card_amount, $this->counter->today($workspace), $why);
        }

        // An exchange's return is there again for another sale.
        if ($order->exchangeReturn) {
            $this->returns->update($order->exchangeReturn, ['exchange_order_id' => null]);
        }

        $this->salesDocuments->update($invoice, [
            'status'         => SalesDocumentStatus::Void,
            'payment_status' => SalesDocument::PAYMENT_NOT_APPLICABLE,
            'balance_due'    => '0',
            'status_reason'  => mb_substr("{$why}: {$reason}", 0, 500),
            'updated_by'     => $user->id,
        ]);

        $this->couponSales->release($invoice);
        $this->pointSales->follow($invoice);
        $this->referralSales->follow($invoice);
    }
}
