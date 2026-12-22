<?php

namespace App\Repositories\User;

use App\Models\User\Audience;
use App\Models\User\CatalogCollection;
use App\Models\User\CatalogProduct;
use App\Models\User\Contact;
use App\Models\User\CustomerGroup;
use App\Models\User\LoyaltyCoupon;
use App\Models\User\LoyaltyProgramme;
use App\Models\User\MarketingJourney;
use App\Models\User\PriceList;
use App\Models\User\Workspace;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Customer groups and the contacts in them (Doc 21 Phase B1). */
class CustomerGroupRepository
{
    private const MEMBERS = 'customer_group_contacts';

    /** The business's groups by name, each with how many contacts are in it - those matching $search only. */
    public function list(Workspace $workspace, ?string $search): Collection
    {
        return CustomerGroup::query()
            ->where('workspace_id', $workspace->id)
            ->when(filled($search), fn ($query) => $query->where('name', 'like', '%'.addcslashes(trim($search), '%_\\').'%'))
            ->withCount('contacts as members_count')
            ->orderBy('name')
            ->get();
    }

    /** Group $id of the business, with how many contacts are in it. */
    public function findFor(Workspace $workspace, int $id): ?CustomerGroup
    {
        return CustomerGroup::query()->where('workspace_id', $workspace->id)->withCount('contacts as members_count')->find($id);
    }

    /** Whether another of the business's groups has $name, whatever its case. */
    public function nameTaken(Workspace $workspace, string $name, ?int $except = null): bool
    {
        return CustomerGroup::query()
            ->where('workspace_id', $workspace->id)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except))
            ->exists();
    }

    /** Doc 21 Phase I3a: the business's groups, by name, to narrow figures to one. */
    public function choices(Workspace $workspace): Collection
    {
        return CustomerGroup::query()->where('workspace_id', $workspace->id)->orderBy('name')->orderBy('id')->get(['id', 'name']);
    }

    /** Doc 21 Phase I3a: the ids of the contacts in group $id now, as a subquery for whereIn(). */
    public static function contactsOf(int $id): Builder
    {
        return DB::table(self::MEMBERS)->select('contact_id')->where('customer_group_id', $id);
    }

    /** Doc 21 Phase K1: the ids of the groups contact $contactId is in now, as a subquery for whereIn(). */
    public static function groupsWith(int $contactId): Builder
    {
        return DB::table(self::MEMBERS)->select('customer_group_id')->where('contact_id', $contactId);
    }

    /**
     * Doc 21 Phase K1: how many of the business's records choose their
     * customers by $group - (Phase K2) the online store's products and
     * collections among them - those done with left out: a programme ended, a
     * journey completed, either archived, or a product.
     *
     * @return array{price_lists: int, products: int, collections: int, programmes: int, coupons: int, audiences: int, journeys: int}
     */
    public function uses(CustomerGroup $group): array
    {
        $for = fn (string $model) => $model::query()->where('workspace_id', $group->workspace_id)->whereHas('groups', fn ($groups) => $groups->whereKey($group->id));

        return [
            'price_lists' => $for(PriceList::class)->count(),
            'products'    => $for(CatalogProduct::class)->where('status', '!=', CatalogProduct::ARCHIVED)->count(),
            'collections' => $for(CatalogCollection::class)->count(),
            'programmes'  => $for(LoyaltyProgramme::class)->whereNotIn('status', [LoyaltyProgramme::ENDED, LoyaltyProgramme::ARCHIVED])->count(),
            'coupons'     => $for(LoyaltyCoupon::class)->count(),
            'audiences'   => Audience::query()->where('workspace_id', $group->workspace_id)->where('type', Audience::DYNAMIC)->whereJsonContains('filters->customer_group_ids', $group->id)->count(),
            'journeys'    => MarketingJourney::query()->where('workspace_id', $group->workspace_id)
                ->whereNotIn('status', [MarketingJourney::COMPLETED, MarketingJourney::ARCHIVED])
                ->whereHas('steps', fn ($steps) => $steps->where('customer_group_id', $group->id))->count(),
        ];
    }

    public function create(array $data): CustomerGroup
    {
        return CustomerGroup::query()->create($data);
    }

    public function update(CustomerGroup $group, array $data): CustomerGroup
    {
        $group->update($data);

        return $group;
    }

    /** The group gone, and its places with it: its contacts stay as they are. */
    public function delete(CustomerGroup $group): void
    {
        DB::table(self::MEMBERS)->where('customer_group_id', $group->id)->delete();
        $group->delete();
    }

    /**
     * A page of the group's contacts by name, archived ones too, each with
     * when it was added - those whose name, e-mail or phone has $search.
     */
    public function members(CustomerGroup $group, ?string $search, int $page): LengthAwarePaginator
    {
        $search = filled($search) ? '%'.addcslashes(trim($search), '%_\\').'%' : null;

        return Contact::query()
            ->join(self::MEMBERS, self::MEMBERS.'.contact_id', '=', 'contacts.id')
            ->where(self::MEMBERS.'.customer_group_id', $group->id)
            ->when($search, fn ($query) => $query->where(fn ($match) => $match
                ->where('contacts.name', 'like', $search)
                ->orWhere('contacts.email', 'like', $search)
                ->orWhere('contacts.phone', 'like', $search)))
            ->orderBy('contacts.name')
            ->orderBy('contacts.id')
            ->select(['contacts.id', 'contacts.name', 'contacts.email', 'contacts.phone', 'contacts.contact_type', 'contacts.is_active', self::MEMBERS.'.added_at'])
            ->paginate(25, ['*'], 'page', $page);
    }

    /** Contact $contactId put in the group by user $userId - false when it was in it already. */
    public function addMember(CustomerGroup $group, int $contactId, ?int $userId): bool
    {
        return DB::table(self::MEMBERS)->insertOrIgnore([
            'customer_group_id' => $group->id,
            'contact_id'        => $contactId,
            'added_by'          => $userId,
            'added_at'          => now(),
        ]) === 1;
    }

    /** Contact $contactId taken out of the group - false when it was not in it. */
    public function removeMember(CustomerGroup $group, int $contactId): bool
    {
        return DB::table(self::MEMBERS)->where('customer_group_id', $group->id)->where('contact_id', $contactId)->delete() === 1;
    }

    /** The groups contact $contactId is in, by name. */
    public function ofContact(Workspace $workspace, int $contactId): Collection
    {
        return CustomerGroup::query()
            ->where('workspace_id', $workspace->id)
            ->whereIn('id', DB::table(self::MEMBERS)->where('contact_id', $contactId)->select('customer_group_id'))
            ->orderBy('name')
            ->get(['id', 'name']);
    }

    /** The business's groups among $ids. */
    public function among(Workspace $workspace, array $ids): Collection
    {
        return CustomerGroup::query()->where('workspace_id', $workspace->id)->whereIn('id', $ids)->orderBy('name')->get(['id', 'name']);
    }
}
