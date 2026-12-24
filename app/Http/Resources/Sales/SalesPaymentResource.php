<?php

namespace App\Http\Resources\Sales;

use App\Http\Resources\Concerns\HidesValues;
use App\Http\Resources\Expenses\ExpenseFeeResource;
use App\Models\User\SalesPayment;
use App\Services\Shared\AllowedActions;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A customer payment's receipt, or a refund, whole - for its page (Doc 06
 * section 13): its number, date, the document it settled, who paid, the
 * account and how, the amounts, what the document had left just after it,
 * and - once reversed - when, by whom and why. Amounts go out as strings to
 * the cent; `amount` is in the account's currency, `applied_amount` in the
 * document's. Expects document, contact, account, creator, reverser and
 * emails.sender loaded - and document.subscriptionPeriods for Doc 20 Phase
 * G3b's fail: a payment on a subscription's invoice reversed as failed.
 */
class SalesPaymentResource extends JsonResource
{
    use HidesValues;

    /** What a user without Sales Values does not see (Doc 12 section 14). */
    private const VALUES = ['amount', 'applied_amount', 'balance_after'];

    public function toArray(Request $request): array
    {
        $document = $this->document;

        return $this->hideValues('sales', [
            'id'             => $this->id,
            'kind'           => $this->kind,
            'number'         => $this->number,
            'status'         => $this->status,
            'payment_date'   => $this->payment_date,
            'method'         => $this->method,
            'reference'      => $this->reference,
            'notes'          => $this->notes,
            'customer'       => ['id' => $this->contact_id, 'name' => $this->contact?->name],
            'document'       => ['id' => $document->id, 'kind' => $document->type->kind(), 'label' => $document->type->label(), 'number' => $document->number, 'currency' => $document->currency],
            'account'        => ['id' => $this->account->id, 'name' => $this->account->name, 'currency' => $this->account->currency],
            'amount'         => $this->amount,
            'applied_amount' => $this->applied_amount,
            'exchange_rate'  => $this->exchange_rate,
            'withholding'    => $this->withholding_tax_id || $this->withholding_name ? $this->hideValues('sales', [
                'name'   => $this->withholding_name,
                'code'   => $this->withholding_code,
                'rate'   => $this->withholding_rate,
                'amount' => $this->withholding_amount,
            ], ['amount']) : null,
            'balance_after'   => $this->balance_after,
            // What it cost, recorded as an expense (Doc 05 section 15)
            'fees'            => ExpenseFeeResource::of($this->resource),
            'recorded_by'     => $this->creator ? trim("{$this->creator->first_name} {$this->creator->last_name}") : null,
            // The app that made it (Doc 14 section 14.5)
            'made_in'         => $this->whenLoaded('sourceApp', fn () => $this->sourceApp?->name),
            'reversed_at'     => $this->reversed_at?->toIso8601String(),
            'reversed_by'     => $this->reverser ? trim("{$this->reverser->first_name} {$this->reverser->last_name}") : null,
            'reversal_reason' => $this->reversal_reason,
            'actions'         => app(AllowedActions::class)->payment('sales', $this->isCompleted() ? ['reverse', ...($this->failable() ? ['fail'] : [])] : []),
            // A payment's receipt is emailed while the payment stands; a refund has none.
            'delivery'        => app(AllowedActions::class)->payment('sales', $this->kind === SalesPayment::PAYMENT && $this->isCompleted() ? ['email'] : []),
            'emails'          => DocumentEmailResource::collection($this->whenLoaded('emails')),
        ], self::VALUES);
    }

    /** A payment, not a refund, on an invoice a subscription bills (Doc 20 Phase G3b). */
    private function failable(): bool
    {
        return $this->kind === SalesPayment::PAYMENT && $this->document->relationLoaded('subscriptionPeriods') && $this->document->subscriptionPeriods->isNotEmpty();
    }
}
