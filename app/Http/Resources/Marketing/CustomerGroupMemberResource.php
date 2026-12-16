<?php

namespace App\Http\Resources\Marketing;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

/** A contact in a customer group, as the group's page lists it (Doc 21 Phase B1): who, how to reach them, and when they were added. */
class CustomerGroupMemberResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'           => $this->id,
            'name'         => $this->name,
            'email'        => $this->email,
            'phone'        => $this->phone,
            'contact_type' => $this->contact_type,
            'is_active'    => (bool) $this->is_active,
            'added_at'     => $this->added_at ? Carbon::parse($this->added_at)->toIso8601String() : null,
        ];
    }
}
