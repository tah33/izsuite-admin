<?php

namespace App\Services\Api\Marketing;

use App\Models\User\EcommerceOrder;
use App\Models\User\MarketingCampaign;
use App\Models\User\MarketingCampaignMessage;
use App\Models\User\Workspace;
use App\Repositories\User\MarketingAttributionRepository;
use App\Repositories\User\MarketingCampaignRepository;
use App\Repositories\User\MarketingEngagementRepository;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Doc 21 Phase D2a: campaign attribution (21.17) - the orders and sales a
 * campaign brought, worked out from the records whenever asked; no sale is
 * ever changed or copied.
 * - By link: a storefront order placed with the campaign e-mail's link, the
 *   storefront keeping it for the attribution period after the visit.
 * - By period: else a recipient's storefront order, or an invoice issued to
 *   them in Sales or at a till, within the attribution period after their
 *   e-mail - an order theirs by its contact or their e-mail address - when
 *   the campaign's was the latest campaign e-mail to reach
 *   them before it. A subscription's invoices are left out: they come
 *   without the customer acting.
 * Its sales are issued invoices' base net totals less their credit notes;
 * an order not invoiced yet is counted, its value not.
 */
class MarketingCampaignAttribution
{
    public function __construct(
        protected MarketingCampaignRepository $campaigns,
        protected MarketingAttributionRepository $attribution,
        protected MarketingEngagementRepository $engagements,
    ) {}

    /**
     * The id of the campaign e-mail $token names, for a storefront order of
     * workspace $workspaceId: when it is the workspace's and its link
     * brought a visit within the attribution period - null otherwise.
     */
    public function messageFor(int $workspaceId, ?string $token): ?int
    {
        $message = $token ? $this->engagements->messageByToken($token) : null;

        if (! $message || (int) $message->workspace_id !== $workspaceId) {
            return null;
        }

        return $this->attribution->visitedSince($message, now()->subDays($this->attribution->days($workspaceId))) ? $message->id : null;
    }

    /**
     * Campaign $id's results.
     *
     * @return array{sent: int, days: int, orders: int, invoices: int, sales: float, currency: string, new_customers: int, converted: int, rate: ?float, latest: Collection}
     */
    public function results(Workspace $workspace, int $id): array
    {
        $campaign  = $this->campaigns->findFor($workspace, $id) ?? abort(404, 'Campaign not found.');
        $days      = $this->attribution->days($workspace->id);
        $sent      = $this->attribution->sent($campaign);
        $purchases = $sent->isEmpty() ? collect() : $this->purchases($campaign, $sent, $days);
        $invoices  = $this->attribution->issuedInvoices($workspace->id, $purchases->pluck('invoice_id')->filter()->unique()->values()->all());
        $credited  = $this->attribution->credited($workspace->id, $invoices->keys()->all());

        $purchases = $purchases->map(function (array $purchase) use ($invoices, $credited) {
            $invoice = $invoices->get($purchase['invoice_id']);

            return [...$purchase, 'invoice' => $invoice, 'value' => $invoice ? max(0.0, round((float) $invoice->base_net_total - ($credited[$invoice->id] ?? 0), 2)) : null];
        });
        $invoiced  = $purchases->whereNotNull('invoice');
        $converted = $purchases->pluck('message_id')->unique()->count();

        return [
            'sent'          => $sent->count(),
            'days'          => $days,
            'orders'        => $purchases->where('kind', 'order')->count(),
            'invoices'      => $invoiced->count(),
            'sales'         => round($invoiced->sum('value'), 2),
            'currency'      => (string) $workspace->base_currency,
            'new_customers' => $this->newCustomers($workspace, $invoiced),
            'converted'     => $converted,
            'rate'          => $sent->isEmpty() ? null : round($converted * 100 / $sent->count(), 1),
            'latest'        => $this->latest($purchases),
        ];
    }

    /**
     * What $campaign brought: its links' orders, then its recipients' orders
     * and invoices within $days days of their e-mails ($sent).
     */
    private function purchases(MarketingCampaign $campaign, Collection $sent, int $days): Collection
    {
        $messages = $sent->keyBy('id');
        $linked   = $this->attribution->linkedOrders($campaign)->toBase()
            ->map(fn (EcommerceOrder $order) => $this->order($order, 'link', (int) $order->marketing_message_id, $messages->get($order->marketing_message_id)?->contact_id));
        $from     = $sent->min('sent_at')->copy();
        $to       = $sent->max('sent_at')->copy()->addDays($days);
        $orders   = $this->attribution->recipientOrders($campaign, $from, $to);
        $invoices = $this->attribution->recipientInvoices($campaign, $from, $to);
        $people   = $sent->filter(fn (MarketingCampaignMessage $message) => $message->contact_id)->mapWithKeys(fn (MarketingCampaignMessage $message) => [Str::lower((string) $message->address) => (int) $message->contact_id]);
        $known    = $people->flip();
        $who      = fn (EcommerceOrder $order) => $known->has($order->contact_id) ? (int) $order->contact_id : ($people[Str::lower((string) $order->customer_email)] ?? null);
        $contacts = $orders->toBase()->map($who)->merge($invoices->pluck('contact_id'))->filter()->unique()->values()->all();
        $touches  = $this->attribution->touches((int) $campaign->workspace_id, $contacts, $to)->sortBy(fn ($touch) => $touch->sent_at->getTimestamp())->groupBy('contact_id');
        $touch    = fn (?int $contactId, CarbonInterface $at) => $this->touch($touches->get($contactId), $at, (int) $campaign->id, $days);

        $period = $orders->toBase()->map(fn (EcommerceOrder $order) => ($message = $touch($who($order), $order->placed_at)) ? $this->order($order, 'period', $message->id, $who($order)) : null)
            ->merge($invoices->toBase()->map(fn ($invoice) => ($message = $touch($invoice->contact_id, $invoice->issued_at)) ? [
                'kind' => 'invoice', 'id' => $invoice->id, 'number' => $invoice->number, 'contact_id' => $invoice->contact_id, 'person' => $invoice->contact_id,
                'at'   => $invoice->issued_at, 'method' => 'period', 'message_id' => $message->id, 'invoice_id' => $invoice->id,
            ] : null));

        return collect($linked)->merge($period->filter())->values();
    }

    /**
     * The e-mail a purchase at $at is put down to by period: the latest of
     * the contact's campaign e-mails ($touches) before it, when that is
     * campaign $campaignId's and was sent at most $days days before.
     */
    private function touch(?Collection $touches, CarbonInterface $at, int $campaignId, int $days): ?MarketingCampaignMessage
    {
        $latest = $touches?->filter(fn (MarketingCampaignMessage $touch) => $touch->sent_at->lte($at))->last();

        return $latest && (int) $latest->campaign_id === $campaignId && $latest->sent_at->copy()->addDays($days)->gte($at) ? $latest : null;
    }

    /**
     * Storefront order $order as a purchase, put down to e-mail $messageId by
     * $method - its recipient contact $person: a guest's order has a contact
     * of its own.
     */
    private function order(EcommerceOrder $order, string $method, int $messageId, ?int $person): array
    {
        return [
            'kind' => 'order', 'id' => $order->id, 'number' => $order->number, 'contact_id' => $order->contact_id, 'person' => $person,
            'at'   => $order->placed_at ?? $order->created_at, 'method' => $method, 'message_id' => $messageId, 'invoice_id' => $order->sales_document_id,
        ];
    }

    /**
     * How many of the people invoiced ($invoiced) had their first sale from
     * the campaign: no invoice issued before to them - the recipient's contact
     * or the one their order made.
     */
    private function newCustomers(Workspace $workspace, Collection $invoiced): int
    {
        $contacts = fn (Collection $purchases) => $purchases->flatMap(fn (array $purchase) => [$purchase['person'], $purchase['invoice']->contact_id])->filter()->map(fn ($id) => (int) $id)->unique();
        $first    = $this->attribution->firstSales($workspace->id, $contacts($invoiced)->values()->all());

        return $invoiced->groupBy(fn (array $purchase) => (int) ($purchase['person'] ?? $purchase['invoice']->contact_id))
            ->filter(function (Collection $purchases) use ($contacts, $first) {
                $earliest = $contacts($purchases)->map(fn (int $id) => isset($first[$id]) ? Carbon::parse($first[$id]) : null)->filter()->min();

                return $earliest && $earliest->gte($purchases->min(fn (array $purchase) => $purchase['invoice']->issued_at));
            })->count();
    }

    /** The ten latest purchases, with their customers' names. */
    private function latest(Collection $purchases): Collection
    {
        $latest = $purchases->sortByDesc(fn (array $purchase) => $purchase['at']?->getTimestamp() ?? 0)->take(10)->values();
        $names  = $this->attribution->contactNames($latest->pluck('contact_id')->filter()->unique()->values()->all());

        return $latest->map(fn (array $purchase) => [...$purchase, 'contact' => $names[$purchase['contact_id']] ?? null]);
    }
}
