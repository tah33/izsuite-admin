<?php

namespace App\Http\Resources\Ecommerce;

use App\Models\User\EcommerceOrderLine;
use App\Models\User\EcommercePaymentMethod;
use App\Models\User\SalesDocumentLine;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Where a refund of an online order starts (Doc 19 Phase I2a): the order and
 * its invoice, the received return it refunds, if any; each invoice line with
 * something left to credit - a product, by its title and options, or the
 * delivery - with how many were invoiced and at what price, what is left to
 * credit of it (an amount), and how many the return fills in; what can be
 * paid back, and by which method out of which account - and (Phase I2b) the
 * business's other methods it may go back by.
 *
 * @property array $resource EcommerceOrderRefunds::review()
 */
class EcommerceRefundReviewResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        ['order' => $order, 'invoice' => $invoice, 'return' => $return, 'payment' => $payment] = $this->resource;

        return [
            'order'   => ['id' => $order->id, 'number' => $order->number, 'currency' => $order->currency],
            'invoice' => ['number' => $invoice->number],
            'return'  => $return ? ['id' => $return->id, 'number' => $return->number] : null,
            'lines'   => array_values(array_filter(array_map(fn (array $row) => bccomp($row['remaining_amount'], '0', 2) > 0 ? $this->line($row) : null, $this->resource['lines']))),
            'cash'    => $this->resource['cash'],
            // Doc 21 Phase H2e: what of its gift cards' payments stands - given back to them first when it is paid back.
            'gift_cards' => $this->resource['gift_cards'],
            'method'  => $payment ? ($order->payment_snapshot['name'] ?? $payment->account?->name) : null,
            'account' => $payment?->account?->name,
            // Phase I2b: the business's other methods it may go back by, each with its account.
            'methods' => $this->resource['methods']->map(fn (EcommercePaymentMethod $method) => ['id' => $method->id, 'name' => $method->name, 'account' => $method->paymentAccount?->name])->values()->all(),
        ];
    }

    private function line(array $row): array
    {
        /** @var SalesDocumentLine $line */
        $line = $row['line'];
        /** @var ?EcommerceOrderLine $ordered */
        $ordered = $row['order_line'];
        $options = array_column($ordered?->options ?? [], 'value');

        return [
            'line'       => $line->id,
            'kind'       => $ordered?->kind === EcommerceOrderLine::SHIPPING ? 'delivery' : 'product',
            'title'      => $ordered && $ordered->kind === EcommerceOrderLine::PRODUCT ? $ordered->title.($options ? ' ('.implode(', ', $options).')' : '') : $line->name,
            'quantity'   => (string) $line->quantity,
            'unit_price' => (string) $line->unit_price,
            // What is left to credit of it, as an amount: a line credited at less than its price has some left of no quantity.
            'left'       => $row['remaining_amount'],
            'asked'      => $row['asked'],
        ];
    }
}
