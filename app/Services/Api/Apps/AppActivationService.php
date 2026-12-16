<?php

namespace App\Services\Api\Apps;

use App\Models\Frontend\Application;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\Admin\AppRepository;
use App\Services\Api\Subscriptions\CustomerSubscriptionSettingService;
use App\Services\User\Apps\ActivateApp;
use App\Services\User\Apps\AppResumes;
use App\Services\User\Apps\DeactivateApp;
use App\Services\User\Apps\NavigationBuilder;
use App\Services\User\Apps\WorkspaceApps;
use Illuminate\Support\Facades\DB;

/**
 * Turning apps on and off from the Apps Center. Each answer says what
 * happened and carries the new navigation, so the sidebar updates without a
 * second request. Before an app goes on or off, what it will do is said:
 * what it stops (Doc 13 section 8), and what it resumes (Doc 20 section
 * 20.38 - Phase J5b).
 */
class AppActivationService
{
    public function __construct(
        protected AppRepository $appRepository,
        protected ActivateApp $activateApp,
        protected DeactivateApp $deactivateApp,
        protected NavigationBuilder $navigation,
        protected AppResumes $resumes,
        protected CustomerSubscriptionSettingService $subscriptionSettings,
    ) {}

    /**
     * On - Subscriptions, on again, with the billing periods it missed
     * invoiced as $missedInvoices says, when its dialog asked (Phase J5b):
     * only turning it on chooses that - on already, Settings do.
     *
     * @return array{message: string, navigation: array}
     */
    public function activate(Workspace $workspace, string $appKey, User $user, ?string $missedInvoices = null): array
    {
        $app      = $this->app($appKey);
        $off      = ! WorkspaceApps::for($workspace)->has($app->family_key);
        $replaced = DB::transaction(function () use ($workspace, $app, $user, $missedInvoices, $off): ?Application {
            $replaced = $this->activateApp->handle($workspace, $app, $user);

            if ($missedInvoices !== null && $off && $app->family_key === 'subscriptions') {
                $this->subscriptionSettings->catchUpAs($workspace, $missedInvoices);
            }

            return $replaced;
        });

        return [
            'message'    => $replaced ? "{$app->name} replaced {$replaced->name}." : "{$app->name} is on.",
            'navigation' => $this->navigation->for($workspace, $user),
        ];
    }

    /**
     * Off - with the apps that need it, when $withDependents (Doc 13 section 10).
     *
     * @return array{message: string, navigation: array}
     */
    public function deactivate(Workspace $workspace, string $appKey, User $user, bool $withDependents = false): array
    {
        $app      = $this->app($appKey);
        $others   = $withDependents ? $this->deactivateApp->impact($workspace, $app)['dependents'] : [];
        $fallback = $this->deactivateApp->handle($workspace, $app, $user, $withDependents);

        $message = $fallback ? "{$app->name} is off. {$fallback->name} is back." : "{$app->name} is off. Its records are kept.";

        return [
            'message'    => $others ? "{$message} Also off: ".implode(', ', $others).'.' : $message,
            'navigation' => $this->navigation->for($workspace, $user),
        ];
    }

    /** What turning the app off would do, said before it is done (Doc 13 section 8). */
    public function impact(Workspace $workspace, string $appKey): array
    {
        return $this->deactivateApp->impact($workspace, $this->app($appKey));
    }

    /** What turning the app on again would resume, said before it is done (Phase J5b). */
    public function activation(Workspace $workspace, string $appKey): array
    {
        return $this->resumes->for($workspace, $this->app($appKey));
    }

    /** By its key, listed or not: an app hidden from the catalog can still be turned off. */
    private function app(string $appKey): Application
    {
        $app = $this->appRepository->findByKey($appKey);

        abort_if($app === null, 404, 'App not found.');

        return $app;
    }
}
