<?php

namespace App\Http\Resources\Apps;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What turning an app on again resumes (Doc 20 section 20.38 - Phase J5b),
 * as the Apps Center's Turn on dialog says it: what falls due at once, the
 * subscriptions whose billing periods were missed while it was off - the
 * first of them, and how many - and how they are invoiced, as Settings say
 * now, for the dialog to offer - and what waits to be resumed by hand (Doc
 * 21 section 21.37 - Phase J5a).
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
        ];
    }
}
