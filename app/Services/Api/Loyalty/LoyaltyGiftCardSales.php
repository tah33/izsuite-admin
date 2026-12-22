<?php

namespace App\Services\Api\Loyalty;

use App\Enums\DocumentType;
use App\Enums\SalesDocumentStatus;
use App\Jobs\SendGiftCardEmail;
use App\Models\User\EcommerceOrderEmail;
use App\Models\User\LoyaltyGiftCard;
use App\Models\User\LoyaltyGiftCardEntry;
use App\Models\User\SalesDocument;
use App\Models\User\SalesDocumentLine;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\EcommerceOrderRepository;
use App\Repositories\User\LoyaltyGiftCardRepository;
use App\Repositories\User\SalesDocumentRepository;
use App\Services\Api\Ecommerce\StoreOrderMailer;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\BusinessCalendar;
use App\Support\Decimal;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Doc 21 Phase H2g (21.27): gift cards sold - a sale apart from taking a card
 * as a payment. An item of the kind Gift Card on an invoice - of Sales, the
 * Point of Sale or the online store - gives a card for each whole unit of its
 * line once the invoice is paid: active, worth the line's price, in the
 * invoice's currency, for its customer, its code e-mailed to them.
 *
 * Its credit notes take back as many of the line's cards, the latest first:
 * each still worth all it was sold for is emptied and disabled, kept with its
 * history; one used is not credited (CreditNoteLines asks creditable()).
 * Voiding the invoice takes back all of them. A credit note voided gives new
 * cards - those taken back stay so; a payment deleted leaves the cards given,
 * for the business to disable by hand.
 *
 * Followed inside the transaction that settles, credits, issues or voids the
 * invoice (InvoiceSettlement, SalesDocumentFlow) - which writes the invoice's
 * row first, so it is locked: a unit never gets two cards.
 */
class LoyaltyGiftCardSales
{
    public function __construct(
        protected LoyaltyGiftCardRepository $cards,
        protected SalesDocumentRepository $documents,
        protected LoyaltyGiftCardService $giftCards,
        protected LoyaltyGiftCardLedger $ledger,
        protected BusinessCalendar $calendar,
        protected EcommerceOrderRepository $orders,
        protected StoreOrderMailer $storeMails,
    ) {}

    /** $invoice's gift cards as it stands now: given once it is paid, for each whole unit not credited; taken back as it is credited or voided. */
    public function follow(SalesDocument $invoice): void
    {
        if ($invoice->type !== DocumentType::Invoice || $invoice->status === SalesDocumentStatus::Draft) {
            return;
        }

        $lines = $this->documents->giftCardLinesOf($invoice);

        if ($lines->isEmpty()) {
            return;
        }

        $workspace = $invoice->workspace;
        $credited  = $this->creditedOf($invoice);
        $standing  = $this->cards->standingOf($invoice)->groupBy('sales_document_line_id');
        $void      = $invoice->status === SalesDocumentStatus::Void;
        // Settled in full - 'refunded' once all its money came back, what is left credited as well.
        $paid      = $invoice->status === SalesDocumentStatus::Issued && in_array($invoice->payment_status, ['paid', 'refunded'], true);
        $given     = [];

        foreach ($lines as $line) {
            $due  = $void ? 0 : max(0, $this->whole($line->quantity) - ($credited[$line->id] ?? 0));
            $held = $standing->get($line->id, collect());

            if ($held->count() > $due) {
                $this->takeBack($workspace, $invoice, $held, $held->count() - $due, $void);
            } elseif ($paid && $held->count() < $due && bccomp((string) $line->unit_price, '0', 2) > 0) {
                for ($count = $held->count(); $count < $due; $count++) {
                    $given[] = $this->give($workspace, $invoice, $line)->id;
                }
            }
        }

        // Its customer has the codes by e-mail, once the change is saved - (Phase H2j) an online order's under its
        // store's name, kept with the order as its other e-mails are.
        if ($given !== []) {
            $order = $this->orders->ofInvoice($invoice);

            if ($order) {
                $this->storeMails->queue($order, EcommerceOrderEmail::GIFT_CARDS_DELIVERED, null, ['cards' => $given]);
            } elseif ($invoice->customer_snapshot['email'] ?? null) {
                SendGiftCardEmail::dispatch($workspace->id, $given)->afterCommit();
            }
        }
    }

    /**
     * What a sale made at the till hands its customer (Phase H2i): each card
     * its invoice sold that stands, with its code - the sale's answer gives
     * them, and its receipt's first copy - and how many more its Gift Card
     * lines give once it is paid in full: paid in part, or by a payment that
     * waits to be confirmed, it gives none yet.
     *
     * @return array{cards: Collection<int, LoyaltyGiftCard>, owed: int}
     */
    public function handOver(SalesDocument $invoice): array
    {
        $lines = $this->documents->giftCardLinesOf($invoice);

        if ($lines->isEmpty()) {
            return ['cards' => collect(), 'owed' => 0];
        }

        $cards = $this->cards->standingWithCodes($invoice);

        // A Point of Sale invoice waiting for its payment owes them too (Doc 18 section 18.10).
        if ($invoice->type !== DocumentType::Invoice || ! in_array($invoice->status, [SalesDocumentStatus::Issued, SalesDocumentStatus::PaymentPending], true)) {
            return ['cards' => $cards, 'owed' => 0];
        }

        $credited = $this->creditedOf($invoice);
        $held     = $cards->countBy('sales_document_line_id');
        $owed     = 0;

        foreach ($lines as $line) {
            if (bccomp((string) $line->unit_price, '0', 2) > 0) {
                $owed += max(0, $this->whole($line->quantity) - ($credited[$line->id] ?? 0) - ($held[$line->id] ?? 0));
            }
        }

        return ['cards' => $cards, 'owed' => $owed];
    }

    /**
     * How many cards a credit note may take of each of $invoice's Gift Card
     * lines - [line id => cards]: its whole units not credited yet, less its
     * cards used.
     *
     * @return array<int, int>
     */
    public function creditable(SalesDocument $invoice): array
    {
        $lines = $this->documents->giftCardLinesOf($invoice);

        if ($lines->isEmpty()) {
            return [];
        }

        $credited  = $this->creditedOf($invoice);
        $standing  = $this->cards->standingOf($invoice)->groupBy('sales_document_line_id');
        $creditable = [];

        foreach ($lines as $line) {
            $used = $standing->get($line->id, collect())->reject(fn (LoyaltyGiftCard $card) => $this->unused($card))->count();
            $creditable[$line->id] = max(0, $this->whole($line->quantity) - ($credited[$line->id] ?? 0) - $used);
        }

        return $creditable;
    }

    /** The first card sold on $invoice that stands and has been used - none: what refuses voiding it. */
    public function usedOf(SalesDocument $invoice): ?LoyaltyGiftCard
    {
        return $this->cards->standingOf($invoice)->first(fn (LoyaltyGiftCard $card) => ! $this->unused($card));
    }

    /** A card for a unit of $line: active, worth its price, in $invoice's currency, for its customer. */
    private function give(Workspace $workspace, SalesDocument $invoice, SalesDocumentLine $line): LoyaltyGiftCard
    {
        $value  = Decimal::round((string) $line->unit_price);
        [$card] = $this->giftCards->make($workspace, $this->user(), [
            'currency'               => $invoice->currency,
            'status'                 => LoyaltyGiftCard::ACTIVE,
            'activated_at'           => now(),
            'contact_id'             => $invoice->contact_id,
            'source'                 => LoyaltyGiftCard::SOURCE_SALE,
            'sales_document_id'      => $invoice->id,
            'sales_document_line_id' => $line->id,
        ], $value, $this->today($workspace), "Sold on {$invoice->number}");

        $to = ($invoice->customer_snapshot['name'] ?? null) ? " to {$invoice->customer_snapshot['name']}" : '';
        ActivityLogService::record('created', "Issued gift card {$card->number} for {$this->ledger->money($workspace, $card, $value)}{$to}, sold on {$invoice->number}", $card, ['source' => 'api']);

        return $card;
    }

    /** $count of the cards $held, the latest first of those still worth all they were sold for: emptied and disabled - or refused, one used. */
    private function takeBack(Workspace $workspace, SalesDocument $invoice, Collection $held, int $count, bool $void): void
    {
        $unused = $held->sortByDesc('id')->filter(fn (LoyaltyGiftCard $card) => $this->unused($card))->values();

        if ($unused->count() < $count) {
            $used = $held->first(fn (LoyaltyGiftCard $card) => ! $this->unused($card));

            throw ValidationException::withMessages(['lines' => "Gift card {$used->number} has been used: it cannot be taken back."]);
        }

        $why = $void ? "Its sale {$invoice->number} voided" : "Its sale {$invoice->number} credited";

        foreach ($unused->take($count) as $one) {
            $card = $this->cards->findLocked($workspace, $one->id);

            if (! $this->unused($card)) {
                throw ValidationException::withMessages(['lines' => "Gift card {$card->number} has been used: it cannot be taken back."]);
            }

            $this->ledger->post($workspace, $card, LoyaltyGiftCardEntry::CREDITED, bcmul((string) $card->balance, '-1', 2), $this->today($workspace), $this->user(), ['reason' => $why]);
            $this->cards->update($card, ['status' => LoyaltyGiftCard::DISABLED, 'taken_back_at' => now(), 'updated_by' => $this->user()?->id]);

            ActivityLogService::record('updated', "Took back gift card {$card->number}: its sale {$invoice->number} ".($void ? 'voided' : 'credited'), $card, ['source' => 'api']);
        }
    }

    /** Whole units each of $invoice's lines is credited by its issued credit notes: [line id => units]. */
    private function creditedOf(SalesDocument $invoice): array
    {
        $credited = [];

        foreach ($this->documents->creditedLinesOf($invoice) as $row) {
            $credited[$row->source_line_id] = ($credited[$row->source_line_id] ?? 0) + $this->whole($row->quantity);
        }

        return $credited;
    }

    /** Whether nothing of $card was spent: it still holds all it was sold for. */
    private function unused(LoyaltyGiftCard $card): bool
    {
        return bccomp((string) $card->balance, (string) $card->initial_value, 2) >= 0;
    }

    /** $quantity's whole units. */
    private function whole(mixed $quantity): int
    {
        return max(0, (int) bcdiv(Decimal::of($quantity), '1', 0));
    }

    private function today(Workspace $workspace): string
    {
        return $this->calendar->today($workspace)->toDateString();
    }

    /** Who made the change: the signed-in user - none for the store's shopper or a job. */
    private function user(): ?User
    {
        $user = auth()->user();

        return $user instanceof User ? $user : null;
    }
}
