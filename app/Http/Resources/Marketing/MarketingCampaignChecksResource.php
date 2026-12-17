<?php

namespace App\Http\Resources\Marketing;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A campaign's pre-send checks (Doc 21 Phase C3a): whether it may go out,
 * to about how many, each check - OK, a warning or a problem - and a few of
 * its recipients, with the language each is written to in.
 */
class MarketingCampaignChecksResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'ready'      => $this->resource['ready'],
            'recipients' => $this->resource['recipients'],
            'checks'     => $this->resource['checks'],
            'sample'     => $this->resource['sample'],
        ];
    }
}
