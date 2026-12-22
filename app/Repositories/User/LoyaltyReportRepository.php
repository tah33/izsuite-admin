<?php

namespace App\Repositories\User;

use App\Models\User\LoyaltyMembership;
use App\Models\User\LoyaltyPointEntry;
use App\Models\User\LoyaltyProgramme;
use App\Models\User\LoyaltyTier;
use App\Models\User\Workspace;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Doc 21 Phase J3a: what Loyalty's reports on its members and points (21.35)
 * count, added up in the database - narrowed as Loyalty's Overview narrows
 * them: $filters' location_ids, whose programmes are seen (every one for
 * null), and its programme_id, one programme alone. No member is named.
 */
class LoyaltyReportRepository
{
    /** What a movement of the ledger (e) is: how points were earned, what they were spent on, how they were lost. */
    private const KIND = "CASE
        WHEN e.type = 'pending' THEN 'sale'
        WHEN e.type = 'earned' AND e.rule = 'birthday' THEN 'birthday'
        WHEN e.type = 'earned' THEN 'joining'
        WHEN e.type = 'adjustment' AND e.points < 0 THEN 'taken_away'
        WHEN e.type = 'adjustment' AND e.source = 'journey' THEN 'journey'
        WHEN e.type = 'adjustment' AND e.source = 'referral' THEN 'referral'
        WHEN e.type = 'adjustment' THEN 'by_hand'
        WHEN e.type = 'reversed' THEN 'taken_back'
        WHEN e.type = 'redeemed' AND e.points > 0 THEN 'given_back'
        WHEN e.type = 'redeemed' THEN 'redeemed'
        WHEN e.source = 'scheduler' THEN 'lapsed'
        ELSE 'closed'
    END";

    /** Where the sale of a movement was made: the app its invoice (d) came from (a), or the store its online order is of - none for one of no sale. */
    private const CHANNEL = "CASE
        WHEN e.ecommerce_order_id IS NOT NULL OR a.family_key = 'ecommerce' THEN 'store'
        WHEN a.family_key IN ('pos', 'subscriptions') THEN a.family_key
        WHEN e.sales_document_id IS NOT NULL OR e.type IN ('pending', 'reversed') THEN 'sales'
        ELSE ''
    END";

    /** What movements are grouped by besides their kind and their channel: each column and its name. */
    private const PARTS = [
        'programme' => ['programme_id' => 'e.programme_id'],
        'tier'      => ['programme_id' => 'e.programme_id', 'tier_id' => 'm.tier_id'],
        'day'       => ['day' => 'SUBSTR(e.occurred_on, 1, 10)'],
    ];

    /** The programmes the reports are narrowed to that are or were active - those that can have members - by id, with what their points are worth. */
    public function programmes(Workspace $workspace, array $filters): Collection
    {
        return LoyaltyProgramme::query()->seenAt($filters['location_ids'])
            ->where('workspace_id', $workspace->id)
            ->where('status', '!=', LoyaltyProgramme::DRAFT)
            ->when($filters['programme_id'] ?? null, fn ($query, $id) => $query->whereKey((int) $id))
            ->get(['id', 'name', 'redeem_points', 'redeem_value'])
            ->keyBy('id');
    }

    /** The tiers of those programmes, by id, the first level first. */
    public function tiers(Workspace $workspace, array $filters): Collection
    {
        return LoyaltyTier::query()
            ->where('workspace_id', $workspace->id)
            ->whereIn('programme_id', $this->seen($workspace, $filters))
            ->orderBy('level')
            ->get(['id', 'programme_id', 'level', 'name'])
            ->keyBy('id');
    }

    /** The name of programme $id of $workspace's, seen at $locationIds (every one for null). */
    public function programmeName(Workspace $workspace, int $id, ?array $locationIds): ?string
    {
        return $this->programmes($workspace, ['location_ids' => $locationIds, 'programme_id' => $id])->first()?->name;
    }

    /**
     * How the points moved from $from to $to (Y-m-d) - points made usable are
     * no movement, as they were issued before, nor those of two memberships
     * merged into one (Phase J5b) - by what each was, `kind`; by
     * the channel of its sale; and by $by, a programme, the tier its member
     * holds now, or a day: the points added, those taken negative; how many
     * movements; and what those spent took off, in the base currency.
     */
    public function moved(Workspace $workspace, array $filters, string $from, string $to, string $by): Collection
    {
        $parts = self::PARTS[$by];
        $names = implode(', ', array_map(fn (string $column, string $name) => "{$column} AS {$name}", $parts, array_keys($parts)));

        return $this->entries($workspace, $filters)
            ->join('loyalty_memberships as m', 'm.id', '=', 'e.membership_id')
            ->leftJoin('sales_documents as d', 'd.id', '=', 'e.sales_document_id')
            ->leftJoin('apps as a', 'a.id', '=', 'd.source_app_id')
            ->whereNotIn('e.type', [LoyaltyPointEntry::ACTIVATED, LoyaltyPointEntry::MOVED])
            ->where('e.occurred_on', '>=', $from)
            ->where('e.occurred_on', '<', $this->after($to))
            ->groupByRaw(implode(', ', $parts).', '.self::KIND.', '.self::CHANNEL)
            ->selectRaw("{$names}, ".self::KIND.' AS kind, '.self::CHANNEL.' AS channel, SUM(e.points + e.pending) AS points, COUNT(*) AS times, SUM(COALESCE(e.value, 0)) AS worth')
            ->get();
    }

    /** The memberships now, the closed left out, by programme and tier: how many are active and suspended, how many hold points - and points not available yet - and the points they hold. */
    public function standing(Workspace $workspace, array $filters): Collection
    {
        return $this->memberships($workspace, $filters)
            ->where('m.status', '!=', LoyaltyMembership::CLOSED)
            ->groupBy('m.programme_id', 'm.tier_id')
            ->select('m.programme_id', 'm.tier_id')
            ->selectRaw('SUM(CASE WHEN m.status = ? THEN 1 ELSE 0 END) AS active, SUM(CASE WHEN m.status = ? THEN 1 ELSE 0 END) AS suspended', [LoyaltyMembership::ACTIVE, LoyaltyMembership::SUSPENDED])
            ->selectRaw('SUM(CASE WHEN m.available_points + m.pending_points > 0 THEN 1 ELSE 0 END) AS holders, SUM(CASE WHEN m.pending_points > 0 THEN 1 ELSE 0 END) AS waiting, SUM(m.available_points) AS available, SUM(m.pending_points) AS pending')
            ->get();
    }

    /** The memberships begun from $from to $to (Y-m-d), by programme, by the tier they hold now and by day. */
    public function joined(Workspace $workspace, array $filters, string $from, string $to): Collection
    {
        return $this->memberships($workspace, $filters)
            ->where('m.joined_on', '>=', $from)
            ->where('m.joined_on', '<', $this->after($to))
            ->groupByRaw('m.programme_id, m.tier_id, SUBSTR(m.joined_on, 1, 10)')
            ->selectRaw('m.programme_id, m.tier_id, SUBSTR(m.joined_on, 1, 10) AS day, COUNT(*) AS members')
            ->get();
    }

    /** The memberships closed between two moments, by programme, by the tier they held and by the minute. */
    public function closed(Workspace $workspace, array $filters, CarbonInterface $from, CarbonInterface $to): Collection
    {
        return $this->memberships($workspace, $filters)
            ->where('m.status', LoyaltyMembership::CLOSED)
            ->whereBetween('m.closed_at', [$from, $to])
            ->groupByRaw('m.programme_id, m.tier_id, SUBSTR(m.closed_at, 1, 16)')
            ->selectRaw('m.programme_id, m.tier_id, SUBSTR(m.closed_at, 1, 16) AS minute, COUNT(*) AS members')
            ->get();
    }

    /** How many memberships were open as $day (Y-m-d) began, at $moment. */
    public function openBefore(Workspace $workspace, array $filters, string $day, CarbonInterface $moment): int
    {
        return $this->memberships($workspace, $filters)
            ->where('m.joined_on', '<', $day)
            ->where(fn (Builder $query) => $query->where('m.status', '!=', LoyaltyMembership::CLOSED)->orWhere('m.closed_at', '>=', $moment))
            ->count();
    }

    /** The available points, by programme and by the month (Y-m) they expire in - none for those that never do: the points, and the members who hold them. */
    public function expiring(Workspace $workspace, array $filters): Collection
    {
        return $this->lots($workspace, $filters)
            ->groupByRaw('m.programme_id, SUBSTR(l.expires_on, 1, 7)')
            ->selectRaw('m.programme_id, SUBSTR(l.expires_on, 1, 7) AS month, SUM(l.remaining) AS points, COUNT(DISTINCT l.membership_id) AS members')
            ->get();
    }

    /** How many available points expire by $day (Y-m-d). */
    public function expiringBy(Workspace $workspace, array $filters, string $day): int
    {
        return (int) $this->lots($workspace, $filters)->whereNotNull('l.expires_on')->where('l.expires_on', '<', $this->after($day))->sum('l.remaining');
    }

    /**
     * The sales that gave points from $from to $to (Y-m-d), by programme and
     * by the tier their member holds now: how many still hold any of their
     * points, and what was spent on them - each at what it was worth times
     * the share of its points still held, as the tiers measure spending
     * (LoyaltyTierRepository::salesOf()) - one of a membership merged into
     * another, the other's (Phase J5b).
     */
    public function sales(Workspace $workspace, array $filters, string $from, string $to): Collection
    {
        $first = "MIN(CASE WHEN e.type = 'pending' THEN e.occurred_on END)";
        $sales = $this->entries($workspace, $filters)
            ->join('loyalty_memberships as own', 'own.id', '=', 'e.membership_id')
            ->whereNotNull('e.sales_document_id')
            ->where('e.type', '!=', LoyaltyPointEntry::REDEEMED)
            ->groupByRaw('COALESCE(own.merged_into_id, own.id), e.sales_document_id')
            ->selectRaw('COALESCE(own.merged_into_id, own.id) AS membership_id')
            ->selectRaw("SUM(CASE WHEN e.type = 'pending' THEN COALESCE(e.value, 0) ELSE 0 END) AS worth")
            ->selectRaw("SUM(CASE WHEN e.type = 'pending' THEN e.pending ELSE 0 END) AS given")
            ->selectRaw('SUM(e.points + e.pending) AS held')
            ->havingRaw("SUM(CASE WHEN e.type = 'pending' THEN e.pending ELSE 0 END) > 0")
            ->havingRaw("{$first} >= ? AND {$first} < ?", [$from, $this->after($to)]);

        return DB::query()->fromSub($sales, 's')
            ->join('loyalty_memberships as m', 'm.id', '=', 's.membership_id')
            ->groupBy('m.programme_id', 'm.tier_id')
            ->select('m.programme_id', 'm.tier_id')
            ->selectRaw('SUM(CASE WHEN s.held > 0 THEN 1 ELSE 0 END) AS sales, SUM(1.0 * s.worth * s.held / s.given) AS spent')
            ->get();
    }

    /** The moves from tier to tier from $from to $to (Y-m-d), by programme and the tiers left and reached: how many. */
    public function moves(Workspace $workspace, array $filters, string $from, string $to): Collection
    {
        return DB::table('loyalty_tier_changes as c')
            ->where('c.workspace_id', $workspace->id)
            ->whereIn('c.programme_id', $this->seen($workspace, $filters))
            ->where('c.occurred_on', '>=', $from)
            ->where('c.occurred_on', '<', $this->after($to))
            ->groupBy('c.programme_id', 'c.from_tier_id', 'c.to_tier_id')
            ->select('c.programme_id', 'c.from_tier_id', 'c.to_tier_id')
            ->selectRaw('COUNT(*) AS moves')
            ->get();
    }

    private function entries(Workspace $workspace, array $filters): Builder
    {
        return DB::table('loyalty_point_entries as e')->where('e.workspace_id', $workspace->id)->whereIn('e.programme_id', $this->seen($workspace, $filters));
    }

    private function memberships(Workspace $workspace, array $filters): Builder
    {
        return DB::table('loyalty_memberships as m')->where('m.workspace_id', $workspace->id)->whereIn('m.programme_id', $this->seen($workspace, $filters));
    }

    /** The points still to be spent, lot by lot. */
    private function lots(Workspace $workspace, array $filters): Builder
    {
        return $this->memberships($workspace, $filters)->join('loyalty_point_lots as l', 'l.membership_id', '=', 'm.id')->where('l.remaining', '>', 0);
    }

    /** The programmes' ids, as a subquery. */
    private function seen(Workspace $workspace, array $filters): Builder
    {
        return LoyaltyProgramme::query()->seenAt($filters['location_ids'])
            ->where('workspace_id', $workspace->id)
            ->when($filters['programme_id'] ?? null, fn ($query, $id) => $query->whereKey((int) $id))
            ->select('id')
            ->toBase();
    }

    /** The day after $day: a day's column is before it, whatever it keeps after the date. */
    private function after(string $day): string
    {
        return CarbonImmutable::parse($day)->addDay()->toDateString();
    }
}
