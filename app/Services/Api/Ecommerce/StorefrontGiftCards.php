<?php

namespace App\Services\Api\Ecommerce;

use App\Models\User\EcommerceOrder;
use App\Models\User\LoyaltyGiftCard;
use App\Models\User\LoyaltyGiftCardEntry;
use App\Models\User\SalesDocument;
use App\Models\User\Storefront;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\Shared\RowLockRepository;
use App\Repositories\User\LoyaltyGiftCardEntryRepository;
use App\Repositories\User\LoyaltyGiftCardRepository;
use App\Services\Api\Loyalty\LoyaltyGiftCardLedger;
use App\Services\Api\Loyalty\LoyaltyGiftCardReturns;
use App\Services\Api\Sales\InvoiceSettlement;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\BusinessCalendar;
use App\Services\User\Apps\WorkspaceApps;
use App\Support\Decimal;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Doc 21 Phase H2e: gift cards taken at the online store's checkout (section
 * 21.27), as at the Point of Sale (Phase H2c), while the Loyalty app is on.
 *
 * The shopper gives up to five codes. Each card - found, active, in the
 * order's currency - pays all it can, in the order given, until the order is
 * paid: never more than it has left, nor than the order comes to. Checkout
 * says what each pays and has left after, or why it cannot; what they leave
 * is paid by the order's payment method, and none is needed once they pay it
 * all. A code that matches no card counts against the shopper's address at
 * the store - ten a minute, then no code is looked up until the minute is out
 * - so codes are not guessed here; checkout's page drops a code refused, so it
 * is not sent, and counted, again.
 *
 * As the order is placed each card is locked and checked again, and its value
 * taken: an entry in its history linked to the order, then to its invoice as
 * the order is confirmed, which it settles as on Sales invoices (Phase H2a).
 * Cancelled, the order gives back what stands of what its cards paid; a
 * refund paid back gives back to them first (EcommerceOrderRefunds).
 */
class StorefrontGiftCards
{
    /** An order takes up to this many gift cards, as a Point of Sale sale does. */
    public const MAX_CARDS = 5;

    /** Codes matching no card that a shopper may try at a store a minute. */
    private const TRIES = 10;

    /** Why a card cannot pay, in the shopper's words, by where it stands. */
    private const NOT_USABLE = [
        LoyaltyGiftCard::INACTIVE => 'This gift card is not active yet.',
        LoyaltyGiftCard::USED     => 'Nothing is left on this gift card.',
        LoyaltyGiftCard::EXPIRED  => "This gift card's last day has passed.",
        LoyaltyGiftCard::DISABLED => 'This gift card cannot be used.',
    ];

    public function __construct(
        protected RowLockRepository $rows,
        protected LoyaltyGiftCardRepository $cards,
        protected LoyaltyGiftCardEntryRepository $entries,
        protected LoyaltyGiftCardLedger $ledger,
        protected LoyaltyGiftCardReturns $returns,
        protected InvoiceSettlement $settlement,
        protected BusinessCalendar $calendar,
    ) {}

    /** Doc 21 Phase H2f: whether $storefront takes gift cards - while its business has Loyalty on - for checkout to offer them. */
    public function takenAt(Storefront $storefront): bool
    {
        return WorkspaceApps::for($storefront->workspace)->has('loyalty');
    }

    /**
     * The gift cards of $codes paying an order at $storefront in $currency
     * that comes to $total, on $today, for the shopper at $address: each code
     * in the order given - its last four, the card taken, what it pays and has
     * left after, or why it cannot pay - and what they pay together. (Doc 21
     * Phase H2j) None pays an order buying gift cards ($forGiftCards).
     *
     * @return array{cards: list<array{last4: string, card: ?LoyaltyGiftCard, amount: string, left: ?string, problem: ?string}>, amount: string}
     */
    public function take(Storefront $storefront, array $codes, string $currency, string $total, string $today, ?string $address, bool $forGiftCards = false): array
    {
        $codes = array_values(array_filter(array_map(fn ($code) => is_string($code) ? LoyaltyGiftCard::normalize($code) : '', $codes), fn (string $code) => $code !== ''));
        $on    = $codes !== [] && $this->takenAt($storefront);
        $left  = $total;
        $taken = [];

        foreach (array_slice($codes, 0, self::MAX_CARDS) as $code) {
            $card    = null;
            $problem = match (true) {
                ! $on                                 => __('Gift cards are not taken at this store.'),
                $forGiftCards                         => __('A gift card does not pay for gift cards: pay for this order another way.'),
                $this->tooMany($storefront, $address) => __('Too many gift card codes were tried: wait a minute, then try again.'),
                default                               => null,
            };

            if ($problem === null) {
                $card    = $this->find($storefront->workspace, $code, $storefront, $address);
                $problem = $this->why($card, $taken, $currency, $left, $today);
            }

            $amount  = $problem === null ? Decimal::min((string) $card->balance, $left) : '0.00';
            $left    = bcsub($left, $amount, 2);
            $taken[] = [
                'last4'   => substr($code, -4),
                'card'    => $problem === null ? $card : null,
                'amount'  => $amount,
                'left'    => $problem === null ? bcsub((string) $card->balance, $amount, 2) : null,
                'problem' => $problem,
            ];
        }

        return ['cards' => $taken, 'amount' => bcsub($total, $left, 2)];
    }

    /**
     * The gift cards $cards (take()'s) paying $order, just placed - inside the
     * transaction placing it: each card locked, in the order of their ids, and
     * checked again - a use meanwhile counts - and its value taken.
     */
    public function redeem(Workspace $workspace, EcommerceOrder $order, array $cards, string $today): void
    {
        $paying = collect($cards)->filter(fn (array $row) => $row['card'] !== null)->sortBy(fn (array $row) => $row['card']->id);

        foreach ($paying as $index => $row) {
            $card = $this->cards->findLocked($workspace, $row['card']->id);

            if ($card->stateOn($today) !== LoyaltyGiftCard::ACTIVE || $card->currency !== $order->currency || bccomp($row['amount'], (string) $card->balance, 2) > 0) {
                throw ValidationException::withMessages(["gift_cards.{$index}" => __('This gift card has changed since: review your order, then place it again.')]);
            }

            $this->ledger->post($workspace, $card, LoyaltyGiftCardEntry::REDEEMED, bcmul($row['amount'], '-1', 2), $today, null, ['ecommerce_order_id' => $order->id, 'source' => LoyaltyGiftCardEntry::SOURCE_STOREFRONT], "gift_cards.{$index}");

            ActivityLogService::recordCustomer($workspace, 'redeemed', "Took {$this->ledger->money($workspace, $card, $row['amount'])} from gift card {$card->number} for online order {$order->number}", $card);
        }
    }

    /** $order's gift cards linked to $invoice - its invoice, just issued as it is confirmed - which they settle, its payment status following. */
    public function invoiced(EcommerceOrder $order, SalesDocument $invoice): void
    {
        if (bccomp((string) $order->gift_card_amount, '0', 2) <= 0) {
            return;
        }

        $this->entries->linkOrderToInvoice($order, $invoice);
        $this->settlement->settle($invoice);
    }

    /**
     * $order cancelled by $user - inside the transaction cancelling it: what
     * stands of what gift cards paid of it given back to them - its invoice's
     * too, taken in Sales since, then settled. Whether any went back.
     */
    public function release(Workspace $workspace, User $user, EcommerceOrder $order): bool
    {
        // Locked: never given back twice, as the invoice's Give Back locks it too.
        $invoice  = $order->invoice ? $this->rows->lock($order->invoice) : null;
        $payments = $invoice ? $this->entries->paymentsToGiveBack($invoice) : $this->entries->paymentsOfOrder($order);
        $today    = $this->calendar->today($workspace)->toDateString();
        $back     = false;

        foreach ($payments as $payment) {
            $amount = $payment->standing();

            if (bccomp($amount, '0', 2) <= 0) {
                continue;
            }

            $card = $this->cards->findLocked($workspace, $payment->gift_card_id);
            $this->ledger->post($workspace, $card, LoyaltyGiftCardEntry::RESTORED, $amount, $today, $user, [
                'ecommerce_order_id' => $order->id, 'sales_document_id' => $payment->sales_document_id, 'restores_entry_id' => $payment->id, 'reason' => "Online order {$order->number} cancelled",
            ], 'reason');
            $back = true;

            ActivityLogService::record('restored', "Gave {$this->ledger->money($workspace, $card, $amount)} back to gift card {$card->number}: online order {$order->number} cancelled", $card, ['source' => 'api']);
        }

        if ($back && $invoice) {
            $this->settlement->settle($invoice);
        }

        return $back;
    }

    /**
     * $order's refund, credit note $note, paid back: what stands of what gift
     * cards paid of $invoice, its invoice, given back to them first - the
     * latest first - up to $amount, what the note credits.
     *
     * @return array{amount: string, cards: list<array{card_id: int, number: string, last4: string, amount: string}>}
     */
    public function giveBack(Workspace $workspace, User $user, EcommerceOrder $order, SalesDocument $invoice, string $amount, string $today, string $note): array
    {
        return $this->returns->giveBack($workspace, $user, $invoice, $amount, $today, "Refunded with {$note}", "online order {$order->number}'s refund {$note}", ['ecommerce_order_id' => $order->id]);
    }

    /** What stands of what gift cards paid of $invoice: what a refund could give back to them. */
    public function standing(SalesDocument $invoice): string
    {
        return $this->entries->paidTo($invoice);
    }

    /** The business's card with $code - normalized - or null: one matching none counted against $address at $storefront. */
    private function find(Workspace $workspace, string $code, Storefront $storefront, ?string $address): ?LoyaltyGiftCard
    {
        $card = strlen($code) === LoyaltyGiftCard::CODE_LENGTH ? $this->cards->findByHash($workspace, LoyaltyGiftCard::hashOf($code)) : null;

        if ($card === null) {
            RateLimiter::hit($this->key($storefront, $address), 60);
        }

        return $card;
    }

    /** Why $card cannot pay what is $left of an order in $currency on $today - with those $taken before it - or null. */
    private function why(?LoyaltyGiftCard $card, array $taken, string $currency, string $left, string $today): ?string
    {
        if ($card === null) {
            return __('No gift card has this code.');
        }

        $state = $card->stateOn($today);

        return match (true) {
            in_array($card->id, array_map(fn (array $row) => $row['card']?->id, $taken), true) => __('This gift card is in your order already.'),
            $state !== LoyaltyGiftCard::ACTIVE                                                  => __(self::NOT_USABLE[$state] ?? 'This gift card cannot be used.'),
            $card->currency !== $currency                                                       => __('This gift card holds :currency: it pays orders in :currency alone.', ['currency' => $card->currency]),
            bccomp($left, '0', 2) <= 0                                                          => array_filter($taken, fn (array $row) => $row['card'] !== null) === [] ? __('Nothing is left to pay on your order.') : __('Your other gift cards pay the whole order already.'),
            default                                                                             => null,
        };
    }

    private function tooMany(Storefront $storefront, ?string $address): bool
    {
        return RateLimiter::tooManyAttempts($this->key($storefront, $address), self::TRIES);
    }

    /** The shopper at $address trying codes at $storefront. */
    private function key(Storefront $storefront, ?string $address): string
    {
        return 'store-gift-card'.sha1($storefront->id.'|'.($address ?? ''));
    }
}
