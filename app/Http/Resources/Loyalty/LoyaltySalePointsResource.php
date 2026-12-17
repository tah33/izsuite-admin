<?php

namespace App\Http\Resources\Loyalty;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A sale's loyalty points for one membership (Doc 21 Phase F2d), as its
 * invoice's page shows them: the member and their programme, what the sale
 * holds for them now, what of it still waits and the day it is due - none
 * until the invoice is paid in full - and what was taken back.
 */
class LoyaltySalePointsResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'membership_id' => (int) $this->membership_id,
            'number'        => $this->number,
            'programme'     => $this->programme_name,
            'points_name'   => $this->points_name,
            'earned'        => (int) $this->held,
            'pending'       => (int) $this->waiting,
            'taken_back'    => $this->taken_back,
            'due_on'        => $this->due_on,
        ];
    }
}
