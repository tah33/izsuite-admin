<?php

namespace App\Http\Resources\Loyalty;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Doc 21 Phase H1a: a gift card as its list shows it - its number, the
 * last four of its code, its value and balance, where it stands today, its
 * days and customer - or detailed, as its page does: its saved status,
 * notes, and who issued and changed it; and, when it was just issued, its
 * whole code, given this once. Its code is never written out otherwise.
 */
class LoyaltyGiftCardResource extends JsonResource
{
    public bool $detailed = false;

    public ?string $issuedCode = null;

    /** The card in full; with $code, the whole code of a card just issued. */
    public static function detailed(mixed $resource, ?string $code = null): static
    {
        $resource = new static($resource);
        $resource->detailed   = true;
        $resource->issuedCode = $code;

        return $resource;
    }

    public function toArray(Request $request): array
    {
        $list = [
            'id'            => $this->id,
            'number'        => $this->number,
            'last4'         => $this->last4,
            'currency'      => $this->currency,
            'initial_value' => $this->initial_value,
            'balance'       => $this->balance,
            'status'        => $this->currentState ?? $this->status,
            'issued_on'     => $this->issued_on?->toDateString(),
            'expires_on'    => $this->expires_on?->toDateString(),
            'customer'      => $this->contact_id ? ['id' => $this->contact_id, 'name' => $this->contact?->name] : null,
        ];

        if (! $this->detailed) {
            return $list;
        }

        return [
            ...$list,
            ...($this->issuedCode !== null ? ['code' => $this->issuedCode] : []),
            'saved_status' => $this->status,
            'activated'    => $this->activated_at !== null,
            'notes'        => $this->notes,
            // Doc 21 Phase H2g: the invoice it was sold on - none for one issued by hand - and when their credit took it back.
            'sale'         => $this->sales_document_id ? ['id' => $this->sales_document_id, 'number' => $this->sale?->number, 'taken_back_at' => $this->taken_back_at?->toIso8601String()] : null,
            'created_at'   => $this->created_at?->toIso8601String(),
            'created_by'   => $this->creator?->name,
            'updated_at'   => $this->updated_at?->toIso8601String(),
            'updated_by'   => $this->updater?->name,
        ];
    }
}
