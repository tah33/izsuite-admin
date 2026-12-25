<?php

namespace App\Repositories\User;

use App\Models\User\CrmPipeline;
use App\Models\User\Location;
use App\Support\LocationUses;
use Illuminate\Support\Facades\DB;

/** What names a location, before it is deleted (Doc 12 section 19; LocationUses). */
class LocationUseRepository
{
    /** The first table with a row at $location - none while nothing uses it. */
    public function firstUse(Location $location): ?string
    {
        foreach (LocationUses::tables() as $table) {
            if (DB::table($table)->where('location_id', $location->id)->exists()) {
                return $table;
            }
        }

        return null;
    }

    /** Whether a pipeline is limited to $location, alone or with others: it keeps them in a list of its own (Doc 17). */
    public function limitsPipeline(Location $location): bool
    {
        return CrmPipeline::query()->where('workspace_id', $location->workspace_id)->whereJsonContains('location_ids', $location->id)->exists();
    }
}
