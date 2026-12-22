<?php

namespace App\Repositories\User;

use App\Models\User\MarketingCampaign;
use App\Models\User\MarketingCampaignMessage;
use App\Models\User\MarketingEngagement;
use App\Models\User\MarketingJourney;
use App\Models\User\Workspace;
use App\Repositories\User\Concerns\ReadsCampaignEmails;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;

/**
 * Doc 21 Phase I3a: what went out in a period, for Marketing's Overview and
 * the Dashboard (21.4, 21.34) - campaigns' e-mails and journeys' - and what
 * is under way now. By location a campaign's own: of those at $filters
 * ['location_ids'] (any, for null); with location_id chosen, those for it and
 * those for the whole business, whom they reach there too.
 */
class MarketingOverviewRepository
{
    use ReadsCampaignEmails;

    /**
     * What the e-mails handed to the mail service from $from to $to did, as
     * $filters narrow them - by location, campaign_id, journey_id,
     * audience_id, channel, and group_id: the contacts in it now. The
     * campaigns they were of, journeys' aside; the e-mails it took, those of
     * journeys among them, and those it refused; and how many of those taken
     * were opened or clicked since.
     *
     * @return array{campaigns: int, emails: int, journey_emails: int, failed: int, engaged: int}
     */
    public function emails(Workspace $workspace, CarbonInterface $from, CarbonInterface $to, array $filters): array
    {
        $sent = fn () => $this->campaignEmails($workspace, $filters)->where('m.status', MarketingCampaignMessage::SENT)->whereBetween('m.sent_at', [$from, $to]);
        $row  = $sent()
            ->selectRaw('COUNT(*) AS emails, COUNT(c.journey_id) AS journey_emails, COUNT(DISTINCT CASE WHEN c.journey_id IS NULL THEN c.id END) AS campaigns')
            ->first();

        return [
            'campaigns'      => (int) $row->campaigns,
            'emails'         => (int) $row->emails,
            'journey_emails' => (int) $row->journey_emails,
            // One refused for good keeps the time it was last tried.
            'failed'         => $this->campaignEmails($workspace, $filters)->where('m.status', MarketingCampaignMessage::FAILED)->whereBetween('m.updated_at', [$from, $to])->count(),
            'engaged'        => $sent()->whereExists(fn (Builder $query) => $query->selectRaw('1')->from('marketing_engagements as e')
                ->whereColumn('e.message_id', 'm.id')
                ->whereIn('e.type', [MarketingEngagement::OPEN, MarketingEngagement::CLICK, MarketingEngagement::VISIT]))->count(),
        ];
    }

    /**
     * What is under way now: the campaigns scheduled, going out or paused,
     * and the active journeys.
     *
     * @return array{campaigns: int, journeys: int}
     */
    public function underWay(Workspace $workspace, array $filters): array
    {
        $at = fn (EloquentBuilder $query) => $query->where('workspace_id', $workspace->id)->atLocations($filters['location_ids'])
            ->when($filters['location_id'] ?? null, fn (EloquentBuilder $query, $id) => $query->where(fn (EloquentBuilder $query) => $query->where('location_id', (int) $id)->orWhereNull('location_id')));

        return [
            'campaigns' => $at(MarketingCampaign::query())->whereNull('journey_id')->whereIn('status', [MarketingCampaign::SCHEDULED, ...MarketingCampaign::IN_PROGRESS])->count(),
            'journeys'  => $at(MarketingJourney::query())->where('status', MarketingJourney::ACTIVE)->count(),
        ];
    }

    /** The campaigns that went out at $locationIds (any, for null), the latest first: what the Overview is narrowed to. */
    public function campaigns(Workspace $workspace, ?array $locationIds): Collection
    {
        return MarketingCampaign::query()
            ->where('workspace_id', $workspace->id)
            ->whereNull('journey_id')
            ->atLocations($locationIds)
            ->whereNotNull('started_at')
            ->orderByDesc('started_at')
            ->orderByDesc('id')
            ->limit(500)
            ->get(['id', 'name']);
    }

    /** The journeys at $locationIds (any, for null) with an e-mail that went, by name. */
    public function journeys(Workspace $workspace, ?array $locationIds): Collection
    {
        return MarketingJourney::query()
            ->where('workspace_id', $workspace->id)
            ->atLocations($locationIds)
            ->whereIn('id', MarketingCampaign::query()
                ->select('journey_id')
                ->where('workspace_id', $workspace->id)
                ->whereNotNull('journey_id')
                ->whereHas('messages', fn (EloquentBuilder $query) => $query->where('status', MarketingCampaignMessage::SENT)))
            ->orderBy('name')
            ->orderBy('id')
            ->get(['id', 'name']);
    }
}
