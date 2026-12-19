<?php

namespace App\Services\Api\Loyalty;

use App\Models\User\LoyaltyGiftCardEntry;
use App\Models\User\SalesDocument;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\Shared\RowLockRepository;
use App\Repositories\User\LoyaltyGiftCardEntryRepository;
use App\Repositories\User\LoyaltyGiftCardRepository;
use App\Services\Api\Sales\InvoiceSettlement;
use App\Services\Shared\ActivityLogService;
use App\Support\Decimal;

/**
 * Doc 21 Phase H2e: what stands of an invoice's gift card payments given back
 * to their cards when what it sold is returned and paid back - the latest
 * payment first - up to what the return credits, and the invoice settled
 * after: a Point of Sale return (Phase H2c) or an online order's refund.
 */
class LoyaltyGiftCardReturns
{
    public function __construct(
        protected RowLockRepository $rows,
        protected LoyaltyGiftCardRepository $cards,
        protected LoyaltyGiftCardEntryRepository $entries,
        protected LoyaltyGiftCardLedger $ledger,
        protected InvoiceSettlement $settlement,
    ) {}

    /**
     * Up to $amount given back on $today, each giving back kept with $reason
     * and $link - more of the entry, such as the online order it came from -
     * and logged as from $from. What went back, and to which cards.
     *
     * @return array{amount: string, cards: list<array{card_id: int, number: string, last4: string, amount: string}>}
     */
    public function giveBack(Workspace $workspace, ?User $user, SalesDocument $invoice, string $amount, string $today, string $reason, string $from, array $link = []): array
    {
        // Locked: two returns never give back the same share.
        $invoice = $this->rows->lock($invoice);
        $left    = $amount;
        $cards   = [];

        foreach ($this->entries->paymentsToGiveBack($invoice) as $payment) {
            $back = Decimal::min($payment->standing(), $left);

            if (bccomp($back, '0', 2) <= 0) {
                continue;
            }

            $card    = $this->cards->findLocked($workspace, $payment->gift_card_id);
            $this->ledger->post($workspace, $card, LoyaltyGiftCardEntry::RESTORED, $back, $today, $user, [...$link, 'sales_document_id' => $invoice->id, 'restores_entry_id' => $payment->id, 'reason' => $reason], 'refund');
            $cards[] = ['card_id' => $card->id, 'number' => $card->number, 'last4' => $card->last4, 'amount' => $back];
            $left    = bcsub($left, $back, 2);

            ActivityLogService::record('restored', "Gave {$this->ledger->money($workspace, $card, $back)} back to gift card {$card->number} from {$from}", $card, ['source' => 'api']);

            if (bccomp($left, '0', 2) <= 0) {
                break;
            }
        }

        if ($cards !== []) {
            $this->settlement->settle($invoice);
        }

        return ['amount' => bcsub($amount, $left, 2), 'cards' => $cards];
    }
}
