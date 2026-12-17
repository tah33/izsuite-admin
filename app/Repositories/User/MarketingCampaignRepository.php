<?php

namespace App\Repositories\User;

use App\Models\User\Location;
use App\Models\User\MarketingCampaign;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Models\User\WorkspaceMember;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Doc 21 Phase C2a: the business's campaigns - kept whatever becomes of
 * them, a draft or a cancelled one deleted only.
 */
class MarketingCampaignRepository
{
    public const PER_PAGE = 25;

    private const PEOPLE = 'id,first_name,last_name';

    /**
     * A page of $workspace's campaigns - not journeys' (Doc 21 Phase E1) - the newest first: at the locations in
     * $filters['location_ids'] (every one for null), and those whose name has
     * its search and with its status, if given.
     */
    public function list(Workspace $workspace, array $filters, int $page): LengthAwarePaginator
    {
        $search = $filters['search'] ?? null;

        return MarketingCampaign::query()
            ->where('workspace_id', $workspace->id)
            ->whereNull('journey_id')
            ->atLocations($filters['location_ids'])
            ->when(filled($search), fn ($query) => $query->where('name', 'like', '%'.addcslashes(trim($search), '%_\\').'%'))
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->with(['audience:id,name', 'location:id,name', 'updater:'.self::PEOPLE])
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE, ['*'], 'page', $page);
    }

    /** Campaign $id of $workspace - not a journey's (Doc 21 Phase E1) - with what it uses and the people who acted on it. */
    public function findFor(Workspace $workspace, int $id): ?MarketingCampaign
    {
        return MarketingCampaign::query()
            ->where('workspace_id', $workspace->id)
            ->whereNull('journey_id')
            ->with([
                // Phase E3c: the recurring campaign that made it.
                'recurring:id,name',
                'location:id,name', 'audience:id,name,type', 'purpose:id,name,is_active', 'template:id,name,status,sender_name,reply_to',
                'creator:'.self::PEOPLE, 'updater:'.self::PEOPLE, 'requester:'.self::PEOPLE, 'approver:'.self::PEOPLE,
                'returner:'.self::PEOPLE, 'scheduler:'.self::PEOPLE, 'canceller:'.self::PEOPLE, 'sentBy:'.self::PEOPLE, 'pauser:'.self::PEOPLE,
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

    /**
     * Phase C3a: the name of $workspace's first campaign going out - sending,
     * or paused - whose $column is $id: one that keeps its audience or
     * template so. None when none is.
     */
    public function sendingWith(Workspace $workspace, string $column, int $id): ?string
    {
        return MarketingCampaign::query()
            ->where('workspace_id', $workspace->id)
            ->where($column, $id)
            ->whereIn('status', MarketingCampaign::IN_PROGRESS)
            ->orderBy('id')
            ->value('name');
    }

    /** Phase C3a: campaign $id - of any business - with what sending needs: its business, audience, consent purpose and template. */
    public function forSending(int $id): ?MarketingCampaign
    {
        return MarketingCampaign::query()->with(['workspace', 'audience', 'purpose', 'template'])->find($id);
    }

    /**
     * Up to $limit scheduled campaigns - of every business - whose time has
     * come, the earliest first, with what sending needs. Not a recurring one
     * (Phase E3c): the campaigns it makes go out instead.
     */
    public function due(int $limit): Collection
    {
        return MarketingCampaign::query()
            ->where('status', MarketingCampaign::SCHEDULED)
            ->where('scheduled_for', '<=', now())
            ->whereNull('repeat_unit')
            ->with(['workspace', 'audience', 'purpose', 'template'])
            ->orderBy('scheduled_for')
            ->orderBy('id')
            ->limit($limit)
            ->get();
    }

    /** Phase E3c: up to $limit recurring campaigns - of every business - scheduled, whose next time has come, the earliest first. */
    public function recurringDue(int $limit): Collection
    {
        return MarketingCampaign::query()
            ->where('status', MarketingCampaign::SCHEDULED)
            ->where('scheduled_for', '<=', now())
            ->whereNotNull('repeat_unit')
            ->with('workspace')
            ->orderBy('scheduled_for')
            ->orderBy('id')
            ->limit($limit)
            ->get();
    }

    /** Phase E3c: a page of the campaigns $recurring made, the latest first. */
    public function occurrences(MarketingCampaign $recurring, int $page): LengthAwarePaginator
    {
        return MarketingCampaign::query()
            ->where('workspace_id', $recurring->workspace_id)
            ->where('recurring_id', $recurring->id)
            ->orderByDesc('occurrence')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE, ['id', 'name', 'occurrence', 'status', 'scheduled_for', 'started_at', 'finished_at'], 'page', $page);
    }

    /**
     * The ids of up to $limit campaigns going out with messages still Queued
     * but none sent - nor taken - for $minutes: their run died.
     */
    public function stalled(int $minutes, int $limit = 25): array
    {
        $since = now()->subMinutes($minutes);

        return MarketingCampaign::query()
            ->where('status', MarketingCampaign::SENDING)
            // Phase C4a: one waiting on purpose - the quiet hours, its daily limit, a retry - is woken at its time instead.
            ->whereNull('waiting_until')
            ->whereExists(fn ($queued) => $queued->select(DB::raw(1))->from('marketing_campaign_messages as m')
                ->whereColumn('m.campaign_id', 'marketing_campaigns.id')->where('m.status', 'queued'))
            ->whereNotExists(fn ($recent) => $recent->select(DB::raw(1))->from('marketing_campaign_messages as m')
                ->whereColumn('m.campaign_id', 'marketing_campaigns.id')->where('m.updated_at', '>', $since))
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id')
            ->all();
    }

    /**
     * Phase C4a: the campaigns going out whose wait is over - their ids -
     * the wait cleared, so the next run of the scheduler does not send them
     * on again.
     */
    public function wake(int $limit = 25): array
    {
        $ids = MarketingCampaign::query()
            ->where('status', MarketingCampaign::SENDING)
            ->where('waiting_until', '<=', now())
            ->orderBy('waiting_until')
            ->limit($limit)
            ->pluck('id')
            ->all();

        if ($ids !== []) {
            MarketingCampaign::query()->whereKey($ids)->update(['waiting_until' => null, 'waiting_for' => null]);
        }

        return $ids;
    }

    /** $workspace's campaigns scheduled, or going out: those Marketing turned off pauses. */
    public function pausable(Workspace $workspace): Collection
    {
        return MarketingCampaign::query()
            ->where('workspace_id', $workspace->id)
            ->whereIn('status', [MarketingCampaign::SCHEDULED, MarketingCampaign::SENDING])
            ->orderBy('id')
            ->get();
    }

    /** $campaign's status as it now stands - paused or cancelled while it goes out. */
    public function statusOf(MarketingCampaign $campaign): ?string
    {
        return MarketingCampaign::query()->whereKey($campaign->id)->value('status');
    }

    /** $campaign as it stands, locked until the transaction ends. */
    public function locked(MarketingCampaign $campaign): ?MarketingCampaign
    {
        return MarketingCampaign::query()->lockForUpdate()->find($campaign->id);
    }

    /**
     * The business's active members - its owner too - by name: those among
     * $userIds, or every one. Whom a campaign's test goes to.
     */
    public function members(Workspace $workspace, ?array $userIds = null): Collection
    {
        return User::query()
            ->when($userIds !== null, fn ($query) => $query->whereIn('users.id', $userIds))
            ->where(fn ($query) => $query->where('users.id', $workspace->user_id)->orWhereExists(fn ($member) => $member->select(DB::raw(1))
                ->from('workspace_members as m')
                ->whereColumn('m.user_id', 'users.id')
                ->where('m.workspace_id', $workspace->id)
                ->where('m.status', WorkspaceMember::ACTIVE)))
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->orderBy('id')
            ->limit(200)
            ->get(['id', 'first_name', 'last_name', 'email']);
    }

    public function usesLocation(Location $location): bool
    {
        return MarketingCampaign::query()->where('location_id', $location->id)->exists();
    }

    /** $campaign with the member its responses go to in CRM (Doc 21 Phase D3a), named. */
    public function withFollowUpUser(MarketingCampaign $campaign): MarketingCampaign
    {
        return $campaign->load('followUpUser:id,first_name,last_name');
    }

    /** $workspace's campaigns that went out - began sending - the latest first (Doc 21 Phase D3a): what a lead or an opportunity can come from. */
    public function wentOut(Workspace $workspace): Collection
    {
        return MarketingCampaign::query()
            ->where('workspace_id', $workspace->id)
            ->whereNotNull('started_at')
            ->orderByDesc('started_at')
            ->orderByDesc('id')
            ->limit(500)
            ->get(['id', 'name']);
    }

    /** Whether campaign $id is $workspace's and went out. */
    public function wentOutWith(Workspace $workspace, int $id): bool
    {
        return MarketingCampaign::query()->where('workspace_id', $workspace->id)->whereKey($id)->whereNotNull('started_at')->exists();
    }
}
