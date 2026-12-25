<?php

namespace App\Services\Api\Workspaces;

use App\Models\User\Import;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\ImportRepository;
use App\Repositories\User\WorkspaceFileRepository;
use App\Repositories\User\WorkspaceRepository;
use App\Services\Admin\Privacy\LegalHoldService;
use App\Services\Files\FileStorage;
use App\Services\Shared\ActivityLogService;
use App\Services\User\Workspaces\PlanLimits;
use App\Services\User\Workspaces\SetUpNewWorkspace;
use App\Support\SupportAccess;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class WorkspaceService
{
    public function __construct(
        protected WorkspaceRepository $workspaceRepository,
        protected FileStorage $fileStorage,
        protected SetUpNewWorkspace $setUpNewWorkspace,
        protected WorkspaceFileRepository $workspaceFileRepository,
        protected ImportRepository $importRepository,
        protected PlanLimits $planLimits,
        protected LegalHoldService $legalHolds,
    ) {}

    /** The businesses $user owns, and those they are an active member of - for the top bar to pick from. */
    public function list(User $user): Collection
    {
        $workspaces = $this->workspaceRepository->getOpenTo($user);

        // A support session sees the one business it is for (Doc 15 section 15.22).
        $session = SupportAccess::current();

        return $session ? $workspaces->where('id', $session->workspace_id)->values() : $workspaces;
    }

    /**
     * A business added here starts the way registration starts the first one:
     * on Billing Starter, with its Main Location, and its owner as its first user.
     * All of it is made together or not at all, so a business never exists
     * without them. An account may own only so many on Billing Starter (see
     * PlanLimits).
     */
    public function create(User $user, array $data): Workspace
    {
        $this->planLimits->ensureCanAddBusiness($user);

        return DB::transaction(function () use ($user, $data): Workspace {
            $workspace = $this->workspaceRepository->create($user, $data);

            // Each write is logged here, by name, so LogApiWriteActivity does not
            // add its own vaguer "POST api/v1/workspaces" entry for the same request.
            ActivityLogService::record('created', "Added workspace {$this->quoted($workspace)}", $workspace, ['source' => 'api']);

            $this->setUpNewWorkspace->handle($workspace, $user, 'api');

            return $workspace;
        });
    }

    public function update(User $user, int $id, array $data): Workspace
    {
        $workspace = $this->findOwned($user, $id);

        $this->workspaceRepository->update($workspace, $data);

        ActivityLogService::record('updated', "Updated workspace {$this->quoted($workspace)}", $workspace, [
            'source' => 'api',
            // nav_version goes up with a rename - bookkeeping, not something the user changed.
            'fields' => array_keys(array_diff_key($workspace->getChanges(), ['updated_at' => true, 'nav_version' => true])),
        ]);

        return $workspace;
    }

    /**
     * The business and everything it has, whichever apps it used - all of it or
     * nothing. It is locked first, so that nothing is added to it while it goes.
     */
    public function delete(User $user, int $id): void
    {
        DB::transaction(function () use ($user, $id): void {
            $workspace = $this->findOwned($user, $id, lock: true);

            // A legal hold keeps everything of the business (Doc 15 Phase G2).
            abort_if($this->legalHolds->isHeld($workspace), 403, LegalHoldService::REFUSAL);

            // Its rows take no stored file with them. Those are named while the rows
            // are still there, and removed once this is committed: its own files,
            // and those of imports that still wait.
            $this->fileStorage->forgetLater(
                $this->workspaceFileRepository->lazyAll($workspace->id),
                array_map(fn (string $path) => [Import::DISK, $path], $this->importRepository->filesOf($workspace)),
            );

            $this->workspaceRepository->delete($workspace);

            ActivityLogService::record('deleted', "Deleted workspace {$this->quoted($workspace)}", $workspace, ['source' => 'api']);
        });
    }

    /**
     * A workspace that is someone else's answers exactly like one that does not
     * exist. Aborting with our own message also keeps Laravel's default out of
     * the response - "No query results for model [App\Models\User\Workspace]" -
     * which names an internal class.
     */
    private function findOwned(User $user, int $id, bool $lock = false): Workspace
    {
        return $this->workspaceRepository->findForUser($user, $id, $lock)
            ?? abort(404, 'Workspace not found.');
    }

    /**
     * The name, in quotes, for an activity log description.
     *
     * activity_logs.description is a 255-character column and a workspace name
     * may be as long as 255 itself, so the name is cut down: left whole, a
     * valid long name would make the log insert fail after the workspace was
     * already saved, and the request would answer 500 for a write that worked.
     */
    private function quoted(Workspace $workspace): string
    {
        return '"'.Str::limit($workspace->name, 100).'"';
    }
}
