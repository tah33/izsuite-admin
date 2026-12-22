<?php

namespace App\Http\Resources\Marketing;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Marketing on the Dashboard (Doc 21 section 21.34 - Phase I3a): the
 * campaigns and journeys under way now; what campaigns' and journeys' e-mails
 * brought over its range - the sales null for whoever may not see them; and
 * the feedback's score - null for whoever may not see feedback.
 */
class MarketingFiguresResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        ['under_way' => $underWay, 'brought' => $brought, 'feedback' => $feedback] = $this->resource;

        return [
            'campaigns'   => $underWay['campaigns'],
            'journeys'    => $underWay['journeys'],
            'conversions' => $brought['conversions'],
            'orders'      => $brought['orders'],
            'invoices'    => $brought['invoices'],
            'sales'       => $brought['sales'],
            'currency'    => $brought['currency'],
            'feedback'    => $feedback ? new FeedbackScoreResource($feedback) : null,
        ];
    }
}
