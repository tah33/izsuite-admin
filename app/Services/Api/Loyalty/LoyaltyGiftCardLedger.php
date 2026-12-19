<?php

namespace App\Services\Api\Loyalty;

use App\Models\User\LoyaltyGiftCard;
use App\Models\User\LoyaltyGiftCardEntry;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\LoyaltyGiftCardEntryRepository;
use App\Repositories\User\LoyaltyGiftCardRepository;
use App\Services\Documents\DocumentFormat;
use Illuminate\Validation\ValidationException;

/**
 * Doc 21 Phase H1a: a gift card's balance moved (21.27) - refused if it
 * would leave less than nothing on the card, or more than a card may hold;
 * else the card's balance changed and an entry written with what it left.
 * Called inside a transaction, on a card that is new or locked. Issuing
 * writes a card's first entry, an adjustment by hand others; Phase H2 takes
 * a card as a payment, and gives it back, the same way.
 */
class LoyaltyGiftCardLedger
{
    public function __construct(
        protected LoyaltyGiftCardRepository $cards,
        protected LoyaltyGiftCardEntryRepository $entries,
    ) {}

    /** $amount - signed, to the cent - moved on $card as a $type entry on $day, its refusal said under $field. */
    public function post(Workspace $workspace, LoyaltyGiftCard $card, string $type, string $amount, string $day, ?User $user, array $entry = [], string $field = 'amount'): LoyaltyGiftCardEntry
    {
        $after = bcadd((string) $card->balance, $amount, 2);

        if (bccomp($after, '0', 2) < 0) {
            throw ValidationException::withMessages([$field => "It has {$this->money($workspace, $card, (string) $card->balance)} left: take off no more."]);
        }

        if (bccomp($after, (string) LoyaltyGiftCard::MAX_VALUE, 2) > 0) {
            throw ValidationException::withMessages([$field => 'A gift card holds at most '.$this->money($workspace, $card, (string) LoyaltyGiftCard::MAX_VALUE).'.']);
        }

        $this->cards->update($card, ['balance' => $after]);

        return $this->entries->create([
            ...$entry,
            'workspace_id'  => $workspace->id,
            'gift_card_id'  => $card->id,
            'type'          => $type,
            'amount'        => $amount,
            'balance_after' => $after,
            'source'        => $entry['source'] ?? LoyaltyGiftCardEntry::SOURCE_API,
            'occurred_on'   => $day,
            'created_by'    => $user?->id,
        ]);
    }

    /** $amount in $card's currency, as the business writes money. */
    public function money(Workspace $workspace, LoyaltyGiftCard $card, string $amount): string
    {
        return (new DocumentFormat($workspace->date_format ?? 'd M Y', $workspace->number_format ?? 'comma_dot'))->money($amount, $card->currency);
    }
}
