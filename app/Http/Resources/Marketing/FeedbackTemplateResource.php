<?php

namespace App\Http\Resources\Marketing;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** A feedback template as Settings lists it (Doc 21 Phase I1a): what it asks, and how many requests it made. */
class FeedbackTemplateResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'             => $this->id,
            'name'           => $this->name,
            'questions'      => $this->questions,
            'is_active'      => $this->is_active,
            'requests_count' => (int) $this->requests_count,
        ];
    }
}
