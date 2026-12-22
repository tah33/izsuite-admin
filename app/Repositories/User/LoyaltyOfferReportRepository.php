<?php

namespace App\Repositories\User;

use App\Enums\DocumentType;
use App\Enums\SalesDocumentStatus;
use App\Models\User\Workspace;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Doc 21 Phase J3b: what Loyalty's reports on its coupons, rewards, gift
 * cards and referrals (21.35) count, added up in the database. A sale is at
 * its invoice's location - at its online order's until it has one - and came
 * to its issued invoice before tax, less its credit notes, in the base
 * currency. By the minute, `part` is the minute a row is of, in UTC.
 */
class LoyaltyOfferReportRepository
{
    /** What a coupon (c) is: the business's own, or a code of one customer's own - given for a reward, on a journey, for a referral or otherwise. */
    private const KIND = "CASE
        WHEN c.contact_id IS NULL THEN 'own'
        WHEN EXISTS (SELECT 1 FROM loyalty_reward_redemptions g WHERE g.coupon_id = c.id) THEN 'reward'
        WHEN EXISTS (SELECT 1 FROM marketing_journey_enrolments g WHERE g.coupon_id = c.id) THEN 'journey'
        WHEN EXISTS (SELECT 1 FROM loyalty_referrals g WHERE g.referrer_coupon_id = c.id) THEN 'referral'
        WHEN EXISTS (SELECT 1 FROM loyalty_referrals g WHERE g.referred_coupon_id = c.id) THEN 'referral'
        ELSE 'other'
    END";

    /** What the sale of a row came to - none until its invoice (d) is issued - less what was credited on it (n). */
    private const NET = "CASE WHEN d.status = 'issued' THEN d.base_net_total - COALESCE(n.credited, 0) END";

    /** Where a gift card (g) stood on a day, by what was left on it then (e): as LoyaltyGiftCard::stateOn() says. */
    private const STATE = "CASE
        WHEN g.status != 'active' THEN g.status
        WHEN g.expires_on IS NOT NULL AND g.expires_on < ? THEN 'expired'
        WHEN ROUND(e.balance, 2) <= 0 THEN 'used'
        ELSE 'active'
    END";

    /** What each report's rows are grouped by, and the columns that say it. */
    private const PARTS = [
        'uses'      => ['coupon' => ['kind', 'coupon_id', 'name', 'code'], 'channel' => ['channel'], 'part' => ['part'], 'all' => []],
        'rewards'   => ['reward' => ['reward_id', 'programme_id', 'name', 'kind'], 'programme' => ['programme_id'], 'part' => ['part'], 'all' => []],
        'referrals' => ['programme' => ['programme_id', 'programme'], 'referrer' => ['code_id', 'code', 'referrer'], 'channel' => ['channel'], 'part' => ['part']],
    ];

    /**
     * The coupons taken on sales made from $from to $to, at $locationIds
     * (any, for null), by $by - a coupon, codes of one customer's own
     * together by what they were given for; a channel; the minute; or all of
     * them: the uses that stand, those voided since, the customers, what
     * they took off, and how many of the sales are invoiced and what those
     * came to.
     */
    public function uses(Workspace $workspace, CarbonInterface $from, CarbonInterface $to, ?array $locationIds, string $by = 'all'): Collection
    {
        $own   = fn (string $column) => "CASE WHEN c.contact_id IS NULL THEN c.{$column} END";
        $taken = $this->withSales('loyalty_coupon_redemptions', $workspace, $locationIds)
            ->join('loyalty_coupons as c', 'c.id', '=', 't.coupon_id')
            ->whereBetween('t.redeemed_at', [$from, $to])
            ->selectRaw(self::KIND." AS kind, {$own('id')} AS coupon_id, {$own('name')} AS name, {$own('code')} AS code")
            ->selectRaw('t.channel, SUBSTR(t.redeemed_at, 1, 16) AS part, t.contact_id, t.base_amount, CASE WHEN t.released_at IS NULL THEN 1 ELSE 0 END AS stands, '.self::NET.' AS net');

        return $this->grouped($taken, self::PARTS['uses'][$by])
            ->selectRaw('SUM(u.stands) AS uses, SUM(1 - u.stands) AS voided, COUNT(DISTINCT CASE WHEN u.stands = 1 THEN u.contact_id END) AS customers')
            ->selectRaw('SUM(CASE WHEN u.stands = 1 THEN u.base_amount ELSE 0 END) AS given')
            ->selectRaw('SUM(CASE WHEN u.stands = 1 AND u.net IS NOT NULL THEN 1 ELSE 0 END) AS invoiced, SUM(CASE WHEN u.stands = 1 THEN COALESCE(u.net, 0) ELSE 0 END) AS worth')
            ->get();
    }

    /**
     * The rewards of loyalty programmes $programmeIds redeemed from $from to
     * $to, by $by - a reward, a programme, the minute or all of them: how
     * many, by how many members, their points, those cancelled since; of the
     * codes given for them those used and those not - the cancelled aside -
     * and what the used took off.
     */
    public function rewards(Workspace $workspace, array $programmeIds, CarbonInterface $from, CarbonInterface $to, string $by = 'all'): Collection
    {
        $redeemed = DB::table('loyalty_reward_redemptions as x')
            ->join('loyalty_rewards as r', 'r.id', '=', 'x.reward_id')
            // A code is used once: at most one use of it stands.
            ->leftJoin('loyalty_coupon_redemptions as t', fn (JoinClause $join) => $join->on('t.coupon_id', '=', 'x.coupon_id')->whereNotNull('t.redeemed_at')->whereNull('t.released_at'))
            ->where('x.workspace_id', $workspace->id)
            ->whereIn('r.programme_id', $programmeIds)
            ->whereBetween('x.created_at', [$from, $to])
            ->selectRaw('x.reward_id, r.programme_id, r.name, r.kind, x.membership_id, x.points, x.status, SUBSTR(x.created_at, 1, 16) AS part, t.base_amount, CASE WHEN t.id IS NULL THEN 0 ELSE 1 END AS used');

        return $this->grouped($redeemed, self::PARTS['rewards'][$by])
            ->selectRaw("COUNT(*) AS redeemed, COUNT(DISTINCT u.membership_id) AS members, SUM(u.points) AS points, SUM(CASE WHEN u.status = 'cancelled' THEN 1 ELSE 0 END) AS cancelled")
            ->selectRaw("SUM(u.used) AS used, SUM(CASE WHEN u.status = 'issued' THEN 1 - u.used ELSE 0 END) AS unused, SUM(COALESCE(u.base_amount, 0)) AS given")
            ->get();
    }

    /**
     * The gift cards issued by $day (Y-m-d), by currency and where each stood
     * then: how many, and what they came to by its end - issued for, added or
     * taken off by hand, taken back as their sale was credited, spent and left.
     */
    public function giftCards(Workspace $workspace, string $day): Collection
    {
        return $this->grouped($this->cardsOn($workspace, $day), ['currency', 'state'])
            ->selectRaw('COUNT(*) AS cards, SUM(u.issued) AS issued, SUM(u.adjusted) AS adjusted, SUM(u.taken_back) AS taken_back, SUM(u.spent) AS spent, SUM(u.balance) AS balance')
            ->get();
    }

    /** The gift cards with something left on $day, by currency and the month (Y-m) they expire in - none for those that never do. */
    public function giftCardsExpiring(Workspace $workspace, string $day): Collection
    {
        return $this->grouped($this->cardsOn($workspace, $day), ['currency', 'month'])
            ->whereRaw('ROUND(u.balance, 2) > 0')
            ->selectRaw('COUNT(*) AS cards, SUM(u.balance) AS balance')
            ->get();
    }

    /** Each gift card with something left on $day, the most left first. */
    public function giftCardsLeft(Workspace $workspace, string $day): Collection
    {
        return $this->cardsOn($workspace, $day)
            ->leftJoin('contacts as f', 'f.id', '=', 'g.contact_id')
            ->whereRaw('ROUND(e.balance, 2) > 0')
            ->selectRaw('g.number, f.name AS customer, SUBSTR(g.issued_on, 1, 10) AS issued_on, SUBSTR(g.expires_on, 1, 10) AS expires_on')
            ->orderBy('g.currency')
            ->orderByDesc('e.balance')
            ->orderBy('g.id')
            ->get();
    }

    /**
     * The referrals made from $from to $to, at $locationIds (any, for null),
     * by $by - a referral programme, a referrer, a channel or the minute: how
     * many stand where; what their purchases came to, the disqualified
     * aside; and the codes and the points given for them.
     */
    public function referrals(Workspace $workspace, CarbonInterface $from, CarbonInterface $to, ?array $locationIds, string $by): Collection
    {
        $made = $this->withSales('loyalty_referrals', $workspace, $locationIds)
            ->join('loyalty_referral_programmes as p', 'p.id', '=', 't.referral_programme_id')
            ->leftJoin('loyalty_referral_codes as k', 'k.id', '=', 't.referral_code_id')
            ->leftJoin('contacts as f', 'f.id', '=', 'k.contact_id')
            ->leftJoin('loyalty_point_entries as a', 'a.id', '=', 't.referrer_entry_id')
            ->leftJoin('loyalty_point_entries as b', 'b.id', '=', 't.referred_entry_id')
            ->whereBetween('t.created_at', [$from, $to])
            ->selectRaw('t.referral_programme_id AS programme_id, p.name AS programme, t.referral_code_id AS code_id, k.code, f.name AS referrer, t.channel, t.status, SUBSTR(t.created_at, 1, 16) AS part, '.self::NET.' AS net')
            ->selectRaw('CASE WHEN t.referrer_coupon_id IS NULL THEN 0 ELSE 1 END + CASE WHEN t.referred_coupon_id IS NULL THEN 0 ELSE 1 END AS codes, COALESCE(a.points, 0) + COALESCE(b.points, 0) AS points');
        $standing = fn (string $status) => "SUM(CASE WHEN u.status = '{$status}' THEN 1 ELSE 0 END) AS {$status}";

        return $this->grouped($made, self::PARTS['referrals'][$by])
            ->selectRaw('COUNT(*) AS referrals, '.implode(', ', array_map($standing, ['pending', 'qualified', 'rewarded', 'disqualified'])))
            ->selectRaw("SUM(CASE WHEN u.status = 'disqualified' THEN 0 ELSE COALESCE(u.net, 0) END) AS worth, SUM(u.codes) AS codes, SUM(u.points) AS points")
            ->get();
    }

    /** $workspace's rows of $table (t), each with its sale: its invoice (d), its online order (o) and what was credited on it (n), at $locationIds. */
    private function withSales(string $table, Workspace $workspace, ?array $locationIds): Builder
    {
        $credited = DB::table('sales_documents')
            ->where('workspace_id', $workspace->id)
            ->where('type', DocumentType::CreditNote->value)
            ->where('status', SalesDocumentStatus::Issued->value)
            ->groupBy('source_id')
            ->selectRaw('source_id, SUM(base_net_total) AS credited');

        return DB::table("{$table} as t")
            ->leftJoin('sales_documents as d', 'd.id', '=', 't.sales_document_id')
            ->leftJoin('ecommerce_orders as o', 'o.id', '=', 't.ecommerce_order_id')
            ->leftJoinSub($credited, 'n', 'n.source_id', '=', 'd.id')
            ->where('t.workspace_id', $workspace->id)
            ->when($locationIds !== null, fn (Builder $query) => $query->whereIn(DB::raw('COALESCE(d.location_id, o.location_id)'), $locationIds));
    }

    /** The gift cards (g) issued by $day with what their entries came to by its end (e), and where each stood then. */
    private function cardsOn(Workspace $workspace, string $day): Builder
    {
        $entries = DB::table('loyalty_gift_card_entries as m')
            ->where('m.workspace_id', $workspace->id)
            ->where('m.occurred_on', '<', CarbonImmutable::parse($day)->addDay()->toDateString())
            ->groupBy('m.gift_card_id')
            ->select('m.gift_card_id')
            ->selectRaw("SUM(CASE WHEN m.type = 'issued' THEN m.amount ELSE 0 END) AS issued, SUM(CASE WHEN m.type = 'adjusted' THEN m.amount ELSE 0 END) AS adjusted")
            ->selectRaw("SUM(CASE WHEN m.type = 'credited' THEN 0 - m.amount ELSE 0 END) AS taken_back, SUM(CASE WHEN m.type IN ('redeemed', 'restored') THEN 0 - m.amount ELSE 0 END) AS spent, SUM(m.amount) AS balance");

        return DB::table('loyalty_gift_cards as g')
            ->joinSub($entries, 'e', 'e.gift_card_id', '=', 'g.id')
            ->selectRaw('g.id, g.currency, SUBSTR(g.expires_on, 1, 7) AS month, e.issued, e.adjusted, e.taken_back, e.spent, e.balance, '.self::STATE.' AS state', [$day]);
    }

    /** $rows (u), grouped by $columns - all of them together for none. */
    private function grouped(Builder $rows, array $columns): Builder
    {
        return DB::query()->fromSub($rows, 'u')->when($columns, fn (Builder $query) => $query->groupBy($columns)->select($columns));
    }
}
