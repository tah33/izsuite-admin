<?php

namespace App\Repositories\User;

use App\Models\User\Location;
use App\Models\User\MarketingCampaign;
use App\Models\User\Workspace;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/**
 * Doc 21 Phase C2a: the business's campaigns - kept whatever becomes of
 * them, a draft or a cancelled one deleted only.
 */
class MarketingCampaignRepository
{
    public const PER_PAGE = 25;

    private const PEOPLE = 'id,first_name,last_name';

    /**
     * A page of $workspace's campaigns, the newest first: at the locations in
     * $filters['location_ids'] (every one for null), and those whose name has
     * its search and with its status, if given.
     */
    public function list(Workspace $workspace, array $filters, int $page): LengthAwarePaginator
    {
        $search = $filters['search'] ?? null;

        return MarketingCampaign::query()
            ->where('workspace_id', $workspace->id)
            ->atLocations($filters['location_ids'])
            ->when(filled($search), fn ($query) => $query->where('name', 'like', '%'.addcslashes(trim($search), '%_\\').'%'))
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->with(['audience:id,name', 'location:id,name', 'updater:'.self::PEOPLE])
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE, ['*'], 'page', $page);
    }

    /** Campaign $id of $workspace, with what it uses and the people who acted on it. */
    public function findFor(Workspace $workspace, int $id): ?MarketingCampaign
    {
        return MarketingCampaign::query()
            ->where('workspace_id', $workspace->id)
            ->with([
                'location:id,name', 'audience:id,name,type', 'purpose:id,name,is_active', 'template:id,name,status,sender_name,reply_to',
                'creator:'.self::PEOPLE, 'updater:'.self::PEOPLE, 'requester:'.self::PEOPLE, 'approver:'.self::PEOPLE,
                'returner:'.self::PEOPLE, 'scheduler:'.self::PEOPLE, 'canceller:'.self::PEOPLE,
            ])
            ->find($id);
    }

    public function create(array $data): MarketingCampaign
    {
        return MarketingCampaign::create($data);
    }

    public function update(MarketingCampaign $campaign, array $data): void
    {
        $campaign->update($data);
    }

    public function delete(MarketingCampaign $campaign): void
    {
        $campaign->delete();
    }

    /**
     * The name of $workspace's first campaign waiting to go out - awaiting
     * approval or scheduled - whose $column is $id: one that keeps its
     * audience or template so. None when none is.
     */
    public function waitingWith(Workspace $workspace, string $column, int $id): ?string
    {
        return MarketingCampaign::query()
            ->where('workspace_id', $workspace->id)
            ->where($column, $id)
            ->whereIn('status', MarketingCampaign::WAITING)
            ->orderBy('id')
            ->value('name');
    }

    public function usesLocation(Location $location): bool
    {
        return MarketingCampaign::query()->where('location_id', $location->id)->exists();
    }
}
