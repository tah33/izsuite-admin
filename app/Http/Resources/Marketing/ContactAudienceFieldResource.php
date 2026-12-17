<?php

namespace App\Http\Resources\Marketing;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One of the business's Audience fields on a contact's page (Doc 21 Phase
 * B3b): its name and type, a choice's options, whether it is sensitive, and
 * the contact's value - text and a choice's option as typed, a number as a
 * string, a date as Y-m-d, yes or no as true or false, null for none.
 */
class ContactAudienceFieldResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'           => $this->id,
            'name'         => $this->name,
            'type'         => $this->type,
            'options'      => $this->options ?? [],
            'is_sensitive' => $this->is_sensitive,
            'value'        => $this->value,
        ];
    }
}
