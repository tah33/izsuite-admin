<?php

namespace App\Services\User\Apps;

use App\Events\AppActivated;
use App\Models\Frontend\Application;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Models\User\WorkspaceApp;
use App\Models\User\WorkspaceAppLog;
use App\Repositories\User\WorkspaceAppRepository;
use App\Repositories\User\WorkspaceRepository;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\WorkspaceAccess;
use App\Services\User\Workspaces\PlanLimits;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Turns an app on for a business, or replaces its family's Lite edition with
 * Full (Doc 01 sections 8 and 9) - by its owner, or a role with Manage Apps
 * (Doc 13 section 7).
 *
 * Never a second row for a family: if it has one, the edition changes in place
 * - the UNIQUE (workspace_id, family_key) key backs that up if two requests
 * race - and Full goes on using the records Lite made.
 *
 * What it still needs before its first use (AppSetup) does not hold it back:
 * it goes on, and says so until that is done.
 */
class ActivateApp
{
    public function __construct(
        private AppDependencies $dependencies,
        private WorkspaceAppRepository $workspaceApps,
        private WorkspaceRepository $workspaces,
        private WorkspaceAccess $access,
        private PlanLimits $planLimits,
    ) {}

    /**
     * @return Application|null the edition it replaced (Sales Lite, for Sales), if any
     */
    public function handle(Workspace $workspace, Application $app, User $by): ?Application
    {
        abort_unless($this->access->allows($by, $workspace, 'settings.apps'), 403, 'Your role does not allow turning apps on or off.');

        if (! $app->isAvailable()) {
            $this->refuse(match ($app->status) {
                Application::UNAVAILABLE => "{$app->name} is temporarily unavailable. Try again later.",
                Application::DEPRECATED  => "{$app->name} is deprecated: it can no longer be turned on.",
                Application::RETIRED     => "{$app->name} is retired.",
                default                  => "{$app->name} is not available yet.",
            });
        }

        abort_unless((bool) $workspace->package?->allows($app), 403, 'Your plan does not include this app.');

        // Doc 15 Phase E2: the countries it is offered in.
        if (! $app->offeredIn($this->workspaces->countryOf($workspace))) {
            $this->refuse("{$app->name} is not offered in your business's country.");
        }

        $apps = WorkspaceApps::for($workspace);
        $row  = $apps->row($app->family_key);

        // ...and the apps it cannot be on beside.
        $conflicts = $apps->active()->filter(fn (WorkspaceApp $other) => $other->app->conflictsWith($app))->map(fn (WorkspaceApp $other) => $other->app->name);

        if ($conflicts->isNotEmpty()) {
            $this->refuse("{$app->name} cannot be on beside ".$conflicts->implode(', ').'. Turn '.($conflicts->count() > 1 ? 'them' : 'it').' off first.');
        }

        if ($row?->isActive() && $row->app_id === $app->id) {
            ActivityLogService::skipForThisRequest();

            return null;
        }

        if ($row?->isActive() && $row->app->edition->rank() > $app->edition->rank()) {
            $this->refuse("{$row->app->name} is on, and already includes {$app->name}.");
        }

        $missing = $this->dependencies->missing($apps, $app);

        if ($missing->isNotEmpty()) {
            $this->refuse('Turn on first: '.$missing->implode(', ').'.');
        }

        // Doc 13 section 7: within its plan's users and locations first - its owner chooses who and what stays.
        if ($over = $this->planLimits->over($workspace)) {
            $this->refuse('Your business is over its plan: '.$this->tooMany($over).'. Bring it within the plan in Settings → Apps & Subscription first.');
        }

        $replaced = DB::transaction(function () use ($workspace, $app, $by): ?Application {
            $row = $this->workspaceApps->lockRow($workspace, $app->family_key);

            // The edition this one takes over from - Sales Lite, for Sales.
            $replaced = $row?->isActive() ? $row->app : null;

            $this->workspaceApps->saveForFamily($workspace, $app->family_key, [
                'app_id'         => $app->id,
                'status'         => WorkspaceApp::STATUS_ACTIVE,
                'activated_by'   => $by->id,
                'activated_at'   => now(),
                'deactivated_at' => null,
            ]);

            $this->workspaceApps->log($workspace, [
                'app_id'      => $app->id,
                'from_app_id' => $replaced?->id,
                'action'      => $replaced ? WorkspaceAppLog::REPLACED : WorkspaceAppLog::ACTIVATED,
                'user_id'     => $by->id,
            ]);

            $this->workspaces->bumpNavVersion($workspace);

            return $replaced;
        });

        ActivityLogService::record(
            'updated',
            $replaced ? "Upgraded {$replaced->name} to {$app->name}" : "Turned on {$app->name}",
            $workspace,
            ['app' => $app->app_key],
            $by,
        );

        AppActivated::dispatch($workspace, $app);

        return $replaced;
    }

    /** "5 users of 3, and 2 locations of 1" - what $over says the business has of its plan's limits. */
    private function tooMany(array $over): string
    {
        $over = array_filter($over);

        return implode(', and ', array_map(fn (string $what, array $count) => "{$count['used']} {$what} of {$count['limit']}", array_keys($over), $over));
    }

    private function refuse(string $message): never
    {
        throw ValidationException::withMessages(['app' => $message]);
    }
}
