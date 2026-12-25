<?php

namespace App\Repositories\User;

use App\Models\Billing\Package;
use App\Models\Billing\PackageVersion;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Models\User\WorkspaceApp;
use App\Models\User\WorkspaceMember;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;

class WorkspaceRepository
{
    /**
     * What a workspace comes back with - its plan - and only the columns the
     * response shows, so each row can show it without a query of its own.
     */
    private const RELATIONS = ['package:id,key,name'];

    /**
     * What goes before the rest of a deleted business, in this order. Each of
     * these tables holds on to other records of the business - a register to
     * its location, an order to its customer - so that nobody deletes those
     * alone, and MySQL asks that of every row, also while they all go. What is
     * under them, such as their lines, goes with them. DeleteBusinessTest says
     * when a new table belongs here.
     */
    public const GOES_FIRST = [
        'pos_returns', 'pos_cash_movements', 'pos_held_orders', 'pos_orders', 'pos_sessions', 'pos_registers',
        'sales_returns', 'sales_deliveries',
        'ecommerce_refunds', 'ecommerce_orders', 'storefronts',
        'customer_subscription_payment_reports', 'customer_usage_records', 'customer_subscription_changes',
        'customer_subscription_periods', 'customer_subscriptions', 'customer_plans',
        'crm_activities', 'crm_opportunities', 'marketing_consents',
        'loyalty_point_entries', 'loyalty_tier_changes', 'loyalty_memberships',
        'workspace_members',
    ];

    /**
     * Alphabetical, with the id as tie-breaker so two workspaces sharing a name
     * always come back in the same order.
     */
    public function getForUser(User $user): Collection
    {
        return Workspace::with(self::RELATIONS)->where('user_id', $user->id)->orderBy('name')->orderBy('id')->get();
    }

    /** getForUser(), with the businesses $user is an active member of as well (Doc 12 section 4). */
    public function getOpenTo(User $user): Collection
    {
        return $this->openTo($user)->with(self::RELATIONS)->orderBy('name')->orderBy('id')->get();
    }

    /**
     * Makes $owner the account the business belongs to (Doc 12 section 9) -
     * and the rows that hang off its owner's account, so that account being
     * closed later never takes them along.
     */
    public function reassignOwner(Workspace $workspace, User $owner): void
    {
        Workspace::whereKey($workspace->id)->update(['user_id' => $owner->id]);

        foreach (['locations', 'business_settings', 'user_staff'] as $table) {
            DB::table($table)->where('workspace_id', $workspace->id)->update(['user_id' => $owner->id]);
        }

        $workspace->user_id = $owner->id;
    }

    /** Any business, by its id - for a payment provider's notification, which names the business it is for. */
    public function find(int $id): ?Workspace
    {
        return Workspace::find($id);
    }

    /**
     * Scoped to the owner: another account's id finds nothing, so callers
     * cannot tell "not yours" from "does not exist". $lock keeps the business
     * as it is, and anything from being added to it, until the transaction ends.
     */
    public function findForUser(User $user, int $id, bool $lock = false): ?Workspace
    {
        return Workspace::with(self::RELATIONS)->where('user_id', $user->id)->when($lock, fn (Builder $query) => $query->lockForUpdate())->find($id);
    }

    public function create(User $user, array $data): Workspace
    {
        return $user->workspaces()->create($data)->load(self::RELATIONS);
    }

    /**
     * The owner's workspace matching $attributes, made from them if there is none
     * yet - for something that may run twice and must still leave only one.
     */
    public function firstOrCreateForUser(User $user, array $attributes): Workspace
    {
        return $user->workspaces()->firstOrCreate($attributes);
    }

    /**
     * The account's first workspace - the one registration made, and the one
     * the API answers for when no business is picked.
     */
    public function oldestForUser(User $user): ?Workspace
    {
        return Workspace::where('user_id', $user->id)->orderBy('id')->first();
    }

    /**
     * oldestForUser(), with the plan - the business a request answers for when
     * none is picked. Owning none, the oldest the account is an active member of.
     */
    public function oldestForUserWithPackage(User $user): ?Workspace
    {
        return Workspace::where('user_id', $user->id)->with('package')->orderBy('id')->first()
            ?? $this->openTo($user)->with('package')->orderBy('id')->first();
    }

    /** One the account owns or is an active member of (Doc 12 section 4), with its plan - the business a request picked. */
    public function findForUserWithPackage(User $user, int $id): ?Workspace
    {
        return $this->openTo($user)->with('package')->find($id);
    }

    /** The businesses $user owns, and those they are an active member of. */
    private function openTo(User $user): Builder
    {
        return Workspace::where(fn (Builder $query) => $query
            ->where('user_id', $user->id)
            ->orWhereHas('members', fn (Builder $members) => $members->where('user_id', $user->id)->where('status', WorkspaceMember::ACTIVE)));
    }

    public function update(Workspace $workspace, array $data): Workspace
    {
        $workspace->update($data);

        // Reloaded, not just returned: the app it was fetched with may be one it
        // no longer has.
        return $workspace->load(self::RELATIONS);
    }

    /** Sets $attributes, fillable or not, and saves - the instance keeps its changes for reading. */
    public function forceUpdate(Workspace $workspace, array $attributes): void
    {
        $workspace->forceFill($attributes)->save();
    }

    /** The business with everything it has, for a transaction: a part of it alone is never left. */
    public function delete(Workspace $workspace): void
    {
        foreach (self::GOES_FIRST as $table) {
            DB::table($table)->where('workspace_id', $workspace->id)->delete();
        }

        // The rest goes with its row: the database cascades.
        $workspace->delete();
    }

    /** The email address of the account that owns the business. */
    public function ownerEmail(Workspace $workspace): ?string
    {
        return $workspace->user()->value('email');
    }

    /** How many of the account's businesses are on the plan $packageId. */
    public function countForUserOnPackage(User $user, int $packageId): int
    {
        return Workspace::where('user_id', $user->id)->where('package_id', $packageId)->count();
    }

    /** Any business, with its plan - for the admin panel. */
    public function findWithPackageOrFail(int $id): Workspace
    {
        return Workspace::with('package')->findOrFail($id);
    }

    /** Any business, with its plan and its owner's account - for the admin's review of a plan move. */
    public function findWithOwnerOrFail(int $id): Workspace
    {
        return Workspace::with(['package', 'user'])->findOrFail($id);
    }

    /** Every business with its plan - its whole row: its limits are read from it - a hundred at a time, for a check run over them all. */
    public function lazyWithPackage(): LazyCollection
    {
        return Workspace::with('package')->lazyById(100);
    }

    /** The business's plan, read afresh rather than from the loaded relation. */
    public function packageOf(Workspace $workspace): ?Package
    {
        return $workspace->package()->first();
    }

    /** On another plan, that plan's terms as they stand; on the same one, the version it is held to stays (Doc 15 Phase E3b). */
    public function setPackage(Workspace $workspace, Package $package): void
    {
        if ($workspace->package_id !== $package->id) {
            $workspace->packageVersion()->dissociate();
        }

        $workspace->package()->associate($package)->save();
    }

    /** The plan terms $workspace is held to, read afresh (Workspace::terms()). */
    public function termsOf(Workspace $workspace): Package|PackageVersion|null
    {
        return Workspace::query()->with(['package', 'packageVersion'])->find($workspace->id)?->terms();
    }

    /** Its sidebar changed: a new version, so the cached one is not used again. */
    public function bumpNavVersion(Workspace $workspace): void
    {
        $workspace->increment('nav_version');
    }

    /** Its country, from its profile (a code): which apps it is offered (Doc 15 Phase E2). */
    public function countryOf(Workspace $workspace): ?string
    {
        return $workspace->businessSetting()->value('country');
    }

    /** Every business with $appId on: a new nav version each, as their sidebars change (Doc 15 Phase E2). */
    public function bumpNavVersionsOfApp(int $appId): void
    {
        Workspace::whereIn('id', WorkspaceApp::query()->select('workspace_id')->where('app_id', $appId))->increment('nav_version');
    }
}
