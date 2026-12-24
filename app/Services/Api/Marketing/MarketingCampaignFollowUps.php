<?php

namespace App\Services\Api\Marketing;

use App\Models\User\MarketingCampaign;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\CrmSettingRepository;
use App\Repositories\User\LocationRepository;
use App\Repositories\User\MarketingCampaignMessageRepository;
use App\Repositories\User\MarketingCampaignRepository;
use App\Repositories\User\MarketingSettingRepository;
use App\Services\Crm\ActivityAssignments;
use App\Services\Crm\LeadAssignments;
use App\Services\Shared\ActivityLogService;
use App\Services\User\Apps\WorkspaceApps;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * What a campaign's responses make in CRM (Doc 21 section 21.32, Doc 17
 * section 17.27 - Phase D3a), while CRM is on:
 *
 * - nothing, as a campaign starts;
 * - a lead - while the business uses them - from the campaign, at its
 *   location (the business's primary one, for one of the whole business),
 *   given to a chosen member who may view leads there, else by the
 *   assignment rules, else waiting in the queue;
 * - or a follow-up activity for the contact, given to a chosen member who
 *   may view activities.
 *
 * A response is a recipient's click on a link of its e-mail, while clicks are
 * tracked; each recipient's makes one (MarketingCampaignResponses). It can
 * change at any time, whatever the campaign's status: the responses after it
 * follow it.
 */
class MarketingCampaignFollowUps
{
    public function __construct(
        protected MarketingCampaignRepository $campaigns,
        protected MarketingCampaignMessageRepository $messages,
        protected MarketingSettingRepository $marketing,
        protected CrmSettingRepository $crmSettings,
        protected LocationRepository $locations,
        protected LeadAssignments $leadAssignments,
        protected ActivityAssignments $activityAssignments,
    ) {}

    /**
     * Campaign $id's follow-up, with what can be chosen - the people for each
     * - whether clicks are tracked, and what its responses made so far.
     *
     * @return array{campaign: MarketingCampaign, crm: bool, uses_leads: bool, tracks_clicks: bool, owners: list<array{id: int, name: string}>, assignees: list<array{id: int, name: string}>, made: array{leads: int, activities: int}}
     */
    public function show(Workspace $workspace, int $id): array
    {
        $campaign = $this->campaigns->findFor($workspace, $id) ?? abort(404, 'Campaign not found.');
        $crm      = WorkspaceApps::for($workspace)->has('crm');
        $named    = fn (array $person) => ['id' => $person['id'], 'name' => $person['name']];

        return [
            'campaign'      => $this->campaigns->withFollowUpUser($campaign),
            'crm'           => $crm,
            'uses_leads'    => $crm && $this->usesLeads($workspace),
            'tracks_clicks' => (bool) ($this->marketing->for($workspace)->track_clicks ?? true),
            'owners'        => $crm ? array_map($named, $this->owners($workspace, $campaign)) : [],
            'assignees'     => $crm ? array_map($named, $this->activityAssignments->assignees($workspace)) : [],
            'made'          => $this->messages->followUpCounts($campaign),
        ];
    }

    /** Campaign $id's follow-up changed; $data is validated (see SaveMarketingFollowUpRequest). */
    public function save(Workspace $workspace, User $user, int $id, array $data): array
    {
        $campaign = $this->campaigns->findFor($workspace, $id) ?? abort(404, 'Campaign not found.');
        $action   = $data['action'] ?? null;
        $userId   = $action !== null && isset($data['user_id']) ? (int) $data['user_id'] : null;

        if ($action !== null && ! WorkspaceApps::for($workspace)->has('crm')) {
            throw ValidationException::withMessages(['action' => "Turn CRM on to follow its responses up there."]);
        }

        if ($action === MarketingCampaign::FOLLOW_UP_LEAD && ! $this->usesLeads($workspace)) {
            throw ValidationException::withMessages(['action' => 'Your business does not use leads (Settings → CRM): plan a follow-up activity instead.']);
        }

        if ($action === MarketingCampaign::FOLLOW_UP_ACTIVITY && $userId === null) {
            throw ValidationException::withMessages(['user_id' => 'Choose who follows its responses up.']);
        }

        if ($userId !== null && ! $this->allows($workspace, $campaign, $action, $userId)) {
            throw ValidationException::withMessages(['user_id' => $action === MarketingCampaign::FOLLOW_UP_LEAD
                ? "Choose an active member who may view leads at the campaign's location."
                : 'Choose an active member who may view activities.']);
        }

        if ($campaign->crm_follow_up !== $action || $campaign->crm_follow_up_user_id !== $userId) {
            DB::transaction(function () use ($campaign, $action, $userId) {
                $this->campaigns->update($campaign, ['crm_follow_up' => $action, 'crm_follow_up_user_id' => $userId]);

                ActivityLogService::record('updated', $action === null
                    ? "Stopped following up campaign {$campaign->name}'s responses in CRM"
                    : "Set campaign {$campaign->name}'s responses to make ".($action === MarketingCampaign::FOLLOW_UP_LEAD ? 'leads' : 'follow-up activities').' in CRM', $campaign, ['source' => 'api', 'fields' => ['crm_follow_up', 'crm_follow_up_user_id']]);
            });
        } else {
            ActivityLogService::skipForThisRequest();
        }

        return $this->show($workspace, $campaign->id);
    }

    /** Whether $userId may be given what $action makes for $campaign: a lead at its lead location, or an activity. */
    public function allows(Workspace $workspace, MarketingCampaign $campaign, ?string $action, int $userId): bool
    {
        $people = $action === MarketingCampaign::FOLLOW_UP_LEAD ? $this->owners($workspace, $campaign) : $this->activityAssignments->assignees($workspace);

        return collect($people)->contains('id', $userId);
    }

    /** Where a lead from $campaign is: the campaign's location, else the business's primary one - or its first switched on. */
    public function leadLocation(Workspace $workspace, MarketingCampaign $campaign): ?int
    {
        return $campaign->location_id ?? $this->locations->activeFor($workspace)->first()?->id;
    }

    public function usesLeads(Workspace $workspace): bool
    {
        return $this->crmSettings->forWorkspace($workspace)->usesLeads();
    }

    /** Who may own a lead from $campaign: those who may view leads at its lead location. */
    private function owners(Workspace $workspace, MarketingCampaign $campaign): array
    {
        $location = $this->leadLocation($workspace, $campaign);

        return array_values(array_filter($this->leadAssignments->owners($workspace), fn (array $person) => $location === null || $person['locations'] === null || in_array($location, $person['locations'], true)));
    }
}
