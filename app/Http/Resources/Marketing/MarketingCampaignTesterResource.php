<?php

namespace App\Http\Resources\Marketing;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** A member of the business a campaign's test may go to (Doc 21 Phase C3a): at their sign-in address. */
class MarketingCampaignTesterResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'    => $this->id,
            'name'  => trim("{$this->first_name} {$this->last_name}"),
            'email' => $this->email,
        ];
    }
}
