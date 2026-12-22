<?php

namespace App\Http\Resources\Loyalty;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Loyalty's Overview (Doc 21 section 21.4 - Phase I3a): its days and its figures. */
class LoyaltyOverviewResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'from'    => $this->resource['from'],
            'to'      => $this->resource['to'],
            'loyalty' => new LoyaltyFiguresResource($this->resource['loyalty']),
        ];
    }
}
