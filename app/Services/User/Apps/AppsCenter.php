<?php

namespace App\Services\User\Apps;

use App\Models\Billing\Package;
use App\Models\Billing\WorkspaceSubscription;
use App\Models\Frontend\AppCategory;
use App\Models\Frontend\Application;
use App\Models\Frontend\MenuItem;
use App\Models\User\Workspace;
use App\Models\User\WorkspaceApp;
use App\Repositories\Admin\AppCategoryRepository;
use App\Repositories\Admin\AppRepository;
use App\Repositories\Admin\MenuItemRepository;
use App\Repositories\Billing\PackageRepository;
use App\Repositories\Billing\WorkspaceSubscriptionRepository;
use App\Repositories\User\WorkspaceAppRepository;
use App\Repositories\User\WorkspaceRepository;
use App\Services\Billing\PlanTrials;
use App\Services\Reports\ReportCatalog;
use App\Support\Countries;
use App\Support\Permissions;
use Illuminate\Support\Collection;

/**
 * The Apps Center for one business (GET /api/v1/apps-center): every listed app
 * family by category, with the state of each edition and the plan it needs
 * (Doc 13 section 5). Laravel works the states out; Nuxt only renders them.
 *
 *   active            this edition is on                      → Turn off
 *   available         in the plan, family off                 → Turn on
 *   upgrade           in the plan, a lower edition is on      → Upgrade (replaces it)
 *   included          a higher edition of the family is on    → nothing to do
 *   needs_apps        something it needs is off               → turn those on first
 *   upgrade_required  not in this business's plan             → see plans
 *   suspended         went off as its plan was not paid for   → subscribe again
 *   coming_soon       listed but not available yet
 *
 * One not in the plan says the free trial its plan would start with, if any
 * (PlanTrials); an app on that is not ready to use yet needs its setup.
 *
 * An app's own page (GET /api/v1/apps-center/{family}, section 6) adds its
 * full description and features, the countries it is offered in, its setup
 * step by step (AppSetup), and what it brings: sidebar pages, reports and
 * permissions - read from the code that makes them, so they cannot drift.
 */
class AppsCenter
{
    /** @var array<int, Package> app id => the lowest plan that includes it */
    private array $lowest = [];

    /** @var array<int, int> plan id => the days of trial the business would get with it */
    private array $trialDays = [];

    /** @var list<int> the editions that went off as the business's plan was not paid for */
    private array $suspended = [];

    /** @var array<int, ?string> business id => its country */
    private array $countries = [];

    public function __construct(
        private AppDependencies $dependencies,
        private DeactivateApp $deactivate,
        private AppRepository $catalog,
        private AppCategoryRepository $categories,
        private PackageRepository $packages,
        private MenuItemRepository $menu,
        private WorkspaceRepository $workspaces,
        private AppSetup $setup,
        private PlanTrials $trials,
        private WorkspaceSubscriptionRepository $subscriptions,
        private WorkspaceAppRepository $workspaceApps,
    ) {}

    public function for(Workspace $workspace): array
    {
        $this->readPlans($workspace);

        $apps     = WorkspaceApps::for($workspace);
        $families = $this->catalog->activeWithDependencies()->groupBy('family_key');

        return [
            'workspace' => [
                'id'      => $workspace->id,
                'name'    => $workspace->name,
                'package' => $workspace->package ? [
                    'key'  => $workspace->package->key,
                    'name' => $workspace->package->name,
                ] : null,
            ],
            'categories' => $this->categories->activeInOrder()
                ->map(fn (AppCategory $category) => [
                    'id'       => $category->id,
                    'name'     => $category->name,
                    'icon'     => $category->icon,
                    'families' => $families
                        ->filter(fn (Collection $editions) => $this->primary($editions)->category_id === $category->id)
                        ->sortBy(fn (Collection $editions) => [$this->primary($editions)->sort_order, $this->primary($editions)->name])
                        ->map(fn (Collection $editions, string $family) => $this->family($workspace, $apps, $family, $editions))
                        ->values()
                        ->all(),
                ])
                ->filter(fn (array $category) => $category['families'] !== [])
                ->values()
                ->all(),
        ];
    }

    /** One app family's own page - 404 for one that is not listed. */
    public function details(Workspace $workspace, string $family): array
    {
        $this->readPlans($workspace);

        $catalog  = $this->catalog->activeWithDependencies();
        $editions = $catalog->where('family_key', $family);

        abort_if($editions->isEmpty(), 404, 'There is no such app.');

        $apps    = WorkspaceApps::for($workspace);
        $primary = $this->primary($editions);
        $row     = $apps->row($family);
        $on      = $row?->isActive() ? $row->app : null;

        return [
            ...$this->family($workspace, $apps, $family, $editions),
            'category'    => $primary->category?->name,
            'support_url' => $editions->pluck('support_url')->filter()->first(),
            'editions'    => $editions
                ->sortBy(fn (Application $app) => $app->edition->rank())
                ->map(fn (Application $app) => [
                    ...$this->edition($workspace, $apps, $app, $on),
                    'description'      => $app->description,
                    'long_description' => $app->long_description,
                    'features'         => $app->features ?? [],
                    // The countries it is offered in: none named, every one.
                    'countries'        => Countries::names($app->countries),
                ])
                ->values()
                ->all(),
            // What it needs before its first use, each step done or not (section 7).
            'setup'       => $this->setup->steps($workspace, $family),
            // Doc 21 Phase J5a: with where each is, for the links to an app's records while it is off.
            'pages'       => $this->menu->pagesOf($family)->map(fn (MenuItem $item) => ['label' => $item->label, 'edition' => $item->min_edition?->value, 'route' => $item->route])->values()->all(),
            'reports'     => ReportCatalog::namesFor($family),
            'permissions' => Permissions::groupLabelsOf($family),
            // Other apps that need this one on (catalog-wide).
            'needed_by'   => $catalog
                ->filter(fn (Application $app) => $app->family_key !== $family && $app->dependencies->contains('requires_family', $family))
                ->groupBy('family_key')
                ->map(fn (Collection $group) => $this->primary($group)->name)
                ->values()
                ->all(),
        ];
    }

    /** The plans, once for every edition: the lowest with each, the trial each would start with, and what went off as the business's own was not paid for. */
    private function readPlans(Workspace $workspace): void
    {
        $this->lowest    = $this->packages->lowestPlans();
        $this->trialDays = $this->trials->days(collect($this->lowest)->unique('id'), $workspace);

        $subscription    = $this->subscriptions->for($workspace);
        // From the day before the plan ended: that day is the business's own, the log's hours are UTC.
        $this->suspended = $subscription?->endedAs() === WorkspaceSubscription::SUSPENDED
            ? $this->workspaceApps->turnedOffByPlan($workspace, $subscription->left_on->copy()->subDay())
            : [];
    }

    /** $workspace's country, from its profile - which apps it is offered (Doc 15 Phase E2). */
    private function countryOf(Workspace $workspace): ?string
    {
        return $this->countries[$workspace->id] ??= $this->workspaces->countryOf($workspace);
    }

    /** The edition that names the family's card: Full, else the only one. */
    private function primary(Collection $editions): Application
    {
        return Application::primaryOf($editions);
    }

    private function family(Workspace $workspace, WorkspaceApps $apps, string $family, Collection $editions): array
    {
        $primary = $this->primary($editions);
        $row     = $apps->row($family);
        $on      = $row?->isActive() ? $row->app : null;

        return [
            'family_key'  => $family,
            'name'        => $primary->name,
            'icon'        => $primary->icon,
            'description' => $on?->description ?: $primary->description,
            'active'      => $on ? ['app_key' => $on->app_key, 'name' => $on->name, 'edition' => $on->edition->value] : null,
            'has_history' => $row !== null,
            // On, and not ready to use yet (section 6: Setup Required).
            'needs_setup' => $on !== null && $this->setup->left($workspace, $family) !== [],
            'editions'    => $editions
                ->sortBy(fn (Application $app) => $app->edition->rank())
                ->map(fn (Application $app) => $this->edition($workspace, $apps, $app, $on))
                ->values()
                ->all(),
        ];
    }

    private function edition(Workspace $workspace, WorkspaceApps $apps, Application $app, ?Application $on): array
    {
        $missing   = $this->dependencies->missing($apps, $app);
        // Apps on that it cannot be on beside (Doc 15 Phase E2): another family naming it, or named by it.
        $conflicts = $apps->active()->filter(fn (WorkspaceApp $row) => $row->app->conflictsWith($app))->map(fn (WorkspaceApp $row) => $row->app->name)->values();

        // An edition on stays on, whatever its catalog status since (Doc 15 section 15.10).
        $state = match (true) {
            $on?->id === $app->id                                         => 'active',
            $on !== null && $on->edition->rank() > $app->edition->rank() => 'included',
            $app->status === Application::COMING_SOON                     => 'coming_soon',
            $app->status === Application::UNAVAILABLE                     => 'unavailable',
            $app->status === Application::DEPRECATED                      => 'deprecated',
            ! $app->offeredIn($this->countryOf($workspace))               => 'not_offered',
            ! $workspace->package?->allows($app)                          => in_array($app->id, $this->suspended, true) ? 'suspended' : 'upgrade_required',
            $conflicts->isNotEmpty()                                      => 'conflicts',
            $missing->isNotEmpty()                                        => 'needs_apps',
            $on !== null                                                  => 'upgrade',
            default                                                       => 'available',
        };

        $result = [
            'app_key'         => $app->app_key,
            'name'            => $app->name,
            'edition'         => $app->edition->value,
            'edition_label'   => $app->editionLabel(),
            'state'           => $state,
            // Its catalog status - an edition on that is deprecated says so - and its release.
            'status'          => $app->status,
            'release_version' => $app->release_version,
            'package'         => ($this->lowest[$app->id] ?? null)?->name,
            'requires'        => $app->dependencies
                ->map(fn ($need) => $this->dependencies->familyName($need->requires_family, $need->min_edition))
                ->values()
                ->all(),
            'missing'         => $state === 'needs_apps' ? $missing->all() : [],
            'conflicts_with'  => $state === 'conflicts' ? $conflicts->all() : [],
        ];

        if ($state === 'upgrade') {
            $result['replaces'] = $on->name;
        }

        // Not in its plan: the free trial of the one that has it, where the business may have one (section 12).
        if (in_array($state, ['upgrade_required', 'suspended'], true)) {
            $result['trial_days'] = $this->trialDays[($this->lowest[$app->id] ?? null)?->id] ?? 0;
        }

        // What turning it off would do, so the client can say so before asking.
        if ($state === 'active') {
            $fallback = $this->deactivate->fallbackFor($workspace, $app);

            $result['falls_back_to'] = $fallback?->name;
            $result['required_by']   = $this->dependencies->brokenBy($apps, $app->family_key, $fallback?->edition)->all();
        }

        return $result;
    }
}
