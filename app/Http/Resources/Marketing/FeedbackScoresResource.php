<?php

namespace App\Http\Resources\Marketing;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** What a business's feedback comes to (Doc 21 Phase I1a), as FeedbackScores works it out. */
class FeedbackScoresResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'answers'       => $this->resource['answers'],
            'anonymous'     => $this->resource['anonymous'],
            'moods'         => $this->resource['moods'],
            'to_follow_up'  => $this->resource['to_follow_up'],
            'sent'          => $this->resource['sent'],
            'answered'      => $this->resource['answered'],
            'response_rate' => $this->resource['response_rate'],
            'rating'        => $this->resource['rating'],
            'csat'          => $this->resource['csat'],
            'nps'           => $this->resource['nps'],
        ];
    }
}
