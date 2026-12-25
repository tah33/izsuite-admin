<?php

namespace App\Services\User\Workspaces;

use App\Models\User\Workspace;
use App\Models\User\WorkspaceRole;
use App\Repositories\User\WorkspaceRoleRepository;
use App\Services\User\Apps\WorkspaceApps;
use App\Support\Permissions;
use Illuminate\Support\Collection;

/**
 * The roles a business gets without making them (Doc 12 section 11): the
 * default templates, as it is set up (SetUpNewWorkspace), and the one an app
 * brings - Point of Sale its Cashier - as the app is first turned on. Each
 * with the permissions of the apps on by then: what an app turned on later
 * allows is granted by someone (section 15). One the business has already, or
 * has a role of the same name as, is left as it is.
 */
class DefaultRoles
{
    public function __construct(
        private WorkspaceRoleRepository $roles,
    ) {}

    /** @return Collection<int, WorkspaceRole> the default templates and those of the apps on, as far as they were missing */
    public function addAll(Workspace $workspace): Collection
    {
        $families = WorkspaceApps::for($workspace)->permissionFamilies();

        return $this->add($workspace, [...array_keys(Permissions::TEMPLATES), ...Permissions::appTemplates($families)], $families);
    }

    /** @return Collection<int, WorkspaceRole> the role app $family brings, once it is missing - and none for an app that brings none */
    public function addFor(Workspace $workspace, string $family): Collection
    {
        return $this->add($workspace, Permissions::appTemplates([$family]), WorkspaceApps::for($workspace)->permissionFamilies());
    }

    private function add(Workspace $workspace, array $templates, array $families): Collection
    {
        return $this->roles->addTemplates($workspace, array_combine($templates, array_map(fn (string $template) => Permissions::roleFrom($template, $families), $templates)));
    }
}
