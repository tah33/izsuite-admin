<?php

namespace App\Http\Resources\Marketing;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What a campaign is made from (Doc 21 Phase C2a): the audiences, templates
 * not inactive, consent purposes switched on and the user's locations to
 * choose from; where a new one starts, whether the whole business may be
 * chosen, and whether scheduling waits for approval when the user does it.
 */
class MarketingCampaignOptionsResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $options = $this->resource;

        return [
            'audiences'      => $options['audiences']->map(fn ($audience) => ['id' => $audience->id, 'name' => $audience->name, 'type' => $audience->type])->values(),
            'templates'      => $options['templates']->map(fn ($template) => ['id' => $template->id, 'name' => $template->name, 'status' => $template->status])->values(),
            'purposes'       => $options['purposes']->map(fn ($purpose) => ['id' => $purpose->id, 'name' => $purpose->name])->values(),
            'locations'      => $options['locations']->map(fn ($location) => ['id' => $location->id, 'name' => $location->name])->values(),
            'location_id'    => $options['location_id'],
            'whole_business' => $options['whole_business'],
            'approval'       => $options['approval'],
        ];
    }
}
