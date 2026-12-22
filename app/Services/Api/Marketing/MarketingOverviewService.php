<?php

namespace App\Services\Api\Marketing;

use App\Models\User\Workspace;
use App\Repositories\User\AudienceRepository;
use App\Repositories\User\CustomerGroupRepository;
use App\Repositories\User\MarketingConsentRepository;
use App\Repositories\User\MarketingOverviewRepository;
use App\Services\Api\Loyalty\LoyaltyOverviewService;
use App\Services\Reports\ReportPeriod;
use App\Services\Shared\BusinessCalendar;
use App\Services\Shared\WorkspaceAccess;
use App\Services\User\Apps\WorkspaceApps;
use App\Support\Decimal;
use Carbon\CarbonImmutable;

/**
 * Marketing's Overview (Doc 21 section 21.4) and its figures on the Dashboard
 * (21.34). Phase A1: its marketing contacts - the active contacts subscribed
 * on at least one channel - and how each channel stands, by 21.5's
 * communication statuses, as they are now. Phase I3a: in a period, what its
 * campaigns and journeys sent, the share the mail service took and the share
 * opened or clicked; what those e-mails brought - conversions and attributed
 * sales, by the day of the purchase: analytical, a part of the sales already
 * made and never added to them; its feedback's scores, for whoever sees
 * feedback; and, while Loyalty is on, its figures, for whoever sees Loyalty.
 */
class MarketingOverviewService
{
    public function __construct(
        protected MarketingConsentRepository $consents,
        protected MarketingOverviewRepository $overview,
        protected MarketingPurchases $purchases,
        protected FeedbackScores $scores,
        protected LoyaltyOverviewService $loyalty,
        protected AudienceRepository $audiences,
        protected CustomerGroupRepository $groups,
        protected ReportPeriod $period,
        protected BusinessCalendar $calendar,
        protected WorkspaceAccess $access,
    ) {}

    /**
     * The Overview: $input is validated (see MarketingOverviewRequest) - its
     * range; location_id and group_id, which narrow every part they have to
     * do with; campaign_id, journey_id, channel, audience_id and currency,
     * the campaigns'; and programme_id, Loyalty's.
     */
    public function show(Workspace $workspace, array $input): array
    {
        [$from, $to] = $this->period->range($workspace, $input['range'] ?? null, $input['date_from'] ?? null, $input['date_to'] ?? null);

        return [
            'from'      => $from,
            'to'        => $to,
            ...$this->contacts($workspace, isset($input['group_id']) ? (int) $input['group_id'] : null),
            'campaigns' => $this->campaigns($workspace, $from, $to, $input),
            'loyalty'   => $this->seesLoyalty($workspace) ? $this->loyalty->figures($workspace, $from, $to, $input) : null,
            'feedback'  => $this->feedback($workspace, $from, $to, $input),
        ];
    }

    /**
     * The Dashboard's figures from $from to $to (the business's days), at
     * $locationId when one is chosen: the campaigns and journeys under way
     * now, and in the range what they brought and the feedback's score.
     * Loyalty's come from its own service.
     */
    public function dashboard(Workspace $workspace, string $from, string $to, ?int $locationId): array
    {
        $filters = ['location_ids' => $this->access->locations(), 'location_id' => $locationId];

        return [
            'under_way' => $this->overview->underWay($workspace, $filters),
            'brought'   => $this->brought($workspace, $from, $to, $filters),
            'feedback'  => $this->feedback($workspace, $from, $to, $filters),
        ];
    }

    /** What it is narrowed to: the campaigns that went out and the journeys that sent an e-mail, at the user's locations; the audiences and customer groups; and Loyalty's programmes, for whoever sees them. */
    public function options(Workspace $workspace): array
    {
        $locations = $this->access->locations();

        return [
            'campaigns'  => $this->overview->campaigns($workspace, $locations),
            'journeys'   => $this->overview->journeys($workspace, $locations),
            'audiences'  => $this->audiences->choices($workspace),
            'groups'     => $this->groups->choices($workspace),
            'programmes' => $this->seesLoyalty($workspace) ? $this->loyalty->options($workspace)['programmes'] : collect(),
        ];
    }

    /**
     * The active contacts - of customer group $groupId, with one - those
     * subscribed on a channel, and each channel's statuses.
     *
     * @return array{contacts: int, marketing_contacts: int, channels: list<array{channel: string, subscribed: int, unsubscribed: int, not_set: int}>}
     */
    private function contacts(Workspace $workspace, ?int $groupId): array
    {
        $statuses = $this->consents->channelStatuses($workspace, $this->calendar->today($workspace)->toDateString(), $groupId ? CustomerGroupRepository::contactsOf($groupId) : null);

        return [
            'contacts'           => $statuses['contacts'],
            'marketing_contacts' => $statuses['reached'],
            'channels'           => collect($statuses['channels'])->map(fn (array $counts, string $channel) => [
                'channel'      => $channel,
                'subscribed'   => $counts['subscribed'],
                // Phase A2c: agreed to online, waiting to be confirmed.
                'pending'      => $counts['pending'],
                'unsubscribed' => $counts['unsubscribed'],
                'suppressed'   => $counts['suppressed'],
                'invalid'      => $counts['invalid'],
                'not_set'      => max(0, $statuses['contacts'] - array_sum($counts)),
            ])->values()->all(),
        ];
    }

    /** What went out in the period - each rate null while there is nothing to take it of - and what it brought. */
    private function campaigns(Workspace $workspace, string $from, string $to, array $filters): array
    {
        $filters = [...$filters, 'location_ids' => $this->access->locations()];
        $emails  = $this->overview->emails($workspace, ...$this->moments($workspace, $from, $to), filters: $filters);
        $handed  = $emails['emails'] + $emails['failed'];

        return [
            ...$emails,
            'delivery_rate'   => $handed > 0 ? round($emails['emails'] * 100 / $handed, 1) : null,
            'engagement_rate' => $emails['emails'] > 0 ? round($emails['engaged'] * 100 / $emails['emails'], 1) : null,
            ...$this->brought($workspace, $from, $to, $filters),
        ];
    }

    /**
     * What the campaigns' e-mails brought: how many of them led to an order
     * or a sale, how many orders and invoices, and what the invoices came to
     * - in the currency chosen, among those in it, or the base one; null
     * for whoever may not see Sales' values.
     *
     * @return array{conversions: int, orders: int, invoices: int, sales: ?string, currency: string}
     */
    private function brought(Workspace $workspace, string $from, string $to, array $filters): array
    {
        $locations = $this->access->locationsAt(isset($filters['location_id']) ? (int) $filters['location_id'] : null);
        $purchases = $this->purchases->between($workspace, ...$this->moments($workspace, $from, $to), locationIds: $locations, filters: $filters);
        $invoiced  = $purchases->whereNotNull('invoice');
        $currency  = $filters['currency'] ?? null;

        return [
            'conversions' => $purchases->pluck('message_id')->unique()->count(),
            'orders'      => $purchases->where('kind', 'order')->count(),
            'invoices'    => $invoiced->count(),
            'sales'       => $this->access->seesValues('sales') ? Decimal::sum($invoiced->map(fn (array $purchase) => $purchase['invoice'][$currency ? 'net' : 'base'])) : null,
            'currency'    => $currency ?? (string) $workspace->base_currency,
        ];
    }

    /** The feedback's scores in the period - null for whoever may not see feedback. */
    private function feedback(Workspace $workspace, string $from, string $to, array $filters): ?array
    {
        if (! $this->access->can('marketing.feedback.view')) {
            return null;
        }

        return $this->scores->of($workspace, [
            'location_ids' => $this->access->locations(), 'location_id' => $filters['location_id'] ?? null, 'group_id' => $filters['group_id'] ?? null, 'from' => $from, 'to' => $to,
        ]);
    }

    private function seesLoyalty(Workspace $workspace): bool
    {
        return WorkspaceApps::for($workspace)->has('loyalty') && $this->access->can('loyalty.loyalty.view');
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} when $from starts and $to ends in the business's time zone */
    private function moments(Workspace $workspace, string $from, string $to): array
    {
        $timezone = $this->calendar->timezone($workspace);

        return [CarbonImmutable::parse($from, $timezone)->startOfDay()->utc(), CarbonImmutable::parse($to, $timezone)->endOfDay()->utc()];
    }
}
