<?php

namespace App\Http\Resources\Marketing;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A campaign's pre-send checks (Doc 21 Phase C3a): whether it may go out,
 * to about how many, each check - OK, a warning or a problem - and a few of
 * its recipients, with the language each is written to in; and, since Phase
 * C3b, its template's languages, for a test in each.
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
            'languages'  => $this->resource['languages'],
        ];
    }
}
