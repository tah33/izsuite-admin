<?php

namespace App\Http\Resources\Marketing;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A version of an e-mail template's language (Doc 21 Phase C1a): its number,
 * subject, who saved it and when - and, full, its message and fallbacks.
 */
class MarketingTemplateVersionResource extends JsonResource
{
    public bool $full = false;

    /** The version with its message and fallbacks. */
    public function full(): static
    {
        $this->full = true;

        return $this;
    }

    public function toArray(Request $request): array
    {
        return [
            'id'        => $this->id,
            'language'  => $this->language,
            'version'   => $this->version,
            'subject'   => $this->subject,
            'content'   => $this->when($this->full, fn () => $this->content),
            // An object, {} for none: the text each variable falls back on.
            'fallbacks' => $this->when($this->full, fn () => (object) ($this->fallbacks ?? [])),
            'saved_at'  => $this->created_at?->toIso8601String(),
            'saved_by'  => $this->author?->name,
        ];
    }
}
