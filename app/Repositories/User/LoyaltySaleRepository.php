<?php

namespace App\Repositories\User;

use App\Enums\DocumentType;
use App\Enums\SalesDocumentStatus;
use App\Models\User\LoyaltyMembership;
use App\Models\User\LoyaltyPointEntry;
use App\Models\User\LoyaltyPointLot;
use App\Models\User\LoyaltyProgramme;
use App\Models\User\SalesDocument;
use App\Models\User\Workspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Doc 21 Phase F2c: what loyalty points earned from sales read - an
 * invoice's channel and lines, the memberships that earn from it, and what
 * each holds from it so far. A membership merged into another (Phase J5b)
 * has its sales followed there: what it had from them counts as the other's.
 */
class LoyaltySaleRepository
{
    public function workspaceOf(SalesDocument $document): Workspace
    {
        return $document->workspace;
    }

    /** The family of the app that made $document - sales, pos, ecommerce or subscriptions; one whose app is gone counts as Sales'. */
    public function familyOf(SalesDocument $document): string
    {
        $family = $document->source_app_id ? DB::table('apps')->where('id', $document->source_app_id)->value('family_key') : null;

        return $family ?? 'sales';
    }

    /** $document's lines with what earning reads: amounts and tax, and the item's category, brand and kind as the item is now. */
    public function linesOf(SalesDocument $document): Collection
    {
        return DB::table('sales_document_lines as l')
            ->leftJoin('items as i', 'i.id', '=', 'l.item_id')
            ->where('l.sales_document_id', $document->id)
            ->orderBy('l.position')
            ->orderBy('l.id')
            ->get(['l.item_id', 'l.name', 'l.quantity', 'l.unit_price', 'l.amount', 'l.tax_amount', 'l.deposit_invoice_id', 'i.category_id', 'i.brand_id', 'i.type as item_type']);
    }

    /** $programme with what its earning reads: its rules, what it leaves out, and its locations. */
    public function withEarning(LoyaltyProgramme $programme): LoyaltyProgramme
    {
        return $programme->loadMissing(['rules', 'exclusions', 'locations:id']);
    }

    /** The memberships $contactId has in business $workspaceId that are not closed, oldest first. */
    public function openMembershipsOf(int $workspaceId, int $contactId): Collection
    {
        return LoyaltyMembership::query()
            ->where('workspace_id', $workspaceId)
            ->where('contact_id', $contactId)
            ->where('status', '!=', LoyaltyMembership::CLOSED)
            ->orderBy('id')
            ->get(['id']);
    }

    /** The memberships that have points from invoice $invoiceId, oldest first. */
    public function earningFrom(int $invoiceId): Collection
    {
        return LoyaltyMembership::query()
            ->whereIn('id', LoyaltyMembershipRepository::current(LoyaltyPointEntry::query()->where('sales_document_id', $invoiceId)->where('type', '!=', LoyaltyPointEntry::REDEEMED)->select('membership_id')))
            ->orderBy('id')
            ->get(['id']);
    }

    /**
     * What $membership has from invoice $invoiceId: how many entries; the
     * points the sale gave, pending; what it holds of them now - given, less
     * what was taken back - and what of that still waits; and what it was
     * worth, in the base currency, as it gave them (Phase F3a).
     *
     * @return array{entries: int, given: int, held: int, waiting: int, worth: string}
     */
    public function heldFrom(LoyaltyMembership $membership, int $invoiceId): array
    {
        $row = $this->entriesOf($membership)
            ->where('sales_document_id', $invoiceId)
            ->where('type', '!=', LoyaltyPointEntry::REDEEMED)
            ->selectRaw('COUNT(*) as entries, COALESCE(SUM(CASE WHEN type = ? THEN pending ELSE 0 END), 0) as given', [LoyaltyPointEntry::PENDING])
            ->selectRaw('COALESCE(SUM(points + pending), 0) as held, COALESCE(SUM(pending), 0) as waiting')
            ->selectRaw('COALESCE(SUM(CASE WHEN type = ? THEN COALESCE(value, 0) ELSE 0 END), 0) as worth', [LoyaltyPointEntry::PENDING])
            ->toBase()
            ->first();

        return ['entries' => (int) $row->entries, 'given' => (int) $row->given, 'held' => (int) $row->held, 'waiting' => (int) $row->waiting, 'worth' => number_format((float) $row->worth, 2, '.', '')];
    }

    /** Doc 21 Phase G3a: the memberships that spent points on invoice $invoiceId, oldest first. */
    public function redeemingFrom(int $invoiceId): Collection
    {
        return LoyaltyMembership::query()
            ->whereIn('id', LoyaltyMembershipRepository::current(LoyaltyPointEntry::query()->where('sales_document_id', $invoiceId)->where('type', LoyaltyPointEntry::REDEEMED)->select('membership_id')))
            ->orderBy('id')
            ->get(['id']);
    }

    /**
     * Doc 21 Phase G3a: the points $membership spent on invoice $invoiceId, and
     * those given back since - less any taken again.
     *
     * @return array{spent: int, back: int}
     */
    public function redeemedFrom(LoyaltyMembership $membership, int $invoiceId): array
    {
        $row = $this->entriesOf($membership)
            ->where('sales_document_id', $invoiceId)
            ->where('type', LoyaltyPointEntry::REDEEMED)
            ->selectRaw('COALESCE(SUM(CASE WHEN reason LIKE ? THEN -points ELSE 0 END), 0) as spent', ['Redeemed on %'])
            ->selectRaw('COALESCE(SUM(CASE WHEN reason LIKE ? THEN 0 ELSE points END), 0) as back', ['Redeemed on %'])
            ->toBase()
            ->first();

        return ['spent' => (int) $row->spent, 'back' => (int) $row->back];
    }

    /** Doc 21 Phase G3e: the memberships that spent points on online order $orderId before its invoice, oldest first. */
    public function redeemingFromOrder(int $orderId): Collection
    {
        return LoyaltyMembership::query()
            ->whereIn('id', LoyaltyMembershipRepository::current($this->ofOrder($orderId)->select('membership_id')))
            ->orderBy('id')
            ->get(['id']);
    }

    /**
     * Doc 21 Phase G3e: the points $membership spent on online order $orderId
     * before its invoice, and those given back since.
     *
     * @return array{spent: int, back: int}
     */
    public function redeemedFromOrder(LoyaltyMembership $membership, int $orderId): array
    {
        $row = $this->ofOrder($orderId)
            ->whereIn('membership_id', LoyaltyMembershipRepository::withMerged($membership))
            ->selectRaw('COALESCE(SUM(CASE WHEN reason LIKE ? THEN -points ELSE 0 END), 0) as spent', ['Redeemed on %'])
            ->selectRaw('COALESCE(SUM(CASE WHEN reason LIKE ? THEN 0 ELSE points END), 0) as back', ['Redeemed on %'])
            ->toBase()
            ->first();

        return ['spent' => (int) $row->spent, 'back' => (int) $row->back];
    }

    /** Doc 21 Phase G3e: online order $orderId's points entries linked to invoice $invoiceId - the order's, just issued. */
    public function linkOrder(int $orderId, int $invoiceId): void
    {
        $this->ofOrder($orderId)->update(['sales_document_id' => $invoiceId]);
    }

    /** Doc 21 Phase G3e: online order $orderId's Redeemed entries not yet its invoice's. */
    private function ofOrder(int $orderId): Builder
    {
        return LoyaltyPointEntry::query()->where('ecommerce_order_id', $orderId)->whereNull('sales_document_id')->where('type', LoyaltyPointEntry::REDEEMED);
    }

    /** Doc 21 Phase J5b: $membership's entries, with those of the memberships merged into it. */
    private function entriesOf(LoyaltyMembership $membership): Builder
    {
        return LoyaltyPointEntry::query()->whereIn('loyalty_point_entries.membership_id', LoyaltyMembershipRepository::withMerged($membership));
    }

    /** The invoice $membership first earned from, not voided - its first purchase - if any. */
    public function firstSaleOf(LoyaltyMembership $membership): ?int
    {
        $id = $this->entriesOf($membership)
            ->join('sales_documents as d', 'd.id', '=', 'loyalty_point_entries.sales_document_id')
            ->where('loyalty_point_entries.type', LoyaltyPointEntry::PENDING)
            ->where('d.type', DocumentType::Invoice->value)
            ->where('d.status', SalesDocumentStatus::Issued->value)
            ->orderBy('loyalty_point_entries.id')
            ->value('loyalty_point_entries.sales_document_id');

        return $id === null ? null : (int) $id;
    }

    /** The lots invoice $invoiceId's points made available to $membership that still hold points, soonest to expire first. */
    public function lotsOf(LoyaltyMembership $membership, int $invoiceId): Collection
    {
        return LoyaltyPointLot::query()
            ->where('membership_id', $membership->id)
            ->where('remaining', '>', 0)
            ->whereIn('entry_id', $this->entriesOf($membership)->where('sales_document_id', $invoiceId)->where('type', '!=', LoyaltyPointEntry::REDEEMED)->select('id'))
            ->orderByRaw('expires_on is null')
            ->orderBy('expires_on')
            ->orderBy('id')
            ->get();
    }

    /** The programmes with members whose points wait, not closed, with their businesses. */
    public function programmesWaiting(): Collection
    {
        return LoyaltyProgramme::query()
            ->whereIn('id', LoyaltyMembership::query()->where('pending_points', '>', 0)->where('status', '!=', LoyaltyMembership::CLOSED)->select('programme_id'))
            ->with('workspace')
            ->orderBy('id')
            ->get();
    }

    /**
     * Up to $limit of $programme's members and invoices whose points wait
     * though the invoice is settled: paid in full and dated $lastDay or
     * before - its days to return passed - or voided.
     *
     * @return Collection<int, object{membership_id: int, sales_document_id: int}>
     */
    public function settledSales(LoyaltyProgramme $programme, string $lastDay, int $limit): Collection
    {
        return LoyaltyPointEntry::query()
            ->join('sales_documents as d', 'd.id', '=', 'loyalty_point_entries.sales_document_id')
            ->join('loyalty_memberships as m', 'm.id', '=', 'loyalty_point_entries.membership_id')
            ->where('loyalty_point_entries.programme_id', $programme->id)
            ->where('loyalty_point_entries.type', '!=', LoyaltyPointEntry::REDEEMED)
            ->where(fn ($query) => $query->where('d.status', SalesDocumentStatus::Void->value)
                ->orWhere(fn ($query) => $query->where('d.payment_status', 'paid')->where('d.document_date', '<=', $lastDay)))
            ->groupByRaw('COALESCE(m.merged_into_id, m.id), loyalty_point_entries.sales_document_id')
            ->havingRaw('SUM(loyalty_point_entries.pending) > 0')
            ->orderBy('loyalty_point_entries.sales_document_id')
            ->limit($limit)
            ->toBase()
            ->selectRaw('COALESCE(m.merged_into_id, m.id) AS membership_id, loyalty_point_entries.sales_document_id')
            ->get();
    }

    /** $workspace's invoice $id, with what its points read (Doc 21 Phase F2d). */
    public function invoiceFor(Workspace $workspace, int $id): ?SalesDocument
    {
        return $workspace->salesDocuments()->where('type', DocumentType::Invoice->value)->find($id, ['id', 'type', 'status', 'payment_status', 'document_date']);
    }

    /**
     * Each membership's points from invoice $invoiceId, oldest first: its
     * number and programme, the points the sale gave, what it holds of them
     * now and what of that still waits (Doc 21 Phase F2d). Only programmes
     * seen at $locationIds - every one for null - as the members' list.
     */
    public function pointsOfSale(int $invoiceId, ?array $locationIds): Collection
    {
        return DB::table('loyalty_point_entries as e')
            ->join('loyalty_memberships as own', 'own.id', '=', 'e.membership_id')
            ->join('loyalty_memberships as m', 'm.id', '=', DB::raw('COALESCE(own.merged_into_id, own.id)'))
            ->join('loyalty_programmes as p', 'p.id', '=', 'e.programme_id')
            ->where('e.sales_document_id', $invoiceId)
            ->when($locationIds !== null, fn ($query) => $query->whereIn('e.programme_id', LoyaltyProgramme::query()->seenAt($locationIds)->select('id')))
            ->groupBy('m.id', 'm.number', 'p.id', 'p.name', 'p.points_name', 'p.return_days')
            ->orderBy('m.id')
            ->select('m.id as membership_id', 'm.number', 'p.name as programme_name', 'p.points_name', 'p.return_days')
            ->selectRaw('COALESCE(SUM(CASE WHEN e.type = ? THEN e.pending ELSE 0 END), 0) as given', [LoyaltyPointEntry::PENDING])
            ->selectRaw('COALESCE(SUM(e.points + e.pending), 0) as held, COALESCE(SUM(e.pending), 0) as waiting')
            ->get();
    }

    public function membership(int $id): ?LoyaltyMembership
    {
        return LoyaltyMembership::query()->find($id, ['id']);
    }

    public function invoice(int $id): ?SalesDocument
    {
        return SalesDocument::query()->find($id);
    }
}
