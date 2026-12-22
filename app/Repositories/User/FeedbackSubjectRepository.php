<?php

namespace App\Repositories\User;

use App\Enums\DocumentType;
use App\Enums\SalesDocumentStatus;
use App\Models\User\Contact;
use App\Models\User\CustomerSubscription;
use App\Models\User\EcommerceFulfilment;
use App\Models\User\EcommerceOrder;
use App\Models\User\Item;
use App\Models\User\SalesDelivery;
use App\Models\User\SalesDocument;
use App\Models\User\Workspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Doc 21 Phase I1a: what a contact can be asked for feedback about (21.29) -
 * their sales, deliveries, the items they bought and their subscriptions, at
 * the locations given (null: every one). Each query lists the latest first;
 * with an $id, it finds that one alone.
 */
class FeedbackSubjectRepository
{
    /** The most of each kind offered. */
    public const LATEST = 20;

    /** @return list<int> $contact's id and those of the contacts merged into it, whose sales stayed with them */
    public function contactIds(Contact $contact): array
    {
        return [$contact->id, ...Contact::query()->where('workspace_id', $contact->workspace_id)->where('merged_into_id', $contact->id)->pluck('id')->all()];
    }

    /**
     * Their issued invoices - deposits aside. An online order's is left out
     * of the list, as the order is there; found by its id, it comes with it.
     */
    public function invoices(Workspace $workspace, array $contactIds, ?array $locations, ?int $id = null): Collection
    {
        return SalesDocument::query()
            ->where('workspace_id', $workspace->id)
            ->whereIn('contact_id', $contactIds)
            ->where('type', DocumentType::Invoice->value)
            ->where('status', SalesDocumentStatus::Issued->value)
            ->where('is_deposit', false)
            ->atLocations($locations)
            ->when($id !== null, fn (Builder $query) => $query->whereKey($id), fn (Builder $query) => $query->whereDoesntHave('ecommerceOrder'))
            ->with(['posOrder:id,sales_document_id', 'ecommerceOrder:id,sales_document_id'])
            ->orderByDesc('document_date')
            ->orderByDesc('id')
            ->limit(self::LATEST)
            ->get(['id', 'number', 'document_date', 'location_id']);
    }

    /** Their online orders the business took on: confirmed, processing or completed. */
    public function onlineOrders(Workspace $workspace, array $contactIds, ?array $locations, ?int $id = null): Collection
    {
        return EcommerceOrder::query()
            ->where('workspace_id', $workspace->id)
            ->whereIn('contact_id', $contactIds)
            ->whereIn('status', [EcommerceOrder::CONFIRMED, EcommerceOrder::PROCESSING, EcommerceOrder::COMPLETED])
            ->when($locations !== null, fn (Builder $query) => $query->whereIn('location_id', $locations))
            ->when($id !== null, fn (Builder $query) => $query->whereKey($id))
            ->orderByDesc('placed_at')
            ->orderByDesc('id')
            ->limit(self::LATEST)
            ->get(['id', 'number', 'placed_at', 'location_id']);
    }

    /** What Sales delivered to them. */
    public function deliveries(Workspace $workspace, array $contactIds, ?array $locations, ?int $id = null): Collection
    {
        return SalesDelivery::query()
            ->where('workspace_id', $workspace->id)
            ->where('status', SalesDelivery::DELIVERED)
            ->whereHas('order', fn (Builder $query) => $query->whereIn('contact_id', $contactIds))
            ->when($locations !== null, fn (Builder $query) => $query->whereIn('location_id', $locations))
            ->when($id !== null, fn (Builder $query) => $query->whereKey($id))
            ->orderByDesc('delivered_on')
            ->orderByDesc('id')
            ->limit(self::LATEST)
            ->get(['id', 'number', 'delivered_on', 'location_id']);
    }

    /** Their online orders' shipments delivered and pickups collected, each with its order. */
    public function shipments(Workspace $workspace, array $contactIds, ?array $locations, ?int $id = null): Collection
    {
        return EcommerceFulfilment::query()
            ->where('workspace_id', $workspace->id)
            ->whereIn('status', [EcommerceFulfilment::DELIVERED, EcommerceFulfilment::COLLECTED])
            ->whereHas('order', fn (Builder $query) => $query->whereIn('contact_id', $contactIds))
            ->when($locations !== null, fn (Builder $query) => $query->whereIn('location_id', $locations))
            ->when($id !== null, fn (Builder $query) => $query->whereKey($id))
            ->with('order:id,number')
            ->orderByDesc('completed_on')
            ->orderByDesc('id')
            ->limit(self::LATEST)
            ->get(['id', 'ecommerce_order_id', 'kind', 'sequence', 'completed_on', 'location_id']);
    }

    /** The items on their issued invoices - the services among them, or the rest - gift cards aside: each id, name and the day last bought. */
    public function items(Workspace $workspace, array $contactIds, ?array $locations, bool $services, ?int $id = null): Collection
    {
        return DB::table('sales_document_lines as lines')
            ->join('sales_documents as documents', 'documents.id', '=', 'lines.sales_document_id')
            ->join('items', 'items.id', '=', 'lines.item_id')
            ->where('documents.workspace_id', $workspace->id)
            ->whereIn('documents.contact_id', $contactIds)
            ->where('documents.type', DocumentType::Invoice->value)
            ->where('documents.status', SalesDocumentStatus::Issued->value)
            ->when($services, fn (QueryBuilder $query) => $query->where('items.type', Item::TYPE_SERVICE), fn (QueryBuilder $query) => $query->whereNotIn('items.type', [Item::TYPE_SERVICE, Item::TYPE_GIFT_CARD]))
            ->when($locations !== null, fn (QueryBuilder $query) => $query->whereIn('documents.location_id', $locations))
            ->when($id !== null, fn (QueryBuilder $query) => $query->where('items.id', $id))
            ->groupBy('items.id', 'items.name')
            ->select('items.id', 'items.name')
            ->selectRaw('MAX(documents.document_date) AS bought_on')
            ->orderByDesc('bought_on')
            ->orderByDesc('items.id')
            ->limit(self::LATEST)
            ->get();
    }

    /** Their subscriptions that started, each with its plan. */
    public function subscriptions(Workspace $workspace, array $contactIds, ?array $locations, ?int $id = null): Collection
    {
        return CustomerSubscription::query()
            ->where('workspace_id', $workspace->id)
            ->whereIn('contact_id', $contactIds)
            ->where('status', '!=', CustomerSubscription::DRAFT)
            ->when($locations !== null, fn (Builder $query) => $query->whereIn('location_id', $locations))
            ->when($id !== null, fn (Builder $query) => $query->whereKey($id))
            ->with('plan:id,name')
            ->orderByDesc('start_date')
            ->orderByDesc('id')
            ->limit(self::LATEST)
            ->get();
    }
}
