<?php

namespace App\Services\Api\Ecommerce;

use App\Models\User\EcommerceOrder;
use App\Models\User\Storefront;
use App\Models\User\StorefrontCustomer;
use App\Models\User\Workspace;
use App\Repositories\User\ContactRepository;
use App\Services\Api\Loyalty\LoyaltyPointSales;

/**
 * Loyalty points at the online store's checkout (Doc 21 section 21.24 -
 * Phase G3e): the member's, its customer the contact of the account the
 * shopper is signed in to, its e-mail verified - none for a guest - as a
 * coupon's customer is (StorefrontCoupons). Priced as LoyaltyPointSales
 * prices them, on what the order comes to with its discounts, for a
 * programme redeeming at the Online Store and the store's location; told
 * to the shopper in their own words. As the order is placed they are
 * checked again, their member locked, and spent: linked to the order.
 */
class StorefrontPoints
{
    public function __construct(
        protected LoyaltyPointSales $sales,
        protected ContactRepository $contacts,
    ) {}

    /**
     * The $points the shopper means to spend on the order as $priced (its
     * rows and totals, with its discounts): null for none, else why they
     * cannot be, or them, what they take off and whose they are. Locked when
     * $lock, as the order is placed.
     *
     * @return array{points: int, amount: string, base: string, membership: \App\Models\User\LoyaltyMembership}|array{refused: string}|null
     */
    public function take(Storefront $storefront, array $priced, array $terms, string $today, ?StorefrontCustomer $account, mixed $points, bool $lock): ?array
    {
        $points = is_numeric($points) && (int) $points > 0 ? (int) $points : null;
        $header = ['contact_id' => $this->customer($storefront->workspace, $account), 'document_date' => $today, 'exchange_rate' => $terms['rate'], 'location_id' => $storefront->location_id];
        $spent  = $this->sales->take($storefront->workspace, $header, $priced['rows'], $priced['totals'], $points, 'ecommerce', $lock);

        return isset($spent['refused']) ? ['refused' => $this->said($spent['refused'], $account)] : $spent;
    }

    /** The points the shopper signed in to $account may spend at $storefront: none for a guest, or while none of theirs redeem there. */
    public function available(Storefront $storefront, ?StorefrontCustomer $account): ?array
    {
        $contact = $this->customer($storefront->workspace, $account);

        return $contact ? $this->sales->available($storefront->workspace, $contact, $storefront->location_id, 'ecommerce') : null;
    }

    /** The points $spent (take()'s) on $order, just placed - inside the transaction placing it. */
    public function spend(Workspace $workspace, EcommerceOrder $order, ?array $spent): void
    {
        if (isset($spent['membership'])) {
            $this->sales->spendOrder($workspace, $order, $spent);
        }
    }

    /** The contact of $account, the account the shopper is signed in to - its e-mail verified - as it stands now: none for a guest. */
    private function customer(Workspace $workspace, ?StorefrontCustomer $account): ?int
    {
        return $account?->isVerified() && $account->contact_id !== null
            ? $this->contacts->findCurrent($workspace, $account->contact_id)?->id
            : null;
    }

    /** $refused as the shopper is told it: the Loyalty app off is no redeeming at all; no membership asks a guest to sign in. */
    private function said(string $refused, ?StorefrontCustomer $account): string
    {
        return match (true) {
            $refused === LoyaltyPointSales::OFF                                => 'Points are not redeemed at this store.',
            $refused === LoyaltyPointSales::NONE && $account === null          => 'Sign in to your account to redeem your points.',
            $refused === LoyaltyPointSales::NONE && ! $account->isVerified()   => "Verify your account's e-mail to redeem your points.",
            $refused === LoyaltyPointSales::NONE                               => 'Your account has no points to redeem at this store.',
            default => str_replace(['The customer has ', ' of a sale - ', ' than the sale comes to - '], ['You have ', ' of an order - ', ' than the order comes to - '], $refused),
        };
    }
}
