<?php

namespace App\Http\Resources\Marketing;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** One of a campaign's messages (Doc 21 Phase C3a, 21.15), as its list shows it. */
class MarketingCampaignMessageResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'         => $this->id,
            'contact_id' => $this->contact_id,
            'contact'    => $this->contact?->name,
            'address'    => $this->address,
            'language'   => $this->language,
            'version'    => $this->version?->version,
            'status'     => $this->status,
            'sent_at'    => $this->sent_at?->toIso8601String(),
            'reference'  => $this->provider_reference,
            'reason'     => $this->failure_reason,
            // Phase C4a: how many times the mail service was asked, and, Queued, when it is asked again.
            'tries'      => $this->attempts,
            'retry_at'   => $this->retry_at?->toIso8601String(),
        ];
    }
}
