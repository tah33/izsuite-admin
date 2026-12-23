<?php

namespace App\Services\Api\Loyalty;

use App\Models\User\LoyaltyCoupon;
use App\Models\User\Workspace;
use App\Repositories\User\EcommerceDiscountRepository;
use App\Repositories\User\LoyaltyCouponRepository;
use App\Services\Documents\DocumentFormat;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Doc 21 Phase G4a: a single-use code of one customer's own (21.24, 21.26) -
 * a Loyalty coupon for their contact alone, used once, from today and for so
 * many days - issued for a reward redeemed. Its code - a prefix, a dash and
 * eight letters and digits, none easily mistaken - is one across the coupons
 * and the online store's discount codes. It goes with other discounts.
 *
 * Phase G4c: one given on a journey - on the terms of one of the business's
 * coupons, under its code.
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

    /**
     * Doc 21 Phase G4c: a code of one customer's own on $terms' terms - what
     * it takes off, on what, its least sale, where it is taken and whether it
     * goes with other discounts - from $today for $days days, its code $terms'
     * own, a dash and eight letters and digits.
     */
    public function copy(Workspace $workspace, int $contactId, LoyaltyCoupon $terms, string $today, int $days): LoyaltyCoupon
    {
        $coupon = $this->coupons->create([
            'workspace_id'       => $workspace->id,
            'name'               => $terms->name,
            'code'               => $this->code($workspace, rtrim(Str::limit($terms->code, 20, ''), '-')),
            'discount_type'      => $terms->discount_type,
            'discount_value'     => $terms->discount_value,
            'max_discount'       => $terms->max_discount,
            'starts_on'          => $today,
            'ends_on'            => CarbonImmutable::parse($today)->addDays(max(1, $days) - 1)->toDateString(),
            'channels'           => $terms->channels,
            'all_customers'      => false,
            'contact_id'         => $contactId,
            'all_items'          => $terms->all_items,
            'minimum'            => $terms->minimum,
            'usage_limit'        => 1,
            'per_customer_limit' => 1,
            'combines'           => $terms->combines,
            'status'             => LoyaltyCoupon::ACTIVE,
            'activated_at'       => now(),
        ]);

        if (! $terms->all_items) {
            $this->coupons->replaceItems($coupon, $terms->items->map(fn ($row) => ['item_id' => $row->item_id, 'item_category_id' => $row->item_category_id, 'item_brand_id' => $row->item_brand_id])->all());
        }

        return $coupon;
    }

    /**
     * What code $code takes off: "10% off, at most $20.00", "$5.00 off",
     * "Free shipping" or "One item free" - a journey's e-mails' (Phase G4c), and
     * from Phase H3a a referral programme's rewards', in a store's customer's
     * language (Doc 19 section 19.4).
     */
    public static function offer(LoyaltyCoupon $code, DocumentFormat $format, string $currency): string
    {
        $percent = rtrim(rtrim((string) $code->discount_value, '0'), '.');

        return match (true) {
            $code->discount_type === LoyaltyCoupon::PERCENTAGE && $code->max_discount !== null => __(':percent% off, at most :amount', ['percent' => $percent, 'amount' => $format->money((string) $code->max_discount, $currency)]),
            $code->discount_type === LoyaltyCoupon::PERCENTAGE                                  => __(':percent% off', ['percent' => $percent]),
            $code->discount_type === LoyaltyCoupon::AMOUNT                                      => __(':amount off', ['amount' => $format->money((string) $code->discount_value, $currency)]),
            $code->discount_type === LoyaltyCoupon::FREE_SHIPPING                               => __('Free shipping'),
            default                                                                             => __('One item free'),
        };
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
