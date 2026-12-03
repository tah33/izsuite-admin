<?php

namespace App\Repositories\User;

use App\Models\User\CustomerSubscriptionSetting;
use App\Models\User\Workspace;

/** Settings → Customer Subscriptions (Doc 20 Phase A1). */
class CustomerSubscriptionSettingRepository
{
    /** The business's settings - unsaved, with the defaults, if it has never saved them. */
    public function forWorkspace(Workspace $workspace): CustomerSubscriptionSetting
    {
        return $workspace->customerSubscriptionSetting()->firstOrNew();
    }

    /** Made through the business, so its workspace is never read from $data. */
    public function save(Workspace $workspace, array $data): CustomerSubscriptionSetting
    {
        return $workspace->customerSubscriptionSetting()->updateOrCreate([], $data);
    }
}
