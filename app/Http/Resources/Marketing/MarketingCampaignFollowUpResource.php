<?php

namespace App\Http\Resources\Marketing;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A campaign's follow-up in CRM (Doc 21 Phase D3a): what its responses make -
 * lead, activity or null - and for whom; whether CRM is on, the business
 * uses leads and clicks are tracked; the people who may own its leads and
 * those who may be given its activities; and what its responses made so far.
 */
class MarketingCampaignFollowUpResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $campaign = $this->resource['campaign'];

        return [
            'action'        => $campaign->crm_follow_up,
            'user'          => $campaign->followUpUser ? ['id' => $campaign->followUpUser->id, 'name' => $campaign->followUpUser->name] : null,
            'crm'           => $this->resource['crm'],
            'uses_leads'    => $this->resource['uses_leads'],
            'tracks_clicks' => $this->resource['tracks_clicks'],
            'owners'        => $this->resource['owners'],
            'assignees'     => $this->resource['assignees'],
            'made'          => $this->resource['made'],
        ];
    }
}
