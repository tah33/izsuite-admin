<?php

namespace App\Services\Api\Pos;

use App\Models\User\LoyaltyGiftCard;
use App\Models\User\LoyaltyGiftCardEntry;
use App\Models\User\PosRegister;
use App\Models\User\SalesDocument;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\Shared\RowLockRepository;
use App\Repositories\User\LoyaltyGiftCardEntryRepository;
use App\Repositories\User\LoyaltyGiftCardRepository;
use App\Services\Api\Loyalty\LoyaltyGiftCardLedger;
use App\Services\Api\Sales\InvoiceSettlement;
use App\Services\Shared\ActivityLogService;
use App\Services\User\Apps\WorkspaceApps;
use App\Support\Decimal;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Doc 21 Phase H2c: gift cards taken at the Point of Sale (section 21.27),
 * as on Sales invoices (Phase H2a), while the Loyalty app is on.
 *
 * A card's balance is checked at the register by its code, each check
 * logged. A sale takes up to five cards, each once: found by its code,
 * active, in the register's currency, paying no more than it has left - and
 * together no more than the sale leaves to pay after the customer's credit
 * and an exchange's return. Each code typed - checked, or in a sale - counts
 * with Check a Code's 30 tries a minute, so codes are not guessed here.
 *
 * As the sale is made, each card is locked and checked again, and its value
 * taken for the sale's invoice: an entry in its history linked to it, which
 * settles the invoice as on Sales invoices. A return paid back gives back to
 * the cards first what stands of what they paid - the latest card first - up
 * to what the return credits.
 */
class PosGiftCards
{
    /** A sale takes up to this many gift cards. */
    public const MAX_CARDS = 5;

    /** Codes a user tries a minute, checked or in a sale: Check a Code's (routes/api.php, throttle:30,1,gift-card-check). */
    private const TRIES = 30;

    public function __construct(
        protected PosCounter $counter,
        protected RowLockRepository $rows,
        protected LoyaltyGiftCardRepository $cards,
        protected LoyaltyGiftCardEntryRepository $entries,
        protected LoyaltyGiftCardLedger $ledger,
        protected InvoiceSettlement $settlement,
    ) {}

    /** The card with $code, however it was typed, as the register sees it - where it stands today - the checking logged. */
    public function check(Workspace $workspace, string $code): LoyaltyGiftCard
    {
        $session = $this->counter->selling($workspace);
        $this->refuseUnlessLoyalty($workspace, 'code');
        $card = $this->find($workspace, $code) ?? throw ValidationException::withMessages(['code' => 'No gift card has this code.']);

        $card->currentState = $card->stateOn($this->counter->today($workspace));
        ActivityLogService::record('viewed', "Checked gift card {$card->number}'s balance at the register \"{$session->register->name}\" ({$session->register->code})", $card, ['source' => 'api']);

        return $card;
    }

    /**
     * The gift cards of $rows - each a code and an amount - that a sale at
     * $register takes, leaving $due to pay before them: each found, once,
     * active, in the register's currency and paying no more than it has left;
     * together no more than $due. Each code counts as a try.
     *
     * @return list<array{card: LoyaltyGiftCard, amount: string, index: int}>
     */
    public function taken(Workspace $workspace, User $user, PosRegister $register, array $rows, string $due): array
    {
        if ($rows === []) {
            return [];
        }

        $this->refuseUnlessLoyalty($workspace, 'gift_cards');
        $today = $this->counter->today($workspace);
        $taken = [];
        $total = '0.00';

        foreach (array_values($rows) as $index => $row) {
            $this->tried($user);
            $card = $this->find($workspace, (string) $row['code']) ?? throw ValidationException::withMessages(["gift_cards.{$index}.code" => 'No gift card has this code.']);

            if (isset($taken[$card->id])) {
                throw ValidationException::withMessages(["gift_cards.{$index}.code" => "Gift card {$card->number} is in the sale already."]);
            }

            $amount = Decimal::round((string) $row['amount']);
            $this->refuseUnlessUsable($workspace, $card, $register->currency, $amount, $today, "gift_cards.{$index}");
            $taken[$card->id] = ['card' => $card, 'amount' => $amount, 'index' => $index];
            $total = bcadd($total, $amount, 2);
        }

        if (bccomp($total, $due, 2) > 0) {
            throw ValidationException::withMessages(['gift_cards' => "The gift cards pay {$register->currency} {$total}: the sale leaves {$register->currency} {$due} to pay."]);
        }

        return array_values($taken);
    }

    /**
     * The gift cards $taken paying $invoice - the sale's - in its transaction:
     * each card locked, in the order of their ids, and checked again - a use
     * meanwhile counts - and its value taken for the invoice. What they paid.
     */
    public function redeem(Workspace $workspace, User $user, SalesDocument $invoice, array $taken, string $today): string
    {
        $paid = '0.00';

        foreach (collect($taken)->sortBy(fn (array $use) => $use['card']->id) as $use) {
            $field = "gift_cards.{$use['index']}";
            $card  = $this->cards->findLocked($workspace, $use['card']->id);

            $this->refuseUnlessUsable($workspace, $card, $invoice->currency, $use['amount'], $today, $field);
            $this->ledger->post($workspace, $card, LoyaltyGiftCardEntry::REDEEMED, bcmul($use['amount'], '-1', 2), $today, $user, ['sales_document_id' => $invoice->id], "{$field}.amount");
            $paid = bcadd($paid, $use['amount'], 2);

            ActivityLogService::record('redeemed', "Took {$this->ledger->money($workspace, $card, $use['amount'])} from gift card {$card->number} for sale {$invoice->number}", $card, ['source' => 'api']);
        }

        return $paid;
    }

    /**
     * $invoice's sale returned and paid back, by its return $number: what
     * stands of what its gift cards paid given back to them - the latest
     * first - up to $amount, what the return credits; the invoice settled
     * after. What went back, and to which cards.
     *
     * @return array{amount: string, cards: list<array{card_id: int, number: string, last4: string, amount: string}>}
     */
    public function giveBack(Workspace $workspace, User $user, SalesDocument $invoice, string $amount, string $today, string $number): array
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
            $this->ledger->post($workspace, $card, LoyaltyGiftCardEntry::RESTORED, $back, $today, $user, ['sales_document_id' => $invoice->id, 'restores_entry_id' => $payment->id, 'reason' => "Returned with {$number}"], 'refund');
            $cards[] = ['card_id' => $card->id, 'number' => $card->number, 'last4' => $card->last4, 'amount' => $back];
            $left    = bcsub($left, $back, 2);

            ActivityLogService::record('restored', "Gave {$this->ledger->money($workspace, $card, $back)} back to gift card {$card->number} from sale {$invoice->number}'s return {$number}", $card, ['source' => 'api']);

            if (bccomp($left, '0', 2) <= 0) {
                break;
            }
        }

        if ($cards !== []) {
            $this->settlement->settle($invoice);
        }

        return ['amount' => bcsub($amount, $left, 2), 'cards' => $cards];
    }

    private function refuseUnlessLoyalty(Workspace $workspace, string $field): void
    {
        if (! WorkspaceApps::for($workspace)->has('loyalty')) {
            throw ValidationException::withMessages([$field => 'Gift cards are taken while the Loyalty app is on.']);
        }
    }

    /** The business's card with $code, however it was typed, or null. */
    private function find(Workspace $workspace, string $code): ?LoyaltyGiftCard
    {
        $code = LoyaltyGiftCard::normalize($code);

        return strlen($code) === LoyaltyGiftCard::CODE_LENGTH ? $this->cards->findByHash($workspace, LoyaltyGiftCard::hashOf($code)) : null;
    }

    /** Refused unless $card pays $amount in $currency on $today - active, in that currency, with that much left - said at $field's code or amount. */
    private function refuseUnlessUsable(Workspace $workspace, LoyaltyGiftCard $card, string $currency, string $amount, string $today, string $field): void
    {
        $state = $card->stateOn($today);

        if ($state !== LoyaltyGiftCard::ACTIVE) {
            throw ValidationException::withMessages(["{$field}.code" => LoyaltyGiftCard::NOT_USABLE[$state] ?? 'It cannot be used.']);
        }

        if ($card->currency !== $currency) {
            throw ValidationException::withMessages(["{$field}.code" => "It holds {$card->currency}: it pays sales in {$card->currency} alone."]);
        }

        if (bccomp($amount, (string) $card->balance, 2) > 0) {
            throw ValidationException::withMessages(["{$field}.amount" => "It has {$this->ledger->money($workspace, $card, (string) $card->balance)} left: take no more from it."]);
        }
    }

    /** A code tried by $user: refused past the 30 a minute - the key routes/api.php's throttle gives them, so checks and sales count together. */
    private function tried(User $user): void
    {
        $key = 'gift-card-check'.sha1((string) $user->getAuthIdentifier());

        if (RateLimiter::tooManyAttempts($key, self::TRIES)) {
            throw new ThrottleRequestsException('Too many gift card codes were tried: wait a minute, then try again.');
        }

        RateLimiter::hit($key, 60);
    }
}
