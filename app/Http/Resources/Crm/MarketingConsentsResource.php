<?php

namespace App\Http\Resources\Crm;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A lead's or contact's marketing consent (Doc 17 Phase I3), as
 * CrmConsentService::index() gives it: its answers, the latest first, and
 * the consent purposes switched on that an answer is recorded for.
 */
class MarketingConsentsResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'consents' => MarketingConsentResource::collection($this->resource['consents']),
            'purposes' => $this->resource['purposes']->map(fn ($purpose) => ['id' => $purpose->id, 'name' => $purpose->name])->values(),
            // Doc 21 Phase A2a: a contact's status on each channel, and the entry on the suppression list behind it.
            'statuses' => $this->when(isset($this->resource['statuses']), fn () => collect($this->resource['statuses'])->map(fn (array $row) => [
                'channel'     => $row['channel'],
                'status'      => $row['status'],
                'suppression' => $row['suppression'] ? [
                    'id' => $row['suppression']->id, 'reason' => $row['suppression']->reason, 'address' => $row['suppression']->address, 'note' => $row['suppression']->note,
                ] : null,
            ])->all()),
        ];
    }
}
