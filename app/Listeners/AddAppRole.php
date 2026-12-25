<?php

namespace App\Listeners;

use App\Events\AppActivated;
use App\Services\Shared\ActivityLogService;
use App\Services\User\Workspaces\DefaultRoles;

/**
 * An app turned on brings a role of its own (Doc 12 section 11), ready to be
 * given to someone. Nobody holds it yet, so turning the app on still gives
 * nobody access by itself (section 15). Turned off and on again, the business
 * keeps the role it has.
 */
class AddAppRole
{
    public function __construct(
        private DefaultRoles $roles,
    ) {}

    public function handle(AppActivated $event): void
    {
        foreach ($this->roles->addFor($event->workspace, $event->app->family_key) as $role) {
            ActivityLogService::record('created', "Added role \"{$role->name}\", which {$event->app->name} brings", $role, ['source' => 'api']);
        }
    }
}
