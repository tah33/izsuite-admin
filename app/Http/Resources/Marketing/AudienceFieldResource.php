<?php

namespace App\Http\Resources\Marketing;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One of Settings' Audience fields (Doc 21 Phase B3b) as the settings list
 * shows and edits it: its name and type, a choice's options, whether it is
 * sensitive and the lawful basis for using it, whether it is switched on, and
 * how many contacts have a value in it - which keeps its type and refuses
 * deleting it.
 */
class AudienceFieldResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'           => $this->id,
            'name'         => $this->name,
            'type'         => $this->type,
            'options'      => $this->options ?? [],
            'is_sensitive' => $this->is_sensitive,
            'lawful_basis' => $this->lawful_basis,
            'is_active'    => $this->is_active,
            'contacts'     => (int) ($this->values_count ?? 0),
        ];
    }
}
