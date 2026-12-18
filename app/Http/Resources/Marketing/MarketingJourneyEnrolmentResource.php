<?php

namespace App\Http\Resources\Marketing;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Doc 21 Phase E1: a contact's time through a journey, as its page lists it - from Phase E3a, with the cart or subscription that entered them. */
class MarketingJourneyEnrolmentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'          => $this->id,
            'contact'     => $this->contact ? ['id' => $this->contact->id, 'name' => $this->contact->name, 'email' => $this->contact->email] : null,
            'status'      => $this->status,
            'position'    => $this->position,
            'next_run_at' => $this->status === 'active' ? $this->next_run_at?->toIso8601String() : null,
            'exit_reason' => $this->exit_reason,
            'entered_at'  => $this->entered_at?->toIso8601String(),
            'finished_at' => $this->finished_at?->toIso8601String(),
            'subject'     => $this->relationLoaded('subject') ? $this->getRelation('subject') : null,
            // Doc 21 Phase G4c: the code a coupon step gave them last.
            'code'        => $this->relationLoaded('coupon') && $this->coupon ? ['id' => $this->coupon->id, 'code' => $this->coupon->code] : null,
        ];
    }
}
