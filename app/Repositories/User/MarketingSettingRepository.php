<?php

namespace App\Repositories\User;

use App\Models\User\MarketingSetting;
use App\Models\User\Workspace;

class MarketingSettingRepository
{
    /** $workspace's settings - unsaved and empty until first saved. */
    public function for(Workspace $workspace): MarketingSetting
    {
        return MarketingSetting::query()->firstOrNew(['workspace_id' => $workspace->id]);
    }

    public function save(Workspace $workspace, array $data): MarketingSetting
    {
        return MarketingSetting::query()->updateOrCreate(['workspace_id' => $workspace->id], $data);
    }
}
