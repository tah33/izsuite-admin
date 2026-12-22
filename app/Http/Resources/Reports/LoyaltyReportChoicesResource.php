<?php

namespace App\Http\Resources\Reports;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Loyalty's report choices (Doc 21 Phase J3a): each programme by its name. */
class LoyaltyReportChoicesResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'programmes' => $this->resource['programmes']->map(fn ($programme) => ['id' => $programme->id, 'name' => $programme->name])->values(),
        ];
    }
}
