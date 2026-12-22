<?php

namespace App\Services\Api\Pos;

use App\Models\User\PosPaymentMethod;
use App\Models\User\PosRegister;
use App\Support\Decimal;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * What a sale is paid by at a register, checked (Doc 18 section 18.16): as it
 * is sold (PosOrderService), or later, while it waits for its payment
 * (PosWaitingSales).
 */
class PosTender
{
    /**
     * $rows checked against $methods, the register's: each one it takes now,
     * its amount, what was handed over - more only where the method gives
     * change - the change, and its reference where it needs one; together
     * exactly $total, or less where the rest stays $onAccount.
     *
     * @return list<array{method: PosPaymentMethod, account_id: int, amount: string, tendered: string, change: string, reference: ?string}>
     */
    public function checked(Collection $methods, PosRegister $register, array $rows, string $total, bool $onAccount = false): array
    {
        $paid = '0.00';
        $out  = [];

        foreach ($rows as $index => $row) {
            $taken = $methods->get((int) $row['method_id']);

            if (! $taken) {
                throw ValidationException::withMessages(["payments.{$index}.method_id" => 'Choose one of the payment methods this register takes.']);
            }

            $method    = $taken['method'];
            $amount    = Decimal::round((string) $row['amount']);
            $tendered  = isset($row['tendered']) ? Decimal::round((string) $row['tendered']) : $amount;
            $reference = trim((string) ($row['reference'] ?? '')) ?: null;

            if (bccomp($tendered, $amount, 2) < 0) {
                throw ValidationException::withMessages(["payments.{$index}.tendered" => 'What was handed over is less than the amount it pays.']);
            }

            if (bccomp($tendered, $amount, 2) > 0 && ! $method->gives_change) {
                throw ValidationException::withMessages(["payments.{$index}.tendered" => "{$method->name} gives no change: it takes the amount it pays."]);
            }

            if ($method->needs_reference && $reference === null) {
                throw ValidationException::withMessages(["payments.{$index}.reference" => "Type {$method->name}'s reference."]);
            }

            $paid  = bcadd($paid, $amount, 2);
            $out[] = ['method' => $method, 'account_id' => $taken['account_id'], 'amount' => $amount, 'tendered' => $tendered, 'change' => bcsub($tendered, $amount, 2), 'reference' => $reference];
        }

        $left = bcsub($total, $paid, 2);

        // Phase D3a: what is left may stay on the customer's account.
        if (bccomp($left, '0', 2) > 0 && $onAccount) {
            return $out;
        }

        if (bccomp($left, '0', 2) !== 0) {
            throw ValidationException::withMessages(['payments' => bccomp($left, '0', 2) > 0
                ? "{$register->currency} {$left} is still to pay."
                : "The payments come to more than the total of {$register->currency} {$total}: only cash gives change."]);
        }

        return $out;
    }

    /**
     * $payments as a log entry names them: each method, its amount and whether it waits to be confirmed.
     *
     * @param  list<array{method: PosPaymentMethod, amount: string}>  $payments
     */
    public function named(array $payments): string
    {
        return implode(', ', array_map(fn (array $payment) => "{$payment['method']->name} {$payment['amount']}".($payment['method']->confirms_later ? ' (pending)' : ''), $payments));
    }
}
