<?php

namespace App\Http\Resources\Members;

use App\Models\User\WorkspaceMember;
use Illuminate\Http\Request;

/**
 * A user of the business as its form and its View show it (Doc 12 section
 * 8): what the list shows, the rest of who they are - phone, job title,
 * language and time zone - and how they came and went: who invited them and
 * when, when they joined, were suspended or removed.
 *
 * @mixin WorkspaceMember
 */
class MemberResource extends MemberListResource
{
    public function toArray(Request $request): array
    {
        return [
            ...parent::toArray($request),
            'phone'        => $this->phone,
            'job_title'    => $this->job_title,
            'language'     => $this->language,
            'timezone'     => $this->timezone,
            'invited_by'   => $this->inviter?->name,
            'invited_at'   => $this->invited_at?->toIso8601String(),
            'accepted_at'  => $this->accepted_at?->toIso8601String(),
            'suspended_at' => $this->suspended_at?->toIso8601String(),
            'removed_at'   => $this->removed_at?->toIso8601String(),
        ];
    }
}
