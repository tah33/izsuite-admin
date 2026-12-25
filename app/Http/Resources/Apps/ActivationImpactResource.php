<?php

namespace App\Http\Resources\Apps;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What turning an app on needs and does, as the Apps Center's Turn on dialog
 * says it (Doc 13 section 7): what is still to set up before its first use,
 * and the plan's users and locations the business is over - no app goes on
 * until it is within them.
 *
 * On again, what it resumes (Doc 20 section 20.38 - Phase J5b): what falls
 * due at once, the subscriptions whose billing periods were missed while it
 * was off - the first of them, and how many - and how they are invoiced, as
 * Settings say now, for the dialog to offer - and what waits to be resumed
 * by hand (Doc 21 section 21.37 - Phase J5a).
 *
 * @property array $resource
 */
class ActivationImpactResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'resumes'      => $this->resource['resumes'],
            'waits'        => $this->resource['waits'],
            'missed'       => $this->resource['missed'],
            'missed_count' => $this->resource['missed_count'],
            'catch_up'     => $this->resource['catch_up'],
            'setup'        => $this->resource['setup'],
            'over'         => $this->resource['over'],
        ];
    }
}
