<?php

namespace App\Http\Resources\Reports;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Marketing's report choices (Doc 21 Phase J1): each campaign and journey by its name. */
class MarketingReportChoicesResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'campaigns' => $this->resource['campaigns']->map(fn ($campaign) => ['id' => $campaign->id, 'name' => $campaign->name])->values(),
            'journeys'  => $this->resource['journeys']->map(fn ($journey) => ['id' => $journey->id, 'name' => $journey->name])->values(),
        ];
    }
}
