<?php

namespace App\Http\Resources\Marketing;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

/** What Marketing's Overview is narrowed to (Doc 21 Phase I3a): campaigns, journeys, audiences, customer groups and loyalty programmes. */
class MarketingOverviewOptionsResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return collect(['campaigns', 'journeys', 'audiences', 'groups', 'programmes'])
            ->mapWithKeys(fn (string $kind) => [$kind => $this->named($this->resource[$kind])])
            ->all();
    }

    private function named(Collection $rows): Collection
    {
        return $rows->map(fn ($row) => ['id' => $row->id, 'name' => $row->name])->values();
    }
}
