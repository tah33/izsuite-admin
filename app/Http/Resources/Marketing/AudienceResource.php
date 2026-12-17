<?php

namespace App\Http\Resources\Marketing;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An audience (Doc 21 Phases B2a and B2b): its name, description and type,
 * and how many contacts are in it - a dynamic one's, how many its rules
 * choose now. With $withFilters - its page's - a dynamic one's rules too.
 */
class AudienceResource extends JsonResource
{
    public bool $withFilters = false;

    /** The audience as its page shows it, a dynamic one with its rules. */
    public static function detailed(mixed $resource): static
    {
        $resource = new static($resource);
        $resource->withFilters = true;

        return $resource;
    }

    public function toArray(Request $request): array
    {
        return [
            'id'            => $this->id,
            'name'          => $this->name,
            'description'   => $this->description,
            'type'          => $this->type,
            'members_count' => (int) $this->members_count,
            // An object, {} for none: the rules set (see AudienceFilters).
            'filters'       => $this->when($this->withFilters, fn () => $this->isDynamic() ? (object) ($this->filters ?? []) : null),
        ];
    }
}
