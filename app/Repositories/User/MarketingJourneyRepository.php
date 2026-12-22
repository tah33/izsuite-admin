<?php

namespace App\Repositories\User;

use App\Models\User\MarketingCampaignMessage;
use App\Models\User\MarketingEngagement;
use App\Models\User\MarketingJourney;
use App\Models\User\MarketingJourneyEnrolment;
use App\Models\User\MarketingJourneyStep;
use App\Models\User\Workspace;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Doc 21 Phase E1: the engagement journeys, and their steps. */
class MarketingJourneyRepository
{
    public const PER_PAGE = 25;

    private const PEOPLE = 'id,first_name,last_name';

    /**
     * A page of $workspace's journeys, the newest first: at the locations in
     * $filters['location_ids'] (every one for null), those whose name has
     * its search, and with its status - the archived only when asked for.
     */
    public function list(Workspace $workspace, array $filters, int $page): LengthAwarePaginator
    {
        $search = $filters['search'] ?? null;
        $status = $filters['status'] ?? null;

        return $this->counted(MarketingJourney::query())
            ->where('workspace_id', $workspace->id)
            ->atLocations($filters['location_ids'])
            ->when(filled($search), fn (Builder $query) => $query->where('name', 'like', '%'.addcslashes(trim($search), '%_\\').'%'))
            ->when($status, fn (Builder $query) => $query->where('status', $status), fn (Builder $query) => $query->where('status', '!=', MarketingJourney::ARCHIVED))
            ->with(['location:id,name', 'updater:'.self::PEOPLE])
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE, ['*'], 'page', $page);
    }

    /** Journey $id of $workspace, with its steps and the people who changed it. */
    public function findFor(Workspace $workspace, int $id): ?MarketingJourney
    {
        return $this->counted(MarketingJourney::query())
            ->where('workspace_id', $workspace->id)
            ->with([
                'location:id,name', 'creator:'.self::PEOPLE, 'updater:'.self::PEOPLE,
                'steps.template:id,name,status', 'steps.purpose:id,name,is_active', 'steps.customerGroup:id,name',
                'steps.coupon:id,name,code,status', 'steps.programme:id,name,points_name,status', 'steps.feedbackTemplate:id,name,is_active',
            ])
            ->find($id);
    }

    public function create(array $data): MarketingJourney
    {
        return MarketingJourney::create($data);
    }

    public function update(MarketingJourney $journey, array $data): void
    {
        $journey->update($data);
    }

    public function delete(MarketingJourney $journey): void
    {
        $journey->delete();
    }

    /** $journey again, held until the transaction ends. */
    public function locked(MarketingJourney $journey): ?MarketingJourney
    {
        return MarketingJourney::query()->lockForUpdate()->find($journey->id);
    }

    /** $journey's steps replaced by $rows, in their order. */
    public function replaceSteps(MarketingJourney $journey, array $rows): void
    {
        MarketingJourneyStep::query()->where('journey_id', $journey->id)->delete();

        foreach ($rows as $index => $row) {
            MarketingJourneyStep::create([...$row, 'journey_id' => $journey->id, 'position' => $index + 1]);
        }
    }

    public function updateStep(MarketingJourneyStep $step, array $data): void
    {
        $step->update($data);
    }

    /**
     * The journeys whose contacts are moved on now, any business's: the
     * active - which also enter contacts - and the completed with contacts
     * still in them.
     */
    public function running(): Collection
    {
        return MarketingJourney::query()
            ->where(fn (Builder $query) => $query
                ->where('status', MarketingJourney::ACTIVE)
                ->orWhere(fn (Builder $completed) => $completed->where('status', MarketingJourney::COMPLETED)
                    ->whereHas('enrolments', fn (Builder $enrolments) => $enrolments->where('status', MarketingJourneyEnrolment::ACTIVE))))
            ->orderBy('id')
            ->pluck('id');
    }

    /** Doc 21 Phase I2a: the name of a journey of $workspace's, not archived, that asks with feedback template $templateId - none when none does. */
    public function askingWith(Workspace $workspace, int $templateId): ?string
    {
        return MarketingJourney::query()
            ->where('workspace_id', $workspace->id)
            ->where('status', '!=', MarketingJourney::ARCHIVED)
            ->whereHas('steps', fn (Builder $query) => $query->where('feedback_template_id', $templateId))
            ->orderBy('name')
            ->value('name');
    }

    /** Journey $id, as a run takes it: its business, and its steps with what they send. */
    public function forRun(int $id): ?MarketingJourney
    {
        return MarketingJourney::query()->with(['workspace', 'steps.campaign.template', 'steps.campaign.purpose', 'steps.purpose', 'steps.coupon.items', 'steps.programme', 'steps.feedbackTemplate.purpose'])->find($id);
    }

    /** The name of $workspace's first journey not archived with a step sending template $templateId: one that keeps it so. */
    public function usingTemplate(Workspace $workspace, int $templateId): ?string
    {
        return MarketingJourney::query()
            ->where('workspace_id', $workspace->id)
            ->where('status', '!=', MarketingJourney::ARCHIVED)
            ->whereHas('steps', fn (Builder $steps) => $steps->where('template_id', $templateId))
            ->orderBy('id')
            ->value('name');
    }

    /** $workspace's active journeys, paused: those that were. */
    public function pauseActive(Workspace $workspace): Collection
    {
        $journeys = MarketingJourney::query()->where('workspace_id', $workspace->id)->where('status', MarketingJourney::ACTIVE)->get(['id', 'name']);

        if ($journeys->isNotEmpty()) {
            MarketingJourney::query()->whereKey($journeys->pluck('id'))->update(['status' => MarketingJourney::PAUSED, 'updated_at' => now()]);
        }

        return $journeys;
    }

    /**
     * What the e-mails of campaigns $campaignIds - a journey's e-mail steps'
     * - did: how many went, and how many of those were opened and clicked,
     * by campaign.
     */
    public function emailCounts(array $campaignIds): array
    {
        if ($campaignIds === []) {
            return [];
        }

        $sent = MarketingCampaignMessage::query()
            ->whereIn('campaign_id', $campaignIds)
            ->groupBy('campaign_id')
            ->selectRaw('campaign_id, SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as sent, SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as skipped', [MarketingCampaignMessage::SENT, MarketingCampaignMessage::SKIPPED])
            ->get()
            ->keyBy('campaign_id');

        $engaged = DB::table('marketing_engagements')
            ->whereIn('campaign_id', $campaignIds)
            ->whereIn('type', [MarketingEngagement::OPEN, MarketingEngagement::CLICK])
            ->groupBy('campaign_id')
            ->selectRaw('campaign_id, COUNT(DISTINCT message_id) as opened, COUNT(DISTINCT CASE WHEN type = ? THEN message_id END) as clicked', [MarketingEngagement::CLICK])
            ->get()
            ->keyBy('campaign_id');

        return collect($campaignIds)->mapWithKeys(fn (int $id) => [$id => [
            'sent'    => (int) ($sent[$id]->sent ?? 0),
            'skipped' => (int) ($sent[$id]->skipped ?? 0),
            'opened'  => (int) ($engaged[$id]->opened ?? 0),
            'clicked' => (int) ($engaged[$id]->clicked ?? 0),
        ]])->all();
    }

    /** $query with how many contacts are in each journey, have finished it and have left it. */
    private function counted(Builder $query): Builder
    {
        return $query->withCount([
            'enrolments as in_progress_count' => fn (Builder $enrolments) => $enrolments->where('status', MarketingJourneyEnrolment::ACTIVE),
            'enrolments as completed_count'   => fn (Builder $enrolments) => $enrolments->where('status', MarketingJourneyEnrolment::COMPLETED),
            'enrolments as exited_count'      => fn (Builder $enrolments) => $enrolments->where('status', MarketingJourneyEnrolment::EXITED),
        ]);
    }
}
