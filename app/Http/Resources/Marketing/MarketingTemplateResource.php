<?php

namespace App\Http\Resources\Marketing;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An e-mail template (Doc 21 Phase C1a): as the list shows it - its name,
 * status, languages and who changed it last, when - or, detailed, as its page
 * does: its sender and the latest version of each language.
 */
class MarketingTemplateResource extends JsonResource
{
    public bool $detailed = false;

    /** The template as its page shows it. */
    public static function detailed(mixed $resource): static
    {
        $resource = new static($resource);
        $resource->detailed = true;

        return $resource;
    }

    public function toArray(Request $request): array
    {
        return [
            'id'               => $this->id,
            'name'             => $this->name,
            'channel'          => $this->channel,
            'status'           => $this->status,
            'default_language' => $this->default_language,
            'languages'        => $this->when(! $this->detailed, fn () => $this->languages ?? []),
            'updated_at'       => $this->updated_at?->toIso8601String(),
            'updated_by'       => $this->updater?->name,
            'sender_name'      => $this->when($this->detailed, fn () => $this->sender_name),
            'reply_to'         => $this->when($this->detailed, fn () => $this->reply_to),
            'versions'         => $this->when($this->detailed, fn () => $this->latest->map(fn ($version) => (new MarketingTemplateVersionResource($version))->full())->values()),
        ];
    }
}
