<?php

namespace Tests\Concerns;

use App\Models\User\User;
use App\Models\User\WorkspaceMember;
use App\Support\Permissions;
use Laravel\Sanctum\Sanctum;

/** A member of $this->business with a role of their own (Doc 21 Phase I3a) - with SignsIntoBusinesses, which picks the business. */
trait SignsInMembers
{
    /** A member with $permissions, of $locations - every one for null - signed in. */
    protected function asMember(array $permissions, ?array $locations = null): void
    {
        $user   = User::factory()->create();
        $role   = $this->business->roles()->create(['name' => 'Role '.$user->id, 'permissions' => Permissions::expand($permissions)]);
        $member = $this->business->members()->create([
            'user_id' => $user->id, 'status' => 'active', 'role_id' => $role->id, 'location_access' => $locations === null ? WorkspaceMember::ALL_LOCATIONS : WorkspaceMember::SELECTED_LOCATIONS,
        ]);
        $member->locations()->sync($locations ?? []);
        Sanctum::actingAs($user);
        $this->withHeaders($this->pick($this->business));
    }
}
