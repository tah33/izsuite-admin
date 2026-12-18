<?php

namespace App\Repositories\User;

use App\Models\User\LoyaltyCoupon;
use App\Models\User\LoyaltyCouponRedemption;
use App\Models\User\SalesDocument;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/** Doc 21 Phase G2a: the queries on coupons taken on sales. */
class LoyaltyCouponRedemptionRepository
{
    public const PER_PAGE = 25;

    public function forDocument(SalesDocument $document): ?LoyaltyCouponRedemption
    {
        return LoyaltyCouponRedemption::query()->where('sales_document_id', $document->id)->with('coupon:id,code')->first();
    }

    /** $document's coupon as $data says, in place of the one it had. */
    public function keep(SalesDocument $document, array $data): void
    {
        LoyaltyCouponRedemption::query()->updateOrCreate(['sales_document_id' => $document->id], $data);
    }

    /** $document's coupon taken off it. */
    public function forget(SalesDocument $document): void
    {
        LoyaltyCouponRedemption::query()->where('sales_document_id', $document->id)->delete();
    }

    public function update(LoyaltyCouponRedemption $redemption, array $data): void
    {
        $redemption->update($data);
    }

    /** $document's coupon a use no more, its sale voided. */
    public function release(SalesDocument $document): void
    {
        LoyaltyCouponRedemption::query()
            ->where('sales_document_id', $document->id)
            ->whereNotNull('redeemed_at')
            ->whereNull('released_at')
            ->update(['released_at' => now()]);
    }

    /** A page of $coupon's uses, released ones too - the latest first - with their sale and customer. */
    public function list(LoyaltyCoupon $coupon, int $page): LengthAwarePaginator
    {
        return LoyaltyCouponRedemption::query()
            ->where('coupon_id', $coupon->id)
            ->whereNotNull('redeemed_at')
            ->with(['salesDocument:id,type,number', 'contact:id,name'])
            ->orderByDesc('redeemed_at')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE, ['*'], 'page', $page);
    }
}
