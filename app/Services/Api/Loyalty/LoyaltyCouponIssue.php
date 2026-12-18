<?php

namespace App\Services\Api\Loyalty;

use App\Models\User\LoyaltyCoupon;
use App\Models\User\Workspace;
use App\Repositories\User\EcommerceDiscountRepository;
use App\Repositories\User\LoyaltyCouponRepository;
use Carbon\CarbonImmutable;

/**
 * Doc 21 Phase G4a: a single-use code of one customer's own (21.24, 21.26) -
 * a Loyalty coupon for their contact alone, used once, from today and for so
 * many days - issued for a reward redeemed. Its code - a prefix, a dash and
 * eight letters and digits, none easily mistaken - is one across the coupons
 * and the online store's discount codes. It goes with other discounts.
 */
class LoyaltyCouponIssue
{
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public function __construct(
        protected LoyaltyCouponRepository $coupons,
        protected EcommerceDiscountRepository $discounts,
    ) {}

    /**
     * @param  array{name: string, discount_type: string, discount_value: ?string, max_discount: ?string, minimum: ?string, item_id: ?int}  $offer
     * @param  list<string>  $channels
     */
    public function issue(Workspace $workspace, int $contactId, array $offer, array $channels, string $today, ?int $days, ?int $userId, string $prefix = 'RW'): LoyaltyCoupon
    {
        $coupon = $this->coupons->create([
            'workspace_id'       => $workspace->id,
            'name'               => $offer['name'],
            'code'               => $this->code($workspace, $prefix),
            'discount_type'      => $offer['discount_type'],
            'discount_value'     => $offer['discount_value'],
            'max_discount'       => $offer['max_discount'],
            'starts_on'          => $today,
            'ends_on'            => $days ? CarbonImmutable::parse($today)->addDays($days - 1)->toDateString() : null,
            'channels'           => $channels,
            'all_customers'      => false,
            'contact_id'         => $contactId,
            'all_items'          => $offer['item_id'] === null,
            'minimum'            => $offer['minimum'],
            'usage_limit'        => 1,
            'per_customer_limit' => 1,
            'combines'           => true,
            'status'             => LoyaltyCoupon::ACTIVE,
            'activated_at'       => now(),
            'created_by'         => $userId,
            'updated_by'         => $userId,
        ]);

        if ($offer['item_id'] !== null) {
            $this->coupons->replaceItems($coupon, [['item_id' => $offer['item_id'], 'item_category_id' => null, 'item_brand_id' => null]]);
        }

        return $coupon;
    }

    /** A code no coupon or discount has. */
    private function code(Workspace $workspace, string $prefix): string
    {
        do {
            $code = $prefix.'-';

            for ($at = 0; $at < 8; $at++) {
                $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }
        } while ($this->coupons->codeTaken($workspace, $code) || $this->discounts->codeTaken($workspace, $code));

        return $code;
    }
}
