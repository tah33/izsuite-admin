<?php

namespace App\Repositories\User;

use App\Models\User\EcommerceOrder;
use App\Models\User\LoyaltyGiftCard;
use App\Models\User\LoyaltyGiftCardEntry;
use App\Models\User\SalesDocument;
use App\Support\Decimal;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

/** Doc 21 Phase H1a: the queries for gift cards' histories (21.27) - and, from Phase H2a, their payments of invoices. */
class LoyaltyGiftCardEntryRepository
{
    public const PER_PAGE = 25;

    /** A page of $card's history, the latest first, with who made each entry and the invoice - or (Doc 21 Phase H2e) online order - it was taken for or given back from. */
    public function page(LoyaltyGiftCard $card, int $page): LengthAwarePaginator
    {
        return LoyaltyGiftCardEntry::query()
            ->where('gift_card_id', $card->id)
            ->with(['creator:id,first_name,last_name', 'salesDocument:id,number', 'ecommerceOrder:id,number'])
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE, ['*'], 'page', $page);
    }

    public function create(array $data): LoyaltyGiftCardEntry
    {
        return LoyaltyGiftCardEntry::query()->create($data);
    }

    /** Doc 21 Phase H2a: what gift cards pay of $invoice - taken for it, less what was given back. */
    public function paidTo(SalesDocument $invoice): string
    {
        $moved = Decimal::sum(LoyaltyGiftCardEntry::query()->where('sales_document_id', $invoice->id)->pluck('amount')->map(fn ($amount) => (string) $amount)->all());

        return bcmul($moved, '-1', 2);
    }

    /** Doc 21 Phase H2a: the gift cards taken as payments of $invoice, the first first - each with its givings back. */
    public function paymentsOf(SalesDocument $invoice): Collection
    {
        return LoyaltyGiftCardEntry::query()
            ->where('sales_document_id', $invoice->id)
            ->where('type', LoyaltyGiftCardEntry::REDEEMED)
            ->with(['giftCard:id,number,last4', 'creator:id,first_name,last_name', 'restorings.creator:id,first_name,last_name'])
            ->orderBy('id')
            ->get();
    }

    /** Doc 21 Phase H2a: one of $invoice's gift card payments, with its givings back. */
    public function findPayment(SalesDocument $invoice, int $id): ?LoyaltyGiftCardEntry
    {
        return LoyaltyGiftCardEntry::query()
            ->where('sales_document_id', $invoice->id)
            ->where('type', LoyaltyGiftCardEntry::REDEEMED)
            ->with('restorings')
            ->find($id);
    }

    /** Doc 21 Phase H2e: the gift cards taken as online order $order was placed, the latest first, each with its card and givings back - for its cancelling to give back what stands of them. */
    public function paymentsOfOrder(EcommerceOrder $order): Collection
    {
        return LoyaltyGiftCardEntry::query()
            ->where('ecommerce_order_id', $order->id)
            ->where('type', LoyaltyGiftCardEntry::REDEEMED)
            ->with(['giftCard:id,number,last4', 'restorings:id,restores_entry_id,amount'])
            ->orderByDesc('id')
            ->get();
    }

    /** Doc 21 Phase H2e: what online order $order's gift cards moved, linked to $invoice - the order's, issued as it is confirmed. */
    public function linkOrderToInvoice(EcommerceOrder $order, SalesDocument $invoice): void
    {
        LoyaltyGiftCardEntry::query()->where('ecommerce_order_id', $order->id)->whereNull('sales_document_id')->update(['sales_document_id' => $invoice->id]);
    }

    /** Doc 21 Phase H2c: $invoice's gift card payments, the latest first, each with its card and givings back - for a return to give back what stands of them. */
    public function paymentsToGiveBack(SalesDocument $invoice): Collection
    {
        return LoyaltyGiftCardEntry::query()
            ->where('sales_document_id', $invoice->id)
            ->where('type', LoyaltyGiftCardEntry::REDEEMED)
            ->with(['giftCard:id,number,last4', 'restorings:id,restores_entry_id,amount'])
            ->orderByDesc('id')
            ->get();
    }
}
