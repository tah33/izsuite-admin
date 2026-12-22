<?php

namespace App\Http\Resources\Marketing;

use App\Http\Resources\Loyalty\LoyaltyFiguresResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Marketing's Overview (Doc 21 section 21.4). Phase A1: the active contacts,
 * those subscribed on a channel - its marketing contacts - and each
 * channel's statuses, as they are now. Phase I3a: its period; what campaigns
 * and journeys sent, how it did and what it brought - the sales null for
 * whoever may not see them; Loyalty's figures and the feedback's score, each
 * null for whoever does not see it.
 *
 * @property array $resource
 */
class MarketingOverviewResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $campaigns = $this->resource['campaigns'];

        return [
            'from'               => $this->resource['from'],
            'to'                 => $this->resource['to'],
            'contacts'           => $this->resource['contacts'],
            'marketing_contacts' => $this->resource['marketing_contacts'],
            'channels'           => $this->resource['channels'],
            'campaigns'          => [
                'sent'            => $campaigns['campaigns'],
                'emails'          => $campaigns['emails'],
                'journey_emails'  => $campaigns['journey_emails'],
                'failed'          => $campaigns['failed'],
                'engaged'         => $campaigns['engaged'],
                'delivery_rate'   => $campaigns['delivery_rate'],
                'engagement_rate' => $campaigns['engagement_rate'],
                'conversions'     => $campaigns['conversions'],
                'orders'          => $campaigns['orders'],
                'invoices'        => $campaigns['invoices'],
                'sales'           => $campaigns['sales'],
                'currency'        => $campaigns['currency'],
            ],
            'loyalty'            => $this->resource['loyalty'] ? new LoyaltyFiguresResource($this->resource['loyalty']) : null,
            'feedback'           => $this->resource['feedback'] ? new FeedbackScoreResource($this->resource['feedback']) : null,
        ];
    }
}
