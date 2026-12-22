<?php

namespace App\Http\Resources\Marketing;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** The Recent Feedback Score (Doc 21 Phase I3a, 21.4 and 21.34): of a period's answers the average rating, the satisfied and the Net Promoter Score, each with how many gave it. */
class FeedbackScoreResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        ['answers' => $answers, 'rating' => $rating, 'csat' => $csat, 'nps' => $nps] = $this->resource;

        return [
            'answers' => $answers,
            'rating'  => ['average' => $rating['average'], 'count' => $rating['count']],
            'csat'    => $csat,
            'nps'     => ['score' => $nps['score'], 'count' => $nps['count']],
        ];
    }
}
