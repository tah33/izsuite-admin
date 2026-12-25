<?php

namespace App\Services\Billing;

use App\Models\Billing\Package;
use App\Models\Billing\Promotion;
use App\Models\User\Workspace;
use App\Repositories\Billing\WorkspaceSubscriptionRepository;
use App\Repositories\User\WorkspaceRepository;

/**
 * The free trial a business would get with a plan (Doc 13 section 12): the
 * plan's own, in every country or in those the admin names, or the one a
 * promotion code gives - on any plan the code is for, the longer of the two.
 * One trial per business, of a plan it is not on already, and before a plan
 * is paid for: with a subscription that runs, moving up is paid at once.
 *
 * Its country is the one it is billed in; before it gives its billing
 * details, its own, from its profile. Not known, a trial kept to some
 * countries is not promised to it.
 */
class PlanTrials
{
    public function __construct(
        private WorkspaceSubscriptionRepository $subscriptions,
        private WorkspaceRepository $workspaces,
        private PlanAvailability $availability,
    ) {}

    /** The days of trial $workspace would get with $package - and promotion $promotion, when it uses one. 0: none. */
    public function daysFor(Package $package, Workspace $workspace, ?Promotion $promotion = null): int
    {
        return $this->days([$package], $workspace, $promotion)[$package->id];
    }

    /**
     * daysFor() each of $packages, the business read once.
     *
     * @param  iterable<Package>  $packages
     * @return array<int, int> package id => days
     */
    public function days(iterable $packages, Workspace $workspace, ?Promotion $promotion = null): array
    {
        $subscription = $this->subscriptions->for($workspace);
        $open         = ! $subscription?->trial_starts_on && ! $subscription?->isCurrent();
        $billing      = $open ? $this->availability->countryOf($workspace) : null;
        $country      = $open ? ($billing ?? $this->workspaces->countryOf($workspace)) : null;
        $days         = [];

        foreach ($packages as $package) {
            $given = $open && ! $package->isFree() && $package->id !== $workspace->package_id && ($billing === null || $package->offeredIn($billing));
            $own   = $package->trialIn($country) ? (int) $package->trial_days : 0;

            $days[$package->id] = $given ? max($own, (int) $promotion?->trial_days) : 0;
        }

        return $days;
    }

    /** Whether the business has had its one trial. */
    public function hadOne(Workspace $workspace): bool
    {
        return (bool) $this->subscriptions->for($workspace)?->trial_starts_on;
    }
}
