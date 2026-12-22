<?php

namespace App\Http\Resources\Marketing;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** What the feedback and its requests can be narrowed by (Doc 21 Phase I1a): the business's templates, and the user's locations. */
class FeedbackOptionsResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'templates' => $this->resource['templates']->map(fn ($template) => ['id' => $template->id, 'name' => $template->name])->values(),
            'links'     => $this->resource['links'],
            'locations' => $this->resource['locations']->map(fn ($location) => ['id' => $location->id, 'name' => $location->name])->values(),
        ];
    }
}
