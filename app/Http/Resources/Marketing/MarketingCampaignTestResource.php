<?php

namespace App\Http\Resources\Marketing;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Whom a campaign's test went to (Doc 21 Phase C3a), by name. */
class MarketingCampaignTestResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'sent_to' => $this->resource,
        ];
    }
}
