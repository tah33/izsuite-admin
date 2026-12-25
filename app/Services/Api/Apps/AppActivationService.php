<?php

namespace App\Services\Api\Apps;

use App\Models\Frontend\Application;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\Admin\AppRepository;
use App\Services\Api\Loyalty\LoyaltyCouponService;
use App\Services\Api\Subscriptions\CustomerSubscriptionSettingService;
use App\Services\Shared\WorkspaceAccess;
use App\Services\User\Apps\ActivateApp;
use App\Services\User\Apps\AppResumes;
use App\Services\User\Apps\AppSetup;
use App\Services\User\Apps\DeactivateApp;
use App\Services\User\Apps\NavigationBuilder;
use App\Services\User\Apps\WorkspaceApps;
use App\Services\User\Workspaces\PlanLimits;
use Illuminate\Support\Facades\DB;

/**
 * Turning apps on and off from the Apps Center. Each answer says what
 * happened and carries the new navigation, so the sidebar updates without a
 * second request. Before an app goes on or off, what it will do is said:
 * what it stops (Doc 13 section 8), and what it needs (section 7) and
 * resumes (Doc 20 section 20.38 - Phase J5b). Loyalty may go with its active
 * coupons disabled, when asked (Doc 21 section 21.37 - Phase J5a).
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
        protected LoyaltyCouponService $coupons,
        protected WorkspaceAccess $access,
        protected AppSetup $setup,
        protected PlanLimits $planLimits,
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
     * Off - with the apps that need it, when $withDependents (Doc 13 section
     * 10), and, as Loyalty goes, with its active coupons disabled when
     * $disableCoupons (Doc 21 Phase J5a), by a role that manages them.
     *
     * @return array{message: string, navigation: array}
     */
    public function deactivate(Workspace $workspace, string $appKey, User $user, bool $withDependents = false, bool $disableCoupons = false): array
    {
        abort_if($disableCoupons && ! $this->managesCoupons($workspace, $user), 403, 'Your role does not allow disabling coupons.');

        $app    = $this->app($appKey);
        $others = $withDependents ? $this->deactivateApp->impact($workspace, $app)['dependents'] : [];

        [$fallback, $disabled] = DB::transaction(function () use ($workspace, $app, $user, $withDependents, $disableCoupons) {
            $on       = WorkspaceApps::for($workspace)->has('loyalty');
            $fallback = $this->deactivateApp->handle($workspace, $app, $user, $withDependents);
            $gone     = $on && ! WorkspaceApps::for($workspace)->has('loyalty');

            return [$fallback, $disableCoupons && $gone ? $this->coupons->disableAll($workspace, $user) : 0];
        });

        return [
            'message'    => implode(' ', array_filter([
                $fallback ? "{$app->name} is off. {$fallback->name} is back." : "{$app->name} is off. Its records are kept.",
                $others ? 'Also off: '.implode(', ', $others).'.' : null,
                $disabled > 0 ? "Coupons disabled: {$disabled}." : null,
            ])),
            'navigation' => $this->navigation->for($workspace, $user),
        ];
    }

    /**
     * What turning the app off would do, said before it is done (Doc 13
     * section 8) - with how many coupons can be disabled with it, as Loyalty
     * goes, for a role that manages them (Doc 21 Phase J5a).
     */
    public function impact(Workspace $workspace, string $appKey, User $user): array
    {
        $impact = $this->deactivateApp->impact($workspace, $this->app($appKey));

        return [
            ...$impact,
            'coupons' => in_array('loyalty', $impact['goes'], true) && $this->managesCoupons($workspace, $user) ? $this->coupons->standing($workspace) : 0,
        ];
    }

    /**
     * What turning the app on needs and would resume, said before it is done:
     * what is still to set up in it, and whether the business is over its
     * plan's users or locations, which holds it back (Doc 13 section 7).
     */
    public function activation(Workspace $workspace, string $appKey): array
    {
        $app = $this->app($appKey);

        return [
            ...$this->resumes->for($workspace, $app),
            'setup' => WorkspaceApps::for($workspace)->has($app->family_key) ? [] : $this->setup->left($workspace, $app->family_key),
            'over'  => $this->planLimits->over($workspace),
        ];
    }

    private function managesCoupons(Workspace $workspace, User $user): bool
    {
        return $this->access->allows($user, $workspace, 'loyalty.coupons.manage');
    }

    /** By its key, listed or not: an app hidden from the catalog can still be turned off. */
    private function app(string $appKey): Application
    {
        $app = $this->appRepository->findByKey($appKey);

        abort_if($app === null, 404, 'App not found.');

        return $app;
    }
}
