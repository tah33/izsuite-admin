<?php

namespace App\Repositories\User;

use App\Enums\DocumentType;
use App\Enums\SalesDocumentStatus;
use App\Models\User\EcommerceOrder;
use App\Models\User\MarketingCampaign;
use App\Models\User\MarketingCampaignMessage;
use App\Models\User\SalesDocument;
use App\Models\User\Workspace;
use App\Support\Decimal;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Doc 21 Phase I3a: what the people campaign e-mails went to bought in a
 * period - every campaign's and journey's e-mails at once, where
 * MarketingAttributionRepository reads one campaign's - at $locationIds, any
 * for null, by each order's or invoice's own location. Read, never changed.
 */
class MarketingPurchaseRepository
{
    private const CHUNK = 500;

    private const ORDER = ['id', 'location_id', 'contact_id', 'customer_email', 'sales_document_id', 'marketing_message_id', 'placed_at'];

    private const TOUCH = ['id', 'campaign_id', 'contact_id', 'address', 'sent_at'];

    /** The storefront orders placed $from to $to that a campaign's link brought - not cancelled. */
    public function linkedOrders(Workspace $workspace, CarbonInterface $from, CarbonInterface $to, ?array $locationIds): Collection
    {
        return $this->orders($workspace, $from, $to, $locationIds)->whereNotNull('marketing_message_id')->get(self::ORDER);
    }

    /**
     * Those placed $from to $to, no campaign's link bringing them, by the
     * people campaign e-mails went to since $since: by their contact or, a
     * guest's making a contact of its own, their e-mail address.
     */
    public function recipientOrders(Workspace $workspace, CarbonInterface $since, CarbonInterface $from, CarbonInterface $to, ?array $locationIds): Collection
    {
        return $this->orders($workspace, $from, $to, $locationIds)
            ->whereNull('marketing_message_id')
            ->where(fn (Builder $query) => $query
                ->whereIn('contact_id', $this->sent($workspace, $since, $to)->select('contact_id'))
                ->orWhereIn('customer_email', $this->sent($workspace, $since, $to)->selectRaw('LOWER(address)')))
            ->get(self::ORDER);
    }

    /**
     * The invoices issued $from to $to to those people that no storefront
     * order made and no subscription billed: sales made in Sales or at a till.
     */
    public function recipientInvoices(Workspace $workspace, CarbonInterface $since, CarbonInterface $from, CarbonInterface $to, ?array $locationIds): Collection
    {
        return SalesDocument::query()
            ->where('workspace_id', $workspace->id)
            ->where('type', DocumentType::Invoice->value)
            ->where('status', SalesDocumentStatus::Issued->value)
            ->whereBetween('issued_at', [$from, $to])
            ->atLocations($locationIds)
            ->whereIn('contact_id', $this->sent($workspace, $since, $to)->select('contact_id'))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('ecommerce_orders')->whereColumn('ecommerce_orders.sales_document_id', 'sales_documents.id'))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('customer_subscription_periods')->whereColumn('customer_subscription_periods.sales_document_id', 'sales_documents.id'))
            ->get(['id', 'location_id', 'contact_id', 'issued_at']);
    }

    /** The campaign e-mails that went $since to $to to contacts $contactIds. */
    public function touches(Workspace $workspace, array $contactIds, CarbonInterface $since, CarbonInterface $to): Collection
    {
        return collect(array_chunk($contactIds, self::CHUNK))
            ->flatMap(fn (array $chunk) => $this->sent($workspace, $since, $to)->whereIn('contact_id', $chunk)->get(self::TOUCH));
    }

    /** Whose the addresses $addresses are, by the campaign e-mails that went to them $since to $to: the contact of each one's latest. */
    public function contactsAt(Workspace $workspace, array $addresses, CarbonInterface $since, CarbonInterface $to): array
    {
        return collect(array_chunk($addresses, self::CHUNK))
            ->flatMap(fn (array $chunk) => $this->sent($workspace, $since, $to)->whereIn('address', $chunk)->orderBy('sent_at')->orderBy('id')->get(['address', 'contact_id']))
            ->mapWithKeys(fn (MarketingCampaignMessage $message) => [mb_strtolower((string) $message->address) => (int) $message->contact_id])
            ->all();
    }

    /** The e-mails $ids, by id. */
    public function messages(array $ids): Collection
    {
        return collect(array_chunk($ids, self::CHUNK))
            ->flatMap(fn (array $chunk) => MarketingCampaignMessage::query()->whereKey($chunk)->get(self::TOUCH))
            ->keyBy('id');
    }

    /** The campaigns $ids - journeys' too - by id: what narrows what they brought. */
    public function campaigns(array $ids): Collection
    {
        return MarketingCampaign::query()->whereKey($ids)->get(['id', 'name', 'journey_id', 'audience_id', 'channel'])->keyBy('id');
    }

    /**
     * What invoices $ids came to, net of tax, by id: in their own currency
     * and the base one, less their issued credit notes - with whose each is
     * and when it was issued. Those not issued are left out.
     *
     * @return array<int, array{contact_id: ?int, issued_at: ?CarbonInterface, currency: string, net: string, base: string}>
     */
    public function values(Workspace $workspace, array $ids): array
    {
        $values = [];

        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $credited = $this->issued($workspace, DocumentType::CreditNote)
                ->whereIn('source_id', $chunk)
                ->groupBy('source_id')
                ->selectRaw('source_id, SUM(net_total) AS net, SUM(base_net_total) AS base')
                ->toBase()
                ->get()
                ->keyBy('source_id');

            foreach ($this->issued($workspace, DocumentType::Invoice)->whereKey($chunk)->get(['id', 'contact_id', 'issued_at', 'currency', 'net_total', 'base_net_total']) as $invoice) {
                $values[$invoice->id] = [
                    'contact_id' => $invoice->contact_id,
                    'issued_at'  => $invoice->issued_at,
                    'currency'   => $invoice->currency,
                    'net'        => $this->less($invoice->net_total, $credited[$invoice->id]->net ?? 0),
                    'base'       => $this->less($invoice->base_net_total, $credited[$invoice->id]->base ?? 0),
                ];
            }
        }

        return $values;
    }

    /** Which of contacts $contactIds are in customer group $groupId now. */
    public function inGroup(int $groupId, array $contactIds): array
    {
        return collect(array_chunk($contactIds, self::CHUNK))
            ->flatMap(fn (array $chunk) => DB::table('customer_group_contacts')->where('customer_group_id', $groupId)->whereIn('contact_id', $chunk)->pluck('contact_id'))
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** $amount less $credited, at least nothing. */
    private function less(mixed $amount, mixed $credited): string
    {
        $left = bcsub(Decimal::of($amount), Decimal::of($credited), 2);

        return bccomp($left, '0', 2) > 0 ? $left : '0.00';
    }

    /** $workspace's storefront orders placed $from to $to, not cancelled. */
    private function orders(Workspace $workspace, CarbonInterface $from, CarbonInterface $to, ?array $locationIds): Builder
    {
        return EcommerceOrder::query()
            ->where('workspace_id', $workspace->id)
            ->where('status', '!=', EcommerceOrder::CANCELLED)
            ->whereBetween('placed_at', [$from, $to])
            ->when($locationIds !== null, fn (Builder $query) => $query->whereIn('location_id', $locationIds));
    }

    /** $workspace's campaign e-mails that went $since to $to, to a contact it still has. */
    private function sent(Workspace $workspace, CarbonInterface $since, CarbonInterface $to): Builder
    {
        return MarketingCampaignMessage::query()
            ->where('workspace_id', $workspace->id)
            ->where('status', MarketingCampaignMessage::SENT)
            ->whereBetween('sent_at', [$since, $to])
            ->whereNotNull('contact_id');
    }

    /** $workspace's issued documents of $type. */
    private function issued(Workspace $workspace, DocumentType $type): Builder
    {
        return SalesDocument::query()->where('workspace_id', $workspace->id)->where('type', $type->value)->where('status', SalesDocumentStatus::Issued->value);
    }
}
