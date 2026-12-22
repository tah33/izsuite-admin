<?php

namespace App\Repositories\User;

use App\Models\User\MarketingCampaign;
use App\Models\User\MarketingCampaignMessage;
use App\Models\User\MarketingEngagement;
use App\Models\User\MarketingJourney;
use App\Models\User\Workspace;
use App\Repositories\User\Concerns\ReadsCampaignEmails;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;

/**
 * Doc 21 Phase J1: what Marketing's reports (21.35) count - the campaign
 * e-mails of a period, campaigns' and journeys', and what was done with them
 * since. Added up in the database, by campaign - and for a report by day,
 * week or month by the minute too, which the business's days are worked out
 * from whatever its time zone.
 */
class MarketingReportRepository
{
    use ReadsCampaignEmails;

    private const CHUNK = 500;

    /** When an e-mail went - or, one that did not, came to stand as it does. */
    private const MOMENT = 'COALESCE(m.sent_at, m.updated_at)';

    /**
     * How many campaign e-mails there were, by campaign and status: those
     * that went $from to $to, and those refused for good, left out, cancelled
     * or put in the queue then - with $by also by the 'minute', or by the
     * 'reason' one did not go: each as `part`. `first_at` is the earliest's.
     */
    public function emails(Workspace $workspace, CarbonInterface $from, CarbonInterface $to, array $filters, ?string $by = null): Collection
    {
        $part = match ($by) {
            'minute' => 'SUBSTR('.self::MOMENT.', 1, 16)',
            'reason' => 'm.failure_reason',
            default  => null,
        };

        return $this->campaignEmails($workspace, $filters)
            ->where(fn (Builder $query) => $query->whereBetween('m.sent_at', [$from, $to])
                ->orWhere(fn (Builder $query) => $query->whereNull('m.sent_at')->whereBetween('m.updated_at', [$from, $to])))
            ->groupByRaw('m.campaign_id, m.status'.($part ? ", {$part}" : ''))
            ->selectRaw('m.campaign_id, m.status, COUNT(*) AS emails, MIN('.self::MOMENT.') AS first_at'.($part ? ", {$part} AS part" : ''))
            ->get();
    }

    /**
     * What was done with the e-mails that went $from to $to, at any time
     * since, by campaign and type - opened, clicked, led to the store,
     * unsubscribed: with how many of them - and, with $byMinute, by the
     * minute each went, as `part`.
     */
    public function engagements(Workspace $workspace, CarbonInterface $from, CarbonInterface $to, array $filters, bool $byMinute = false): Collection
    {
        $part = $byMinute ? 'SUBSTR(m.sent_at, 1, 16)' : null;

        return $this->campaignEmails($workspace, $filters)
            ->join('marketing_engagements as e', 'e.message_id', '=', 'm.id')
            ->where('m.status', MarketingCampaignMessage::SENT)
            ->whereBetween('m.sent_at', [$from, $to])
            ->groupByRaw('m.campaign_id, e.type'.($part ? ", {$part}" : ''))
            ->selectRaw('m.campaign_id, e.type, COUNT(DISTINCT e.message_id) AS emails'.($part ? ", {$part} AS part" : ''))
            ->get();
    }

    /** The links clicked $from to $to, by campaign: how many times, and in how many e-mails. */
    public function links(Workspace $workspace, CarbonInterface $from, CarbonInterface $to, array $filters): Collection
    {
        return $this->clicks($workspace, $from, $to, $filters)
            ->groupBy('m.campaign_id', 'e.url')
            ->selectRaw('m.campaign_id, e.url, COUNT(*) AS clicks, COUNT(DISTINCT e.message_id) AS emails')
            ->get();
    }

    /** In how many e-mails a link was clicked $from to $to - each once, whatever links. */
    public function clicked(Workspace $workspace, CarbonInterface $from, CarbonInterface $to, array $filters): int
    {
        return (int) $this->clicks($workspace, $from, $to, $filters)->distinct()->count('e.message_id');
    }

    /** Campaigns $ids by id, each with its audience - or its journey, for a journey's e-mail. */
    public function campaigns(array $ids): Collection
    {
        return collect(array_chunk($ids, self::CHUNK))
            ->flatMap(fn (array $chunk) => MarketingCampaign::query()->whereKey($chunk)->with(['journey:id,name', 'audience:id,name'])->get(['id', 'name', 'journey_id', 'audience_id', 'location_id']))
            ->keyBy('id');
    }

    /** Campaign $id's name, for a report narrowed to it: one of the business's own at $locationIds (any, for null), no journey's e-mail - else null. */
    public function campaignName(Workspace $workspace, int $id, ?array $locationIds): ?string
    {
        return MarketingCampaign::query()->whereKey($id)->where('workspace_id', $workspace->id)->whereNull('journey_id')->atLocations($locationIds)->value('name');
    }

    /** Journey $id's name, in the same way. */
    public function journeyName(Workspace $workspace, int $id, ?array $locationIds): ?string
    {
        return MarketingJourney::query()->whereKey($id)->where('workspace_id', $workspace->id)->atLocations($locationIds)->value('name');
    }

    private function clicks(Workspace $workspace, CarbonInterface $from, CarbonInterface $to, array $filters): Builder
    {
        return $this->campaignEmails($workspace, $filters)
            ->join('marketing_engagements as e', 'e.message_id', '=', 'm.id')
            ->where('e.type', MarketingEngagement::CLICK)
            ->whereBetween('e.occurred_at', [$from, $to]);
    }
}
