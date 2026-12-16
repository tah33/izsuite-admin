<?php

namespace App\Http\Resources\Marketing;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Marketing's Overview (Doc 21 section 21.4 - Phase A1): the active
 * contacts, those subscribed on a channel - its marketing contacts - and
 * each channel's Subscribed, Unsubscribed and Not Set.
 *
 * @property array $resource
 */
class MarketingOverviewResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'contacts'           => $this->resource['contacts'],
            'marketing_contacts' => $this->resource['marketing_contacts'],
            'channels'           => $this->resource['channels'],
        ];
    }
}
