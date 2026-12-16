<?php

namespace App\Http\Resources\Marketing;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** An entry on the suppression list, as Settings lists it (Doc 21 Phase A2a). */
class MarketingSuppressionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'             => $this->id,
            'channel'        => $this->channel,
            'address'        => $this->address,
            'contact'        => $this->contact ? ['id' => $this->contact->id, 'name' => $this->contact->name] : null,
            'reason'         => $this->reason,
            'note'           => $this->note,
            'added_at'       => $this->created_at?->toIso8601String(),
            'added_by'       => $this->adder?->name,
            'removed_at'     => $this->removed_at?->toIso8601String(),
            'removed_by'     => $this->remover?->name,
            'removal_reason' => $this->removal_reason,
        ];
    }
}
