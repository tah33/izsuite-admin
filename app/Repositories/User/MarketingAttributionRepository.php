<?php

namespace App\Repositories\User;

use App\Enums\DocumentType;
use App\Enums\SalesDocumentStatus;
use App\Models\User\Contact;
use App\Models\User\EcommerceOrder;
use App\Models\User\MarketingCampaign;
use App\Models\User\MarketingCampaignMessage;
use App\Models\User\MarketingEngagement;
use App\Models\User\MarketingSetting;
use App\Models\User\SalesDocument;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Doc 21 Phase D2a: the records a campaign's results (21.17) are worked out
 * from - its e-mails that went, the storefront orders its links brought and
 * its recipients' orders and issued invoices - read, never changed.
 */
class MarketingAttributionRepository
{
    private const CHUNK = 500;

    private const ORDER = ['id', 'number', 'contact_id', 'customer_email', 'sales_document_id', 'marketing_message_id', 'placed_at', 'created_at'];

    private const INVOICE = ['id', 'number', 'contact_id', 'issued_at', 'base_net_total'];

    /** Workspace $workspaceId's attribution period in days: Settings → Marketing's, 7 before any is saved. */
    public function days(int $workspaceId): int
    {
        return (int) (MarketingSetting::query()->where('workspace_id', $workspaceId)->value('attribution_days') ?? 7);
    }

    /** Whether $message's link brought a visit to the business's storefront since $since. */
    public function visitedSince(MarketingCampaignMessage $message, CarbonInterface $since): bool
    {
        return MarketingEngagement::query()->where('message_id', $message->id)->where('type', MarketingEngagement::VISIT)->where('occurred_at', '>=', $since)->exists();
    }

    /** $campaign's e-mails that went: each id, contact, address and sending time. */
    public function sent(MarketingCampaign $campaign): Collection
    {
        return MarketingCampaignMessage::query()->where('campaign_id', $campaign->id)->where('status', MarketingCampaignMessage::SENT)->whereNotNull('sent_at')->get(['id', 'contact_id', 'address', 'sent_at']);
    }

    /** The storefront orders $campaign's links brought - not cancelled. */
    public function linkedOrders(MarketingCampaign $campaign): Collection
    {
        return EcommerceOrder::query()
            ->where('workspace_id', $campaign->workspace_id)
            ->whereIn('marketing_message_id', MarketingCampaignMessage::query()->select('id')->where('campaign_id', $campaign->id))
            ->where('status', '!=', EcommerceOrder::CANCELLED)
            ->get(self::ORDER);
    }

    /**
     * $campaign's recipients' storefront orders placed $from to $to - by their
     * contact or, a guest's making a contact of its own, their e-mail address -
     * that no campaign's link brought, not cancelled.
     */
    public function recipientOrders(MarketingCampaign $campaign, CarbonInterface $from, CarbonInterface $to): Collection
    {
        return EcommerceOrder::query()
            ->where('workspace_id', $campaign->workspace_id)
            ->where(fn (Builder $query) => $query->whereIn('contact_id', $this->recipients($campaign))->orWhereIn('customer_email', $this->addresses($campaign)))
            ->whereNull('marketing_message_id')
            ->where('status', '!=', EcommerceOrder::CANCELLED)
            ->whereBetween('placed_at', [$from, $to])
            ->get(self::ORDER);
    }

    /**
     * $campaign's recipients' invoices issued $from to $to that no storefront
     * order made and no subscription billed: a sale made in Sales or at a till.
     */
    public function recipientInvoices(MarketingCampaign $campaign, CarbonInterface $from, CarbonInterface $to): Collection
    {
        return $this->issued($campaign->workspace_id, DocumentType::Invoice)
            ->whereIn('contact_id', $this->recipients($campaign))
            ->whereBetween('issued_at', [$from, $to])
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('ecommerce_orders')->whereColumn('ecommerce_orders.sales_document_id', 'sales_documents.id'))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('customer_subscription_periods')->whereColumn('customer_subscription_periods.sales_document_id', 'sales_documents.id'))
            ->get(self::INVOICE);
    }

    /** The campaign e-mails - any campaign's - that went to contacts $contactIds by $to: each campaign, contact and sending time. */
    public function touches(int $workspaceId, array $contactIds, CarbonInterface $to): Collection
    {
        return collect(array_chunk($contactIds, self::CHUNK))->flatMap(fn (array $chunk) => MarketingCampaignMessage::query()
            ->where('workspace_id', $workspaceId)
            ->whereIn('contact_id', $chunk)
            ->where('status', MarketingCampaignMessage::SENT)
            ->where('sent_at', '<=', $to)
            ->get(['id', 'campaign_id', 'contact_id', 'sent_at']));
    }

    /** The issued invoices among $ids, by id: each number, contact, issue time and base net total. */
    public function issuedInvoices(int $workspaceId, array $ids): Collection
    {
        return collect(array_chunk($ids, self::CHUNK))
            ->flatMap(fn (array $chunk) => $this->issued($workspaceId, DocumentType::Invoice)->whereIn('id', $chunk)->get(self::INVOICE))
            ->keyBy('id');
    }

    /** What issued credit notes took off invoices $ids - in base currency, by invoice. */
    public function credited(int $workspaceId, array $ids): array
    {
        $credited = [];

        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $this->issued($workspaceId, DocumentType::CreditNote)->whereIn('source_id', $chunk)->groupBy('source_id')
                ->selectRaw('source_id, SUM(base_net_total) as credited')
                ->pluck('credited', 'source_id')
                ->each(function ($amount, $invoiceId) use (&$credited) {
                    $credited[(int) $invoiceId] = (float) $amount;
                });
        }

        return $credited;
    }

    /** When each of contacts $contactIds was first issued an invoice - their first sale - by contact. */
    public function firstSales(int $workspaceId, array $contactIds): array
    {
        $first = [];

        foreach (array_chunk($contactIds, self::CHUNK) as $chunk) {
            $this->issued($workspaceId, DocumentType::Invoice)->whereIn('contact_id', $chunk)->whereNotNull('issued_at')->groupBy('contact_id')
                ->selectRaw('contact_id, MIN(issued_at) as first_at')
                ->pluck('first_at', 'contact_id')
                ->each(function ($at, $contactId) use (&$first) {
                    $first[(int) $contactId] = $at;
                });
        }

        return $first;
    }

    /** Contacts $ids' names, by id. */
    public function contactNames(array $ids): array
    {
        return Contact::query()->whereIn('id', $ids)->pluck('name', 'id')->all();
    }

    /** Workspace $workspaceId's issued documents of $type. */
    private function issued(int $workspaceId, DocumentType $type): Builder
    {
        return SalesDocument::query()->where('workspace_id', $workspaceId)->where('type', $type->value)->where('status', SalesDocumentStatus::Issued->value);
    }

    /** $campaign's recipients' addresses, in small letters as orders keep theirs. */
    private function addresses(MarketingCampaign $campaign): Builder
    {
        return MarketingCampaignMessage::query()->selectRaw('LOWER(address)')->where('campaign_id', $campaign->id)->where('status', MarketingCampaignMessage::SENT)->whereNotNull('contact_id');
    }

    /** $campaign's recipients: the contacts its e-mails went to. */
    private function recipients(MarketingCampaign $campaign): Builder
    {
        return MarketingCampaignMessage::query()->select('contact_id')->where('campaign_id', $campaign->id)->where('status', MarketingCampaignMessage::SENT)->whereNotNull('contact_id');
    }
}
