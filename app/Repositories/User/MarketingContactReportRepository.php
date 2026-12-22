<?php

namespace App\Repositories\User;

use App\Models\User\MarketingCampaignMessage;
use App\Models\User\MarketingConsent;
use App\Models\User\MarketingSuppression;
use App\Models\User\Workspace;
use App\Repositories\User\Concerns\ReadsCampaignEmails;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Doc 21 Phase J2: what Marketing's reports on its contacts and costs (21.35)
 * count - unsubscribes, bounces and complaints, and who joined and left the
 * marketing contacts. Added up in the database, by the minute where a report
 * goes by day, week or month: the business's days are worked out from it,
 * whatever its time zone. No contact is named.
 */
class MarketingContactReportRepository
{
    use ReadsCampaignEmails;

    /** What an entry of the suppression list (s) came through: the team, or the e-mail whose link (l) was followed - 'link' where it is not known. */
    private const THROUGH = "CASE WHEN s.added_by IS NOT NULL THEN 'team' ELSE COALESCE(l.source, 'link') END";

    /** When a consent (r) was given: as it was confirmed, else as it was recorded. */
    private const GIVEN_AT = 'COALESCE(r.confirmed_at, r.recorded_at)';

    public function __construct(protected MarketingConsentRepository $consents) {}

    /** How the active contacts stand on each channel on $today: MarketingConsentRepository::channelStatuses(). */
    public function statuses(Workspace $workspace, string $today): array
    {
        return $this->consents->channelStatuses($workspace, $today);
    }

    /**
     * The unsubscribes of $from to $to - addresses put on the suppression
     * list as unsubscribed - by what they came through and, for a campaign's
     * e-mail, the campaign: how many, and of them how many were taken off the
     * list since; with $byMinute by the minute too, as `part`. $filters may
     * narrow them to those of a campaign_id or a journey_id.
     */
    public function unsubscribes(Workspace $workspace, CarbonInterface $from, CarbonInterface $to, array $filters, bool $byMinute = false): Collection
    {
        $part = $byMinute ? 'SUBSTR(s.created_at, 1, 16)' : null;

        return $this->entries($workspace, $from, $to)
            ->leftJoin('marketing_unsubscribe_links as l', 'l.id', '=', 's.unsubscribe_link_id')
            ->leftJoin('marketing_campaign_messages as m', 'm.id', '=', 'l.message_id')
            ->leftJoin('marketing_campaigns as c', 'c.id', '=', 'm.campaign_id')
            ->where('s.reason', 'unsubscribed')
            ->when($filters['campaign_id'] ?? null, fn (Builder $query, $id) => $query->where('c.id', (int) $id))
            ->when($filters['journey_id'] ?? null, fn (Builder $query, $id) => $query->where('c.journey_id', (int) $id))
            ->groupByRaw(self::THROUGH.', m.campaign_id'.($part ? ", {$part}" : ''))
            ->selectRaw(self::THROUGH.' AS through, m.campaign_id, COUNT(*) AS entries, SUM(CASE WHEN s.removed_at IS NULL THEN 0 ELSE 1 END) AS removed'.($part ? ", {$part} AS part" : ''))
            ->get();
    }

    /**
     * The addresses found invalid, bouncing or complaining put on the
     * suppression list $from to $to, by reason and channel: how many, and of
     * them how many were taken off since; with $byMinute by the minute too.
     */
    public function problems(Workspace $workspace, CarbonInterface $from, CarbonInterface $to, bool $byMinute = false): Collection
    {
        $part = $byMinute ? 'SUBSTR(s.created_at, 1, 16)' : null;

        return $this->entries($workspace, $from, $to)
            ->whereIn('s.reason', [...MarketingSuppression::INVALID, 'complaint'])
            ->groupByRaw('s.reason, s.channel'.($part ? ", {$part}" : ''))
            ->selectRaw('s.reason, s.channel, COUNT(*) AS entries, SUM(CASE WHEN s.removed_at IS NULL THEN 0 ELSE 1 END) AS removed'.($part ? ", {$part} AS part" : ''))
            ->get();
    }

    /** The campaign e-mails, as $filters narrow them (ReadsCampaignEmails), the mail service refused for good $from to $to: how many, by the minute with $byMinute. */
    public function refused(Workspace $workspace, CarbonInterface $from, CarbonInterface $to, array $filters, bool $byMinute = false): Collection
    {
        $part = $byMinute ? 'SUBSTR(m.updated_at, 1, 16)' : null;

        return $this->campaignEmails($workspace, $filters)
            ->where('m.status', MarketingCampaignMessage::FAILED)
            ->whereBetween('m.updated_at', [$from, $to])
            ->when($part, fn (Builder $query) => $query->groupByRaw($part))
            ->selectRaw('COUNT(*) AS emails'.($part ? ", {$part} AS part" : ''))
            ->get();
    }

    /**
     * How the business's active contacts came to be marketing contacts, and
     * left: by the minute each first agreed and how - its first consent
     * given - and the minute it left, none for one still reached on $today as
     * MarketingConsentRepository::channelStatuses() counts it: how many. One
     * blocked ever since before it agreed never was one.
     */
    public function membership(Workspace $workspace, string $today): Collection
    {
        $reached = $this->consents->reachedIds($workspace, $today);
        $left    = DB::query()->fromSub($this->ends($workspace, $today), 'e')->groupBy('e.contact_id')->select('e.contact_id')->selectRaw('MAX(e.moment) AS moment');
        $members = $this->firstGiven($workspace)
            ->leftJoinSub($reached, 'n', 'n.contact_id', '=', 'r.contact_id')
            ->leftJoinSub($left, 'e', 'e.contact_id', '=', 'r.contact_id')
            ->where(fn (Builder $query) => $query->whereNotNull('n.contact_id')->orWhereRaw('e.moment > '.self::GIVEN_AT))
            ->selectRaw('SUBSTR('.self::GIVEN_AT.', 1, 16) AS joined, CASE WHEN n.contact_id IS NULL THEN SUBSTR(e.moment, 1, 16) END AS left_at, r.source');

        return DB::query()->fromSub($members, 'm')->groupBy('m.joined', 'm.left_at', 'm.source')->select('m.joined', 'm.left_at', 'm.source')->selectRaw('COUNT(*) AS contacts')->get();
    }

    /** Each active contact's first consent given - since withdrawn, or not - but not one asked to be confirmed that never was. */
    private function firstGiven(Workspace $workspace): Builder
    {
        $given = fn (Builder $query, string $row) => $query->whereIn("{$row}.status", [MarketingConsent::GIVEN, MarketingConsent::WITHDRAWN])
            ->where(fn (Builder $query) => $query->where("{$row}.status", MarketingConsent::GIVEN)->orWhereNull("{$row}.confirm_sent_at")->orWhereNotNull("{$row}.confirmed_at"));
        $before = 'COALESCE(b.confirmed_at, b.recorded_at)';

        return $given(DB::table('marketing_consents as r'), 'r')
            ->join('contacts', 'contacts.id', '=', 'r.contact_id')
            ->where('r.workspace_id', $workspace->id)
            ->where('contacts.is_active', true)
            ->whereNotExists(fn (Builder $query) => $given($query->select(DB::raw(1))->from('marketing_consents as b')->whereColumn('b.contact_id', 'r.contact_id'), 'b')
                ->whereRaw("({$before} < ".self::GIVEN_AT." OR ({$before} = ".self::GIVEN_AT.' AND b.id < r.id))'));
    }

    /**
     * The moments after which contacts may no longer be reached: a consent
     * withdrawn, refused, asked for again or - by the end of its last day -
     * expired, and an entry standing on the suppression list that reaches
     * them.
     */
    private function ends(Workspace $workspace, string $today): Builder
    {
        $answers = fn (string $moment) => DB::table('marketing_consents as a')->where('a.workspace_id', $workspace->id)->whereNotNull('a.contact_id')->selectRaw("a.contact_id, {$moment} AS moment");
        $ends    = $answers('a.withdrawn_at')->whereNotNull('a.withdrawn_at')
            ->unionAll($answers('a.recorded_at')->whereIn('a.status', [MarketingConsent::REFUSED, MarketingConsent::PENDING]))
            ->unionAll($answers("REPLACE('# 12:00:00', '#', SUBSTR(a.expires_on, 1, 10))")->where('a.status', MarketingConsent::GIVEN)->where('a.expires_on', '<', $today));

        foreach ($this->consents->blockedSince($workspace) as $entries) {
            $ends->unionAll($entries);
        }

        return $ends;
    }

    /** The entries put on the suppression list $from to $to, taken off since or not. */
    private function entries(Workspace $workspace, CarbonInterface $from, CarbonInterface $to): Builder
    {
        return DB::table('marketing_suppressions as s')->where('s.workspace_id', $workspace->id)->whereBetween('s.created_at', [$from, $to]);
    }
}
