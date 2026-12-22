<?php

namespace App\Repositories\User;

use App\Models\User\Contact;
use App\Models\User\LoyaltyEarningRule;
use App\Models\User\LoyaltyMembership;
use App\Models\User\LoyaltyProgramme;
use App\Models\User\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Doc 21 Phase F2a: loyalty memberships - a customer in a programme, with their points. */
class LoyaltyMembershipRepository
{
    public const PER_PAGE = 25;

    /** A status filter's value for every status, the closed included. */
    public const ANY_STATUS = 'any';

    private const PEOPLE = 'id,first_name,last_name';

    /**
     * A page of $workspace's memberships, the newest first: of programmes
     * seen at $filters['location_ids'] (every one for null), whose number or
     * customer's name has its search, of its programme, customer and tier, with its
     * status - the closed only when asked for, after those that stand.
     */
    public function list(Workspace $workspace, array $filters, int $page): LengthAwarePaginator
    {
        $search = $filters['search'] ?? null;
        $status = $filters['status'] ?? null;

        return $this->seen($filters['location_ids'])
            ->where('workspace_id', $workspace->id)
            ->when(filled($search), function (Builder $query) use ($search) {
                $like = '%'.addcslashes(trim($search), '%_\\').'%';

                $query->where(fn (Builder $query) => $query->where('number', 'like', $like)->orWhereHas('contact', fn (Builder $query) => $query->where('name', 'like', $like)));
            })
            ->when($filters['programme_id'] ?? null, fn (Builder $query, $id) => $query->where('programme_id', $id))
            ->when($filters['contact_id'] ?? null, fn (Builder $query, $id) => $query->where('contact_id', $id))
            ->when($filters['tier_id'] ?? null, fn (Builder $query, $id) => $query->where('tier_id', $id))
            ->when($status !== self::ANY_STATUS, fn (Builder $query) => $status
                ? $query->where('status', $status)
                : $query->where('status', '!=', LoyaltyMembership::CLOSED))
            ->with(['contact:id,name', 'programme:id,name,points_name', 'tier:id,name'])
            ->when($status === self::ANY_STATUS, fn (Builder $query) => $query->orderByRaw('CASE WHEN status = ? THEN 1 ELSE 0 END', [LoyaltyMembership::CLOSED]))
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE, ['*'], 'page', $page);
    }

    /** Membership $id of $workspace, of a programme seen at $locationIds (every one for null), with its customer, programme, who added it and the one it was merged into. */
    public function findFor(Workspace $workspace, int $id, ?array $locationIds): ?LoyaltyMembership
    {
        return $this->seen($locationIds)
            ->where('workspace_id', $workspace->id)
            ->with(['contact:id,name,email,phone', 'programme:id,name,points_name,status,expiry_months', 'tier:id,name', 'creator:'.self::PEOPLE, 'mergedInto:id,number'])
            ->find($id);
    }

    public function create(array $data): LoyaltyMembership
    {
        return LoyaltyMembership::create($data);
    }

    public function update(LoyaltyMembership $membership, array $data): void
    {
        $membership->update($data);
    }

    /** Doc 21 Phase G3a: $membership again, with its programme - not held. */
    public function withProgramme(LoyaltyMembership $membership): ?LoyaltyMembership
    {
        return LoyaltyMembership::query()->with(['programme', 'tier'])->find($membership->id);
    }

    /** $membership again, held until the transaction ends, with its programme. */
    public function locked(LoyaltyMembership $membership): ?LoyaltyMembership
    {
        return LoyaltyMembership::query()->lockForUpdate()->with(['programme', 'tier'])->find($membership->id);
    }

    /** Doc 21 Phase J5b: every membership of contact $contactId, held until the transaction ends, each with its programme and tier - the oldest first. */
    public function heldOf(int $contactId): Collection
    {
        return LoyaltyMembership::query()->where('contact_id', $contactId)->lockForUpdate()->with(['programme', 'tier'])->orderBy('id')->get();
    }

    /**
     * Doc 21 Phase J5b, as a subquery: the ids of $membership and of those
     * merged into it - whose entries it goes on from: the sales that gave them
     * points, its tiers' measures and its birthday.
     */
    public static function withMerged(LoyaltyMembership $membership): Builder
    {
        return LoyaltyMembership::query()->where(fn (Builder $query) => $query->where('id', $membership->id)->orWhere('merged_into_id', $membership->id))->select('id');
    }

    /** Doc 21 Phase J5b, as a subquery: the ids of the memberships whose ids $ids has - of one merged into another, that one's. */
    public static function current(Builder $ids): Builder
    {
        return LoyaltyMembership::query()->whereIn('id', $ids)->selectRaw('COALESCE(merged_into_id, id)');
    }

    /** $contact's membership of $programme that is not closed, if they have one. */
    public function openFor(LoyaltyProgramme $programme, Contact $contact): ?LoyaltyMembership
    {
        return LoyaltyMembership::query()
            ->where('programme_id', $programme->id)
            ->where('contact_id', $contact->id)
            ->where('status', '!=', LoyaltyMembership::CLOSED)
            ->first();
    }

    /** Whether $contact has a membership, of any status: it is not deleted then. */
    public function usesContact(Contact $contact): bool
    {
        return LoyaltyMembership::query()->where('contact_id', $contact->id)->exists();
    }

    /**
     * Up to $limit of $programme's active members whose birthday is in
     * $month and who have had no birthday points since $since (Y-m-d), the
     * longest members first - those of a membership merged into it counted
     * with it (Phase J5b).
     */
    public function birthdaysDue(LoyaltyProgramme $programme, int $month, string $since, int $limit): Collection
    {
        $given = fn (Builder $query) => $query->where('rule', LoyaltyEarningRule::BIRTHDAY)->whereDate('occurred_on', '>=', $since);

        return LoyaltyMembership::query()
            ->where('programme_id', $programme->id)
            ->where('status', LoyaltyMembership::ACTIVE)
            ->whereHas('contact', fn (Builder $query) => $query->where('birthday_month', $month))
            ->whereDoesntHave('entries', $given)
            ->whereDoesntHave('merged', fn (Builder $query) => $query->whereHas('entries', $given))
            ->orderBy('id')
            ->limit($limit)
            ->get();
    }

    /** $workspace's memberships that are not closed, and the points they hold: available and pending. */
    public function standing(Workspace $workspace): array
    {
        $row = LoyaltyMembership::query()
            ->where('workspace_id', $workspace->id)
            ->where('status', '!=', LoyaltyMembership::CLOSED)
            ->selectRaw('count(*) as members, coalesce(sum(available_points), 0) as available, coalesce(sum(pending_points), 0) as pending')
            ->first();

        return ['members' => (int) $row->members, 'available' => (int) $row->available, 'pending' => (int) $row->pending];
    }

    /**
     * Doc 21 Phase I3a: how many of $workspace's memberships are active now,
     * and how many joined from $from to $to (Y-m-d): of programmes seen at
     * $filters['location_ids'] (every one for null), of programme_id's alone
     * and customer group group_id's customers, with them.
     *
     * @return array{active: int, joined: int}
     */
    public function counted(Workspace $workspace, array $filters, string $from, string $to): array
    {
        $row = $this->seen($filters['location_ids'])
            ->where('workspace_id', $workspace->id)
            ->when($filters['programme_id'] ?? null, fn (Builder $query, $id) => $query->where('programme_id', (int) $id))
            ->when($filters['group_id'] ?? null, fn (Builder $query, $id) => $query->whereIn('contact_id', CustomerGroupRepository::contactsOf((int) $id)))
            ->toBase()
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS active', [LoyaltyMembership::ACTIVE])
            ->selectRaw('SUM(CASE WHEN joined_on >= ? AND joined_on < ? THEN 1 ELSE 0 END) AS joined', [$from, CarbonImmutable::parse($to)->addDay()->toDateString()])
            ->first();

        return ['active' => (int) $row->active, 'joined' => (int) $row->joined];
    }

    /** Memberships of programmes seen at $locationIds - every one for null. */
    private function seen(?array $locationIds): Builder
    {
        return LoyaltyMembership::query()->when($locationIds !== null, fn (Builder $query) => $query->whereHas('programme', fn (Builder $query) => $query->seenAt($locationIds)));
    }
}
