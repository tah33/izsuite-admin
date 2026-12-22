<?php

namespace App\Services\Api\Marketing;

use App\Models\User\EcommerceOrder;
use App\Models\User\MarketingCampaign;
use App\Models\User\MarketingCampaignMessage;
use App\Models\User\Workspace;
use App\Repositories\User\MarketingAttributionRepository;
use App\Repositories\User\MarketingPurchaseRepository;
use App\Services\Api\Marketing\Concerns\CountsNewCustomers;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Doc 21 Phase I3a: what campaign e-mails - campaigns' and journeys' -
 * brought in a period, by attribution (21.17) as MarketingCampaignAttribution
 * works it out for one campaign: a storefront order by the link it came by;
 * else a recipient's order, or an invoice issued to them in Sales or at a
 * till, put down to the latest campaign e-mail to reach them before it, when
 * that went within the attribution period. Each purchase goes to one e-mail,
 * so none is counted twice. The period is the purchase's - an order's
 * placing, an invoice's issue - and so is the location; or, for the reports
 * (Phase J1), what the e-mails of a period have brought since. Analytical:
 * no sale is changed, copied or added.
 */
class MarketingPurchases
{
    use CountsNewCustomers;

    public function __construct(
        protected MarketingAttributionRepository $attribution,
        protected MarketingPurchaseRepository $purchases,
    ) {}

    /**
     * Each purchase from $start to $end at $locationIds (any, for null) that
     * a campaign e-mail brought, as $filters narrow it: campaign_id,
     * journey_id, audience_id and channel by the e-mail's campaign, group_id
     * by the customer it went to, currency by the invoice's.
     *
     * @return Collection<int, array{kind: string, id: int, at: CarbonInterface, location_id: ?int, method: string, message_id: int, sent_at: CarbonInterface, campaign_id: int, person: ?int, invoice: ?array{contact_id: ?int, issued_at: ?CarbonInterface, currency: string, net: string, base: string}}>
     */
    public function between(Workspace $workspace, CarbonImmutable $start, CarbonImmutable $end, ?array $locationIds, array $filters = []): Collection
    {
        return $this->valued($workspace, $this->byLink($workspace, $start, $end, $locationIds)->merge($this->byPeriod($workspace, $start, $end, $locationIds)), $filters);
    }

    /**
     * Each purchase at $locationIds (any, for null) that the campaign e-mails
     * which went from $start to $end have brought since: by link whenever it
     * was, else within the attribution period - as between() has them.
     */
    public function ofEmails(Workspace $workspace, CarbonImmutable $start, CarbonImmutable $end, ?array $locationIds, array $filters = []): Collection
    {
        $until = $end->addDays($this->attribution->days($workspace->id));
        $found = $this->byLink($workspace, $start, $until->max(now()), $locationIds)->merge($this->byPeriod($workspace, $start, $until, $locationIds));

        return $this->valued($workspace, $found->filter(fn (array $purchase) => $purchase['sent_at']->betweenIncluded($start, $end)), $filters);
    }

    /** How many of the people who made $purchases had their first sale with one of them. */
    public function newCustomers(Workspace $workspace, Collection $purchases): int
    {
        return $this->countNewCustomers($workspace, $purchases->whereNotNull('invoice'));
    }

    /** Those of $found that $filters ask for, each with what its invoice came to. */
    private function valued(Workspace $workspace, Collection $found, array $filters): Collection
    {
        $campaigns = $this->purchases->campaigns($found->pluck('campaign_id')->unique()->values()->all());
        $found     = $found->filter(fn (array $purchase) => $this->from($campaigns->get($purchase['campaign_id']), $filters));

        if ($groupId = $filters['group_id'] ?? null) {
            $members = array_flip($this->purchases->inGroup((int) $groupId, $found->pluck('person')->filter()->unique()->values()->all()));
            $found   = $found->filter(fn (array $purchase) => isset($members[$purchase['person']]));
        }

        $values   = $this->purchases->values($workspace, $found->pluck('invoice_id')->filter()->unique()->values()->all());
        $currency = $filters['currency'] ?? null;

        return $found
            ->map(fn (array $purchase) => [...$purchase, 'invoice' => $values[$purchase['invoice_id']] ?? null])
            ->when($currency, fn (Collection $found) => $found->filter(fn (array $purchase) => ($purchase['invoice']['currency'] ?? null) === $currency))
            ->values();
    }

    /** The storefront orders campaign links brought. */
    private function byLink(Workspace $workspace, CarbonImmutable $start, CarbonImmutable $end, ?array $locationIds): Collection
    {
        $orders   = $this->purchases->linkedOrders($workspace, $start, $end, $locationIds)->toBase();
        $messages = $this->purchases->messages($orders->pluck('marketing_message_id')->unique()->values()->all());

        return $orders
            ->map(fn (EcommerceOrder $order) => ($message = $messages->get($order->marketing_message_id)) ? $this->purchase('order', $order, $order->placed_at, $order->sales_document_id, 'link', $message) : null)
            ->filter()
            ->values();
    }

    /** The recipients' orders and invoices no link brought, each put down to the latest e-mail before it. */
    private function byPeriod(Workspace $workspace, CarbonImmutable $start, CarbonImmutable $end, ?array $locationIds): Collection
    {
        $days     = $this->attribution->days($workspace->id);
        $since    = $start->subDays($days);
        $orders   = $this->purchases->recipientOrders($workspace, $since, $start, $end, $locationIds)->toBase();
        $invoices = $this->purchases->recipientInvoices($workspace, $since, $start, $end, $locationIds)->toBase();
        $touches  = $this->touches($workspace, $orders->pluck('contact_id')->merge($invoices->pluck('contact_id')), $since, $end);

        // An order of a contact no e-mail went to is the recipient's whose address it gives: a guest's makes a contact of its own.
        $guests  = $orders->reject(fn (EcommerceOrder $order) => $touches->has($order->contact_id ?? 0))->pluck('customer_email')->filter()->map(fn (string $email) => mb_strtolower($email))->unique()->values()->all();
        $people  = $guests === [] ? [] : $this->purchases->contactsAt($workspace, $guests, $since, $end);
        $touches = $touches->union($this->touches($workspace, collect($people)->values()->reject(fn (int $id) => $touches->has($id)), $since, $end));
        $who     = fn (EcommerceOrder $order) => $touches->has($order->contact_id ?? 0) ? $order->contact_id : ($people[mb_strtolower((string) $order->customer_email)] ?? null);

        return $orders->map(fn (EcommerceOrder $order) => ($message = $this->latest($touches->get($who($order) ?? 0), $order->placed_at, $days)) ? $this->purchase('order', $order, $order->placed_at, $order->sales_document_id, 'period', $message) : null)
            ->merge($invoices->map(fn ($invoice) => ($message = $this->latest($touches->get($invoice->contact_id), $invoice->issued_at, $days)) ? $this->purchase('invoice', $invoice, $invoice->issued_at, $invoice->id, 'period', $message) : null))
            ->filter()
            ->values();
    }

    /** The campaign e-mails that went to contacts $contactIds, by contact, the earliest first. */
    private function touches(Workspace $workspace, Collection $contactIds, CarbonInterface $since, CarbonInterface $to): Collection
    {
        return $this->purchases->touches($workspace, $contactIds->filter()->unique()->values()->all(), $since, $to)
            ->sortBy(fn (MarketingCampaignMessage $touch) => $touch->sent_at->getTimestamp())
            ->groupBy('contact_id');
    }

    /** The latest of $touches at or before $at, when it went at most $days days before. */
    private function latest(?Collection $touches, CarbonInterface $at, int $days): ?MarketingCampaignMessage
    {
        $latest = $touches?->filter(fn (MarketingCampaignMessage $touch) => $touch->sent_at->lte($at))->last();

        return $latest && $latest->sent_at->copy()->addDays($days)->gte($at) ? $latest : null;
    }

    /** Order or invoice $record, made at $at, put down to e-mail $message by $method. */
    private function purchase(string $kind, Model $record, CarbonInterface $at, ?int $invoiceId, string $method, MarketingCampaignMessage $message): array
    {
        return [
            'kind'   => $kind, 'id' => $record->id, 'at' => $at, 'location_id' => $record->location_id, 'invoice_id' => $invoiceId, 'method' => $method,
            'message_id' => $message->id, 'sent_at' => $message->sent_at, 'campaign_id' => (int) $message->campaign_id, 'person' => $message->contact_id,
        ];
    }

    /** Whether $campaign is one $filters ask for. */
    private function from(?MarketingCampaign $campaign, array $filters): bool
    {
        return $campaign !== null
            && (empty($filters['campaign_id']) || $campaign->id === (int) $filters['campaign_id'])
            && (empty($filters['journey_id']) || $campaign->journey_id === (int) $filters['journey_id'])
            && (empty($filters['audience_id']) || $campaign->audience_id === (int) $filters['audience_id'])
            && (empty($filters['channel']) || $campaign->channel === $filters['channel']);
    }
}
