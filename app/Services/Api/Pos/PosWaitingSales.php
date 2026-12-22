<?php

namespace App\Services\Api\Pos;

use App\Models\User\PosOrder;
use App\Models\User\PosOrderPayment;
use App\Models\User\PosRegister;
use App\Models\User\PosSession;
use App\Models\User\Workspace;
use App\Repositories\User\PosOrderRepository;
use App\Repositories\User\PosSessionRepository;
use App\Repositories\User\PosSettingRepository;
use App\Services\Api\Sales\RefusesConflicts;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\WorkspaceAccess;
use App\Support\Decimal;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Sales waiting for their payment (Doc 18 sections 18.10 and 18.16): those of
 * a session, for whoever sells or confirms payments at its location - and
 * another payment taken for one a payment of which was declined: in the
 * user's own open session, at the sale's location and in its currency, by
 * the register's methods, together exactly what is left to pay. One that
 * needs no confirming completes the sale at once.
 */
class PosWaitingSales
{
    use RefusesConflicts;

    public function __construct(
        protected PosOrderRepository $orders,
        protected PosSessionRepository $sessions,
        protected PosSettingRepository $settings,
        protected PosOrderAccess $orderAccess,
        protected PosCounter $counter,
        protected PosPricing $pricing,
        protected PosTender $tender,
        protected PosSale $sale,
        protected PosSaleCompletion $completion,
        protected WorkspaceAccess $access,
    ) {}

    /** The session's sales waiting for their payment, the first taken first. */
    public function of(Workspace $workspace, int $sessionId): Collection
    {
        $session = $this->sessions->findFor($workspace, $sessionId, $this->access->locations()) ?? abort(404, 'There is no such session.');

        return $this->orders->waitingIn($session);
    }

    /** $rows are validated (see TakePosPaymentRequest): each a method, its amount, what was handed over and its reference. The sale. */
    public function take(Workspace $workspace, int $id, array $rows): PosOrder
    {
        $session  = $this->counter->selling($workspace);
        $register = $session->register;
        $order    = $this->orderAccess->find($workspace, $id);
        $methods  = $this->counter->methods($workspace, $register);

        if ($register->location_id !== $order->location_id || $register->currency !== $order->currency) {
            $this->refuse("{$order->number}'s payment is taken where it was sold: at a register of its location, in {$order->currency}.");
        }

        $payments = DB::transaction(function () use ($workspace, $session, $register, $order, $methods, $rows): array {
            if ($this->sessions->lock($session)->status !== PosSession::OPEN) {
                $this->refuse("Session {$session->number} is closed: open a session of your own to take payments.");
            }

            $locked = $this->orders->withPayments($this->orders->lock($order));
            $left   = $this->leftOf($locked);

            $payments = $this->tender->checked($methods, $register, array_values($rows), $left);
            $this->refuseUnroundedCash($workspace, $register, $payments, $left);

            foreach ($payments as $payment) {
                $this->sale->keep($locked, $session, $payment);
            }

            $standing = $this->orders->withPayments($locked)->payments->where('status', '!=', PosOrderPayment::DECLINED);

            $this->orders->update($locked, ['tendered' => Decimal::sum($standing->pluck('tendered')), 'change_given' => Decimal::sum($standing->pluck('change_given'))]);
            $this->completion->completeIfPaid($workspace, $this->access->user(), $locked);

            return $payments;
        });

        $order = $this->orders->loadShown($this->orderAccess->find($workspace, $id));

        ActivityLogService::record('updated', "Took {$this->tender->named($payments)} for {$order->number}".($order->isWaiting() ? '' : ': the sale is completed'), $order->invoice, ['source' => 'api']);

        return $order;
    }

    /** What $order still takes a payment for - refused when it waits for none. */
    private function leftOf(PosOrder $order): string
    {
        if (! $order->isWaiting()) {
            $this->refuse($order->status === PosOrder::CANCELLED ? "{$order->number} was cancelled." : "{$order->number} is completed: it takes no more payments here.");
        }

        $left = $order->toPay();

        if (bccomp($left, '0', 2) <= 0) {
            $this->refuse("{$order->number} has nothing left to pay: it waits for its payment to be confirmed.");
        }

        return $left;
    }

    /** Cash rounds to Settings' step as a sale is made: one priced without it takes cash only for what is a multiple of the step. */
    private function refuseUnroundedCash(Workspace $workspace, PosRegister $register, array $payments, string $left): void
    {
        $step = $this->settings->forWorkspace($workspace)->cash_rounding;
        $cash = collect($payments)->contains(fn (array $payment) => (bool) $payment['method']->gives_change);

        if ($cash && $step !== null && ! Decimal::isZero($this->pricing->rounding($left, (string) $step))) {
            throw ValidationException::withMessages(['payments' => "Cash rounds to {$register->currency} {$step} here, and {$register->currency} {$left} is left to pay: take it by another method, or cancel the sale and sell it again for cash."]);
        }
    }
}
