<?php

namespace App\Http\Resources\Marketing;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Doc 21 Phase I2a: a feedback template's own link, as Settings lists it - with its address, and how much feedback came through it. */
class FeedbackLinkResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'            => $this->id,
            'name'          => $this->name,
            'template'      => ['id' => $this->template->id, 'name' => $this->template->name, 'is_active' => $this->template->is_active],
            'location'      => $this->location ? ['id' => $this->location->id, 'name' => $this->location->name] : null,
            'is_active'     => $this->is_active,
            'address'       => $this->address(),
            'answers_count' => (int) $this->answers_count,
        ];
    }
}
