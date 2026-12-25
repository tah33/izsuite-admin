<?php

namespace App\Repositories\User;

use App\Models\User\Workspace;
use App\Models\User\WorkspaceRole;
use App\Support\Permissions;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as BaseCollection;

class WorkspaceRoleRepository
{
    /**
     * Business Owner and the other templates in their order - those its apps
     * brought after them - then the roles the business added by name, each
     * with how many members hold it.
     */
    public function getFor(Workspace $workspace): Collection
    {
        $order = [...array_keys(Permissions::TEMPLATES), ...array_keys(Permissions::APP_TEMPLATES)];

        return $workspace->roles()->withCount('members')->get()
            ->sortBy(fn (WorkspaceRole $role) => [
                $role->isTemplate() ? (int) array_search($role->template, $order, true) : count($order),
                mb_strtolower($role->name),
            ])
            ->values();
    }

    public function findFor(Workspace $workspace, int $id): ?WorkspaceRole
    {
        return $workspace->roles()->withCount('members')->find($id);
    }

    public function ownerRoleOf(Workspace $workspace): ?WorkspaceRole
    {
        return $this->templateOf($workspace, WorkspaceRole::OWNER);
    }

    /** The business's role made from default template $template ("administrator"). */
    public function templateOf(Workspace $workspace, string $template): ?WorkspaceRole
    {
        return $workspace->roles()->where('template', $template)->first();
    }

    /** Made through the business, so its workspace is never read from $data. */
    public function create(Workspace $workspace, array $data): WorkspaceRole
    {
        return $workspace->roles()->create($data);
    }

    public function update(WorkspaceRole $role, array $data): WorkspaceRole
    {
        $role->update($data);

        return $role;
    }

    public function delete(WorkspaceRole $role): void
    {
        $role->delete();
    }

    public function nameTaken(Workspace $workspace, string $name, ?int $exceptId = null): bool
    {
        return $workspace->roles()->where('name', $name)->when($exceptId, fn ($query) => $query->whereKeyNot($exceptId))->exists();
    }

    /**
     * Each of $templates (Doc 12 section 11) the business does not have yet,
     * made with the data given for it. A name it uses for a role of its own
     * stays that role's.
     *
     * @param  array<string, array<string, mixed>>  $templates  by template key
     * @return BaseCollection<int, WorkspaceRole> those made
     */
    public function addTemplates(Workspace $workspace, array $templates): BaseCollection
    {
        $made = collect();

        foreach ($templates as $template => $data) {
            if (! $this->templateOf($workspace, $template) && ! $this->nameTaken($workspace, $data['name'])) {
                $made->push($this->create($workspace, ['template' => $template, ...$data]));
            }
        }

        return $made;
    }
}
