<?php

namespace App\Services\User\Workspaces;

use App\Models\Billing\Package;
use App\Models\User\Workspace;
use App\Services\Files\StorageUsage;
use App\Services\User\Apps\AppStops;
use App\Services\User\Apps\SyncAppsWithPackage;

/**
 * What moving a business to another plan would do (Doc 13 sections 13 and
 * 14), shown before the move: the apps the new plan turns off - or back to
 * their Lite edition - with what each turned off stops doing, as its Turn
 * off dialog says it (Doc 20 section 20.38 - Phase J5b), and the business's
 * users, locations and storage against the new plan's limits.
 *
 * Over a limit the move itself takes nothing away: the owner chooses the
 * users and locations that stay active - once the move is made
 * (OverLimitService), or while it waits (ComingLimitsService) - and over
 * storage the files stay while uploads stop.
 */
class PackageChangeImpact
{
    public function __construct(
        private SyncAppsWithPackage $sync,
        private PlanLimits $planLimits,
        private StorageUsage $storageUsage,
        private AppStops $stops,
    ) {}

    /**
     * @return array{direction: string, apps: list<array{name: string, lite: ?string, stops: list<string>}>, users: array, locations: array, storage: array}
     */
    public function of(Workspace $workspace, Package $to): array
    {
        $from = $workspace->package;

        return [
            'direction' => match (true) {
                $from === null || $to->rank > $from->rank => 'up',
                $to->rank < $from->rank                   => 'down',
                default                                   => 'same',
            },
            'apps'      => $this->apps($workspace, $to),
            ...$this->counts($workspace, $to),
        ];
    }

    /**
     * The limits of $to the business would be over, each used of its limit -
     * storage in bytes - those it would be within null; null within them all.
     *
     * @return array{users: ?array{used: int, limit: int}, locations: ?array{used: int, limit: int}, storage: ?array{used: int, limit: int}}|null
     */
    public function over(Workspace $workspace, Package $to): ?array
    {
        $over = array_map(
            fn (array $count) => $count['state'] === 'over' ? ['used' => $count['used'], 'limit' => $count['limit']] : null,
            $this->counts($workspace, $to),
        );

        return array_filter($over) ? $over : null;
    }

    /** @return array{users: array, locations: array, storage: array} what the business has of each limit of $to (PlanLimits::count) */
    private function counts(Workspace $workspace, Package $to): array
    {
        return [
            'users'     => PlanLimits::count($this->planLimits->users($workspace), $to->user_limit),
            'locations' => PlanLimits::count($this->planLimits->locations($workspace), $to->location_limit),
            'storage'   => PlanLimits::count($this->storageUsage->usedBytes($workspace), $to->storage_limit_mb === null ? null : $to->storage_limit_mb * 1024 * 1024),
        ];
    }

    /**
     * The apps $to turns off - or back to their Lite edition - each with what
     * it stops doing (Phase J5b): Subscriptions its active subscription
     * schedules, the full Sales app its quotations' answers.
     *
     * @return list<array{name: string, lite: ?string, stops: list<string>}>
     */
    public function apps(Workspace $workspace, Package $to): array
    {
        return array_map(fn (array $change) => [
            'name'  => $change['from']->name,
            'lite'  => $change['to']?->name,
            'stops' => $this->stops->for($workspace, $change['from']->family_key, $change['from']->edition, $change['to']?->edition),
        ], $this->sync->changes($workspace, $to));
    }
}
