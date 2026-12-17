<?php

namespace App\Http\Resources\Crm;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What a lead's form and the Leads page's filters choose from (Doc 17 Phase
 * B1): the lead sources and sales teams switched on, the people a lead can
 * be given to with the locations each may use (null for every one), and
 * where a new lead starts and who owns it unless someone else is chosen -
 * (Phase B2a) what qualifying a lead needs filled in, (Phase G3b) the days
 * the "uncontacted" filter is named with, and (Phase I2) whether the business
 * scores its leads.
 */
class CrmLeadOptionsResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $named = fn ($record) => ['id' => $record->id, 'name' => $record->name];

        return [
            'sources'     => $this->resource['sources']->map($named)->values(),
            'teams'       => $this->resource['teams']->map($named)->values(),
            'owners'      => $this->resource['owners'],
            'location_id'            => $this->resource['location_id'],
            'owner_id'               => $this->resource['owner_id'],
            'qualification_required' => $this->resource['qualification_required'],
            'lead_response_days'     => $this->resource['lead_response_days'],
            // Phase I2: whether the business scores its leads.
            'scoring'                => $this->resource['scoring'],
            // Phase I4: the custom fields its form asks, in their order.
            // Doc 21 Phase D3a: the campaigns it can come from, the latest first - none while Marketing is off.
            'campaigns'              => $this->resource['campaigns']->map($named)->values(),
            'custom_fields'          => $this->resource['custom_fields']->map(fn ($field) => ['id' => $field->id, 'name' => $field->name, 'type' => $field->type, 'options' => $field->options ?? [], 'is_required' => $field->is_required])->values(),
        ];
    }
}
