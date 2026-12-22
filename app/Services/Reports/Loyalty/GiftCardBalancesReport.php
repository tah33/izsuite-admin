<?php

namespace App\Services\Reports\Loyalty;

use App\Models\User\Workspace;
use App\Services\Reports\ReportTable;
use App\Support\Decimal;
use Illuminate\Support\Collection;

/**
 * Gift Card Balances (Doc 21 section 21.35 - Phase J3b): what is left on the
 * business's gift cards at the end of a day, today unless told - by where
 * the cards stood, with what they were issued for and what became of it; card
 * by card; or by when they expire. Each in its own currency: cards of
 * several are not added together. No card's code is told.
 */
class GiftCardBalancesReport extends LoyaltyOfferReport
{
    /** Each grouping's column heading. */
    public const GROUPS = ['card_status' => 'Status', 'card' => 'Card', 'expiry' => 'Expire In'];

    /** Where a card stands, as its page calls it: those that can be spent first. */
    private const STATES = ['active' => 'Active', 'inactive' => 'Inactive', 'used' => 'Used', 'expired' => 'Expired', 'disabled' => 'Disabled'];

    private const AMOUNTS = ['issued', 'adjusted', 'taken_back', 'spent', 'balance'];

    public function build(Workspace $workspace, array $filters): ReportTable
    {
        $by    = array_key_exists($filters['group_by'] ?? '', self::GROUPS) ? $filters['group_by'] : 'card_status';
        $day   = $filters['as_of'];
        $stood = $this->offers->giftCards($workspace, $day);
        $rows  = match ($by) {
            'card'   => $this->byCard($workspace, $day),
            'expiry' => $this->byExpiry($workspace, $day),
            default  => $this->byStatus($stood),
        };
        $currencies = $stood->pluck('currency')->unique()->sort()->values();
        // Of one currency, every amount and the totals are in it; of several, each row is in its own.
        $one     = $currencies->count() === 1 ? $currencies->first() : null;
        $amounts = $by === 'card_status' ? self::AMOUNTS : ($by === 'card' ? ['issued', 'spent', 'balance'] : ['balance']);
        $totals  = [...($by === 'card' ? [] : $this->counts($rows, ['cards'])), ...$this->totals($rows, $amounts)];
        $money   = fn (string $key, string $label) => $this->column($key, $label, 'money', $one);

        return new ReportTable(
            title: $filters['report_name'] ?? 'Gift Card Balances',
            period: 'As of '.$this->day($day, $filters),
            columns: [
                $this->column('group', self::GROUPS[$by]),
                ...($one === null && $rows !== [] ? [$this->column('currency', 'Currency')] : []),
                ...match ($by) {
                    'card' => [
                        $this->column('customer', 'Customer'), $this->column('state', 'Status'), $this->column('issued_on', 'Issued On', 'date'), $this->column('expires_on', 'Last Day', 'date'),
                        $money('issued', 'Issued For'), $money('spent', 'Spent'), $money('balance', 'Balance'),
                    ],
                    'expiry' => [$this->column('cards', 'Cards', 'number'), $money('balance', 'Balance')],
                    default  => [
                        $this->column('cards', 'Cards', 'number'), $money('issued', 'Issued For'), $money('adjusted', 'Adjusted'), $money('taken_back', 'Taken Back'),
                        $money('spent', 'Spent'), $money('balance', 'Balance'),
                    ],
                },
            ],
            rows: $rows,
            totals: $rows === [] || $one === null ? [] : ['group' => 'Total', 'currency' => $one, ...$totals],
            summary: [...$this->left($stood, $currencies), $this->figure('Cards with a Balance', (int) $this->offers->giftCardsExpiring($workspace, $day)->sum('cards'))],
            notes: [
                'What was left on each card at the end of the day. A card holds money your customers have paid you or you have given them: what is left on it is still to be spent, and is no sale yet.',
                ...($by === 'card_status' ? ['Issued For, with what your team added or took off by hand (Adjusted), less what was taken back as the sale of a card was credited or voided and what the cards paid (Spent, less what was given back), is the Balance.'] : []),
                'Active cards can be spent, and Inactive ones once they are made active; Expired and Disabled ones cannot, though what is left on them is kept. Whether a card is inactive or disabled is as it is today.',
            ],
        );
    }

    /** Each status with cards, those that can be spent first - in each currency. */
    private function byStatus(Collection $stood): array
    {
        $order = array_flip(array_keys(self::STATES));

        return $stood->sortBy(fn (object $row) => [$row->currency, $order[$row->state] ?? count($order)])
            ->map(fn (object $row) => ['group' => self::STATES[$row->state] ?? $row->state, 'currency' => $row->currency, 'cards' => (int) $row->cards, ...$this->amounts($row, self::AMOUNTS)])
            ->values()
            ->all();
    }

    /** Each card with something left on it, the most first. */
    private function byCard(Workspace $workspace, string $day): array
    {
        return $this->offers->giftCardsLeft($workspace, $day)
            ->map(fn (object $card) => [
                'group' => $card->number, 'currency' => $card->currency, 'customer' => $card->customer, 'state' => self::STATES[$card->state] ?? $card->state,
                'issued_on' => $card->issued_on, 'expires_on' => $card->expires_on, ...$this->amounts($card, ['issued', 'spent', 'balance']), 'link' => "/loyalty/gift-cards/{$card->id}",
            ])
            ->all();
    }

    /** By the month the cards with something left expire in, those that never do last. */
    private function byExpiry(Workspace $workspace, string $day): array
    {
        return $this->offers->giftCardsExpiring($workspace, $day)
            ->sortBy(fn (object $row) => [$row->currency, $row->month ?? '9999'])
            ->map(fn (object $row) => [
                'group' => $row->month === null ? 'Never' : $this->period->label("{$row->month}-01", 'month'), 'currency' => $row->currency,
                'cards' => (int) $row->cards, ...$this->amounts($row, ['balance']),
            ])
            ->values()
            ->all();
    }

    /** The headline figures of each currency: what is left, and what of it can be spent. */
    private function left(Collection $stood, Collection $currencies): array
    {
        return $currencies->flatMap(function (string $currency) use ($stood, $currencies) {
            $its  = $stood->where('currency', $currency);
            $left = fn (Collection $rows) => Decimal::sum($rows->map(fn (object $row) => $this->cents($row->balance))->all());
            $in   = $currencies->count() > 1 ? " in {$currency}" : '';

            return [$this->amount("Balance{$in}", $left($its), $currency), $this->amount("Can Be Spent{$in}", $left($its->where('state', 'active')), $currency)];
        })->all();
    }

    /** $row's amounts $keys, to the cent. */
    private function amounts(object $row, array $keys): array
    {
        return collect($keys)->mapWithKeys(fn (string $key) => [$key => $this->cents($row->{$key})])->all();
    }
}
