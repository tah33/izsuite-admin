<?php

namespace App\Repositories\User;

use App\Models\User\LoyaltyGiftCard;
use App\Models\User\LoyaltyGiftCardEntry;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/** Doc 21 Phase H1a: the queries for gift cards' histories (21.27). */
class LoyaltyGiftCardEntryRepository
{
    public const PER_PAGE = 25;

    /** A page of $card's history, the latest first, with who made each entry. */
    public function page(LoyaltyGiftCard $card, int $page): LengthAwarePaginator
    {
        return LoyaltyGiftCardEntry::query()
            ->where('gift_card_id', $card->id)
            ->with('creator:id,first_name,last_name')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE, ['*'], 'page', $page);
    }

    public function create(array $data): LoyaltyGiftCardEntry
    {
        return LoyaltyGiftCardEntry::query()->create($data);
    }
}
