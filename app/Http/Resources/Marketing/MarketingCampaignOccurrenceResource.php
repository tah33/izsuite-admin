<?php

namespace App\Http\Resources\Marketing;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Doc 21 Phase E3c: one of the campaigns a recurring one made, as its page
 * lists them - its number, status and time, and how many e-mails it sent and
 * how many of those were opened and clicked.
 */
class MarketingCampaignOccurrenceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $figures = $this->relationLoaded('figures') ? $this->getRelation('figures') : [];

        return [
            'id'            => $this->id,
            'name'          => $this->name,
            'occurrence'    => $this->occurrence,
            'status'        => $this->status,
            'scheduled_for' => $this->scheduled_for?->toIso8601String(),
            'started_at'    => $this->started_at?->toIso8601String(),
            'finished_at'   => $this->finished_at?->toIso8601String(),
            'sent'          => $figures['sent'] ?? 0,
            'opened'        => $figures['opened'] ?? 0,
            'clicked'       => $figures['clicked'] ?? 0,
        ];
    }
}
