<?php

namespace App\Http\Resources\Marketing;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Who an audience would reach (Doc 21 Phase B2a): its contacts and the
 * active ones among them, and on each channel how many are eligible and how
 * the active ones stand. Built from an array (AudienceService::preview()).
 */
class AudiencePreviewResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'contacts' => $this->resource['contacts'],
            'active'   => $this->resource['active'],
            'channels' => array_map(fn (array $row) => [
                'channel'      => $row['channel'],
                'eligible'     => $row['eligible'],
                'subscribed'   => $row['subscribed'],
                'pending'      => $row['pending'],
                'unsubscribed' => $row['unsubscribed'],
                'suppressed'   => $row['suppressed'],
                'invalid'      => $row['invalid'],
                'not_set'      => $row['not_set'],
            ], $this->resource['channels']),
        ];
    }
}
