<?php

namespace App\Http\Resources\Billing;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What cancelling the business's plan would turn off (Doc 20 section 20.38 -
 * Phase J5b): the apps Billing Starter does not include - or keeps as Lite -
 * each with what it stops, whether that is to be reviewed first, and the
 * limits the business would be over there.
 *
 * @property array $resource
 */
class PlanCancellationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'apps'   => $this->resource['apps'],
            'review' => $this->resource['review'],
            'over'   => $this->resource['over'],
        ];
    }
}
