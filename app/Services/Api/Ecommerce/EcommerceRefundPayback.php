<?php

namespace App\Services\Api\Ecommerce;

use App\Models\User\EcommerceOrder;
use App\Models\User\EcommercePaymentMethod;
use App\Models\User\SalesDocument;
use App\Models\User\Workspace;
use App\Repositories\User\EcommercePaymentMethodRepository;
use App\Repositories\User\EcommerceRefundRepository;
use App\Services\Api\Sales\RefusesConflicts;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Where a refund of an online order is paid back from (Doc 19 section 19.33 -
 * Phases I2a and I2b): "the original payment or an authorised alternative
 * method".
 *
 * - its own way: the account its invoice's first payment went into, by that
 *   payment's method, named as the order's payment method is (Phase I2a);
 * - another of the business's methods, active and into an active account in
 *   the order's currency, by what that method's type pays as, with why
 *   (Phase I2b);
 * - none when it is kept as the customer's credit.
 */
class EcommerceRefundPayback
{
    use RefusesConflicts;

    public function __construct(
        protected EcommerceRefundRepository $refunds,
        protected EcommercePaymentMethodRepository $methods,
    ) {}

    /**
     * Where $data's refund of $order goes back from: its account, the Sales
     * payment method, the name and type it is shown by, and why - or null.
     *
     * @return array{account_id: int, method: string, name: ?string, type: ?string, reason: ?string}|null
     */
    public function of(Workspace $workspace, EcommerceOrder $order, SalesDocument $invoice, array $data): ?array
    {
        return match ($data['back']) {
            EcommerceOrderRefunds::METHOD => $this->own($order, $invoice),
            EcommerceOrderRefunds::OTHER  => $this->other($workspace, $order, $data),
            default                       => null,
        };
    }

    /** Phase I2b: the business's methods another refund of $order may go back by. */
    public function others(Workspace $workspace, EcommerceOrder $order): Collection
    {
        return $this->methods->usableIn($workspace, $order->currency);
    }

    /** The order's own way: its first payment's account and method - none when nothing was paid into one. */
    private function own(EcommerceOrder $order, SalesDocument $invoice): ?array
    {
        $payment = $this->refunds->firstPaymentOf($invoice);

        if ($payment === null) {
            return null;
        }

        if ($payment->account && $payment->account->currency !== $invoice->currency) {
            $this->refuse("The account order {$order->number} was paid into keeps {$payment->account->currency}: pay this refund back by another method, in Sales from its credit note, or keep it as the customer's credit.");
        }

        return [
            'account_id' => (int) $payment->payment_account_id,
            'method'     => $payment->method ?? 'other',
            'name'       => $order->payment_snapshot['name'] ?? $payment->account?->name,
            'type'       => $order->payment_snapshot['type'] ?? $payment->method,
            'reason'     => null,
        ];
    }

    /** Phase I2b: one of the business's methods $order's refund may go back by, and why. */
    private function other(Workspace $workspace, EcommerceOrder $order, array $data): array
    {
        /** @var ?EcommercePaymentMethod $method */
        $method = $this->others($workspace, $order)->firstWhere('id', (int) $data['payment_method_id'])
            ?? throw ValidationException::withMessages(['payment_method_id' => "Choose one of your active payment methods, into an account in {$order->currency}."]);

        return [
            'account_id' => (int) $method->payment_account_id,
            'method'     => EcommercePaymentMethod::SALES_METHODS[$method->type] ?? 'other',
            'name'       => $method->name,
            'type'       => $method->type,
            'reason'     => trim((string) $data['method_reason']),
        ];
    }
}
