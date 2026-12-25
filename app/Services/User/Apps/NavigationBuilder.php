<?php

namespace App\Services\User\Apps;

use App\Enums\Edition;
use App\Enums\FileCollection;
use App\Models\Frontend\MenuItem;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Models\User\WorkspaceApp;
use App\Repositories\Admin\MenuItemRepository;
use App\Repositories\User\SalesSettingRepository;
use App\Repositories\User\WorkspaceFileRepository;
use App\Services\Files\FileStorage;
use App\Services\Shared\BusinessCalendar;
use App\Services\Shared\Features;
use App\Services\Shared\LocationAccess;
use App\Services\Shared\WorkspaceAccess;
use App\Services\User\Workspaces\BusinessStatusService;
use App\Support\FeatureCatalog;
use App\Support\Permissions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * The business sidebar for one user (GET /api/v1/navigation), and the state of
 * every app family the business has used. Nuxt draws it as it comes, with no
 * per-app code.
 *
 *   1. Core and bottom items (no family).
 *   2. One entry per active app family, named and placed by its app.
 *   3. Inside each, the family's items whose minimum edition the active edition
 *      covers.
 *   4. Less the items the user may not see, or whose Show if rule fails.
 *   5. Nested by parent_id.
 *
 * Cached under the business's nav_version and the catalog version, so a change
 * to either builds a fresh one - nothing is ever cleared by hand.
 */
class NavigationBuilder
{
    /**
     * A full edition's menu where it orders its pages otherwise than Lite: Sales
     * as Doc 16 section 16.3 lists it - Sales Lite keeps Doc 08's, Invoices
     * first - and CRM, which has one edition, as Doc 17 section 17.3 does. A
     * page not built yet is simply not there.
     */
    private const FULL_ORDER = [
        'sales' => [
            '/sales/overview', '/sales/quotations', '/sales/proformas', '/sales/orders', '/sales/deliveries', '/sales/invoices',
            '/sales/returns', '/sales/credit-notes', '/sales/payments', '/sales/price-lists', '/contacts?role=customer',
        ],
        'crm' => ['/crm/overview', '/crm/leads', '/crm/opportunities', '/crm/activities', '/crm/forecast', '/contacts?role=customer'],
    ];

    public function __construct(
        private ShowIfRules $rules,
        private MenuItemRepository $menuItems,
        private BusinessCalendar $calendar,
        private WorkspaceAccess $access,
        private LocationAccess $locationAccess,
        private WorkspaceFileRepository $workspaceFiles,
        private FileStorage $fileStorage,
        private BusinessStatusService $statuses,
        private Features $features,
        private SalesSettingRepository $salesSettings,
    ) {}

    /** @return array{start_as: string, deposit_percent: ?string, backorders: string} */
    private function salesChoices(Workspace $workspace): array
    {
        $settings = $this->salesSettings->forWorkspace($workspace);

        return [
            'start_as'        => $settings->new_sales_start_as,
            'deposit_percent' => $settings->deposit_percent === null ? null : (string) $settings->deposit_percent,
            'backorders'      => $settings->backorders,
        ];
    }

    public function for(?Workspace $workspace, User $user): array
    {
        $key = sprintf(
            'nav:%s:%d:%d:%s',
            $workspace?->id ?? 'none',
            $user->id,
            $workspace?->nav_version ?? 0,
            CatalogVersion::current(),
        );

        $navigation = Cache::remember($key, now()->addDay(), fn () => $this->build($workspace, $user));

        // The business's logo beside its name in the header (Doc 14 section 3).
        // It is read fresh, not cached: a new logo replaces the old file
        // without the business's nav_version going up.
        if ($workspace && $navigation['workspace']) {
            $navigation['workspace']['logo_url'] = $this->logoUrl($workspace);

            // Its status, read fresh too (Doc 15 section 15.6): null while Active.
            $navigation['workspace']['status'] = $this->statuses->forNavigation($workspace, $user);
        }

        // Where the user's new records start (Doc 12 section 20), fresh: another Primary, or a location turned off, counts at once.
        $navigation['default_location_id'] = $workspace ? $this->locationAccess->defaultFor($workspace) : null;

        // The features on for it (Doc 15 section 15.12), fresh: a flag switched off counts at once, and takes its pages out of the menu.
        $navigation['features'] = $workspace ? $this->features->for($workspace) : [];
        $navigation['menu']     = $this->withoutPages($navigation['menu'], $workspace ? FeatureCatalog::closedPages($navigation['features']) : []);

        return $navigation;
    }

    /** $menu's items - at any depth - less those that open one of $closed. */
    private function withoutPages(array $items, array $closed): array
    {
        if ($closed === []) {
            return $items;
        }

        $kept = array_filter($items, fn ($item) => ! is_array($item) || ! in_array($item['route'] ?? null, $closed, true));
        $kept = array_map(fn ($item) => is_array($item) ? $this->withoutPages($item, $closed) : $item, $kept);

        return array_is_list($items) ? array_values($kept) : $kept;
    }

    private function logoUrl(Workspace $workspace): ?string
    {
        $logo = $this->workspaceFiles->inCollection($workspace, FileCollection::Logo)->first();

        return $logo ? $this->fileStorage->url($logo, thumbnail: true) : null;
    }

    private function build(?Workspace $workspace, User $user): array
    {
        $apps    = $workspace ? WorkspaceApps::for($workspace) : null;
        $on      = $apps?->active() ?? collect();
        $granted = $workspace ? $this->access->granted($user, $workspace) : [];

        $items = $this->menuItems->activeOrdered()
            ->filter(fn (MenuItem $item) => $item->family_key === null
                || ($on->has($item->family_key)
                    && $on[$item->family_key]->app->edition->covers($item->min_edition ?? Edition::Lite)))
            ->filter(fn (MenuItem $item) => $this->userMay($granted, $item->permission_key))
            ->filter(fn (MenuItem $item) => ! $item->show_if || $this->rules->passes($item->show_if, $workspace));

        return [
            // The currencies and tax choice ride along, so every page knows what
            // to show prices in, which currencies an account may use (the base
            // one first), and whether tax fields belong on its forms.
            'workspace' => $workspace ? [
                'id'            => $workspace->id,
                'business_id'   => $workspace->businessId(),
                'name'          => $workspace->name,
                'package'       => $workspace->package ? [
                    'key'  => $workspace->package->key,
                    'name' => $workspace->package->name,
                ] : null,
                'base_currency'  => $workspace->base_currency,
                'currencies'     => $workspace->currencyCodes(),
                'tax_mode'        => $workspace->tax_mode,
                'withholding_tax' => (bool) $workspace->withholding_tax,
                'brands_enabled'  => (bool) $workspace->brands_enabled,
                'warranty_enabled' => (bool) $workspace->warranty_enabled,

                // How every page writes dates, times, numbers and rates (Doc 11 sections 5 and 7).
                'regional'        => [
                    'date_format'    => $workspace->date_format,
                    'time_format'    => $workspace->time_format,
                    'number_format'  => $workspace->number_format,
                    'timezone'       => $this->calendar->timezone($workspace),
                    'rate_precision' => $workspace->rate_precision,
                ],

                // Until it is, the business opens its setup wizard (Doc 11 section 3).
                'setup_completed' => $workspace->isSetUp(),

                // The full Sales app's choices pages act on (Doc 16 Phase H1): what New Sale opens,
                // a deposit's starting percentage and the backorder rule. Null on Sales Lite.
                'sales'           => $apps?->has('sales', Edition::Full) ? $this->salesChoices($workspace) : null,
            ] : null,

            // An object even when empty, so the client always gets a map.
            'apps' => (object) ($apps?->all()->map(fn (WorkspaceApp $row) => [
                'app_key'     => $row->app->app_key,
                'name'        => $row->app->name,
                'edition'     => $row->app->edition->value,
                'status'      => $row->status,
                'has_history' => true,
                'had_full'    => $apps->hadFull($row->family_key),
            ])->all() ?? []),

            // What the user may do here (Doc 12): "*" alone for the owner and
            // full access. Pages and buttons follow it; the API enforces it.
            'permissions' => $granted,

            // Whether they may use every location, or only those chosen for them (section 20).
            'all_locations' => $workspace === null || $this->access->locationsOf($user, $workspace) === null,

            'menu' => [
                'core'   => $this->tree($items->where('section', MenuItem::SECTION_CORE)),
                'apps'   => $this->appEntries($on, $items->where('section', MenuItem::SECTION_APPS), ! in_array(Permissions::ALL, $granted, true)),
                'bottom' => $this->tree($items->where('section', MenuItem::SECTION_BOTTOM)),
            ],
        ];
    }

    /** Whether someone holding $granted may see an item that needs $permission. */
    private function userMay(array $granted, ?string $permission): bool
    {
        return $permission === null || in_array(Permissions::ALL, $granted, true) || in_array($permission, $granted, true);
    }

    /**
     * One entry per active family, in the catalog's order, holding its items -
     * none, for a member whose role opens nothing of it ($pruneEmpty).
     */
    private function appEntries(Collection $on, Collection $items, bool $pruneEmpty): array
    {
        return $on
            ->sortBy(fn (WorkspaceApp $row) => [$row->app->sort_order, $row->app->name])
            ->map(fn (WorkspaceApp $row) => [
                'family'   => $row->family_key,
                'label'    => $row->app->name,
                'icon'     => $row->app->icon,
                'edition'  => $row->app->edition->value,
                'children' => $this->tree($this->inEditionOrder($items->where('family_key', $row->family_key), $row)),
            ])
            ->filter(fn (array $entry) => ! $pruneEmpty || $entry['children'] !== [])
            ->values()
            ->all();
    }

    /**
     * $items - a family's - in its full edition's own order where it has one
     * (FULL_ORDER), the rest after them as they come. The Lite edition keeps
     * the menu's order.
     */
    private function inEditionOrder(Collection $items, WorkspaceApp $row): Collection
    {
        $order = $row->app->edition === Edition::Full ? (self::FULL_ORDER[$row->family_key] ?? null) : null;

        if (! $order) {
            return $items;
        }

        return $items->sortBy(fn (MenuItem $item) => [array_search($item->route, $order, true) === false ? PHP_INT_MAX : array_search($item->route, $order, true), $item->sort_order]);
    }

    private function tree(Collection $items, ?int $parentId = null): array
    {
        return $items
            ->filter(fn (MenuItem $item) => $item->parent_id === $parentId)
            ->map(fn (MenuItem $item) => array_filter([
                'label'    => $item->label,
                'icon'     => $item->icon,
                'route'    => $item->route,
                'children' => $this->tree($items, $item->id) ?: null,
            ], fn ($value) => $value !== null))
            ->values()
            ->all();
    }
}
