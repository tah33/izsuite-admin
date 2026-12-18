<?php

namespace App\Services\Api\Loyalty;

use App\Models\User\LoyaltyCoupon;
use App\Models\User\LoyaltyCouponRedemption;
use App\Models\User\SalesDocument;
use App\Models\User\Workspace;
use App\Repositories\User\LoyaltyCouponRedemptionRepository;
use App\Repositories\User\LoyaltyCouponRepository;
use App\Services\Documents\DocumentFormat;
use App\Services\User\Apps\WorkspaceApps;
use App\Support\Decimal;
use Illuminate\Validation\ValidationException;

/**
 * Doc 21 Phase G2a: a coupon taken on an invoice (section 21.26). Its
 * eligibility is checked here as the sale is priced and saved, and again,
 * its coupon locked, as it is issued - which redeems it, a use from then on.
 * Voiding the invoice releases it. What it takes off is worked out on the
 * lines it is for, after their own discounts and their share of the sale's,
 * and stays as saved: a sale made keeps its discount. At the Point of Sale
 * (Phase G2c) a sale is made at once: its coupon is redeemed as it is.
 */
class LoyaltyCouponSales
{
    private const SCALE = 8;

    /** Where a sale is made, as a refusal says it (Phase G2c). */
    private const WHERE = ['sales' => 'in Sales', 'pos' => 'at the Point of Sale', 'store' => 'at the Online Store'];

    public function __construct(
        private LoyaltyCouponRepository $coupons,
        private LoyaltyCouponRedemptionRepository $redemptions,
    ) {}

    /**
     * The coupon $code takes on a sale priced at $rows and $totals - its lines
     * and totals with its own discount - and $header's customer, date and
     * exchange rate: null with no code, else why it cannot be taken, or it
     * and what it takes off in the sale's currency - in $channel, Sales unless
     * said.
     *
     * @return null|array{refused: string}|array{coupon: LoyaltyCoupon, code: string, amount: string}
     */
    public function take(Workspace $workspace, array $header, array $rows, array $totals, ?string $code, string $channel = LoyaltyCouponRedemption::SALES): ?array
    {
        $code = mb_strtoupper(trim((string) $code));

        if ($code === '') {
            return null;
        }

        $on      = WorkspaceApps::for($workspace)->has('loyalty');
        $coupon  = $on ? $this->coupons->findByCode($workspace, $code) : null;
        $format  = $this->format($workspace);
        $refused = match (true) {
            ! $on     => 'Coupons need the Loyalty app: turn it on in the Apps Center first.',
            ! $coupon => 'No coupon has this code.',
            default   => $this->refusal($workspace, $coupon, $channel, $header['contact_id'] ?? null, (string) $header['document_date'], $format),
        };

        if ($refused) {
            return ['refused' => $refused];
        }

        $sold     = array_filter($rows, fn (array $row) => empty($row['deposit_invoice_id']));
        $kinds    = $coupon->all_items ? [] : $this->coupons->itemKinds($workspace, array_filter(array_column($sold, 'item_id')));
        $eligible = array_filter($sold, fn (array $row) => $coupon->all_items || $this->isFor($coupon, $row['item_id'] ?? null, $kinds));

        if (! $eligible) {
            return ['refused' => 'This coupon is for items this sale does not have.'];
        }

        $soldTotal = Decimal::sum(array_column($sold, 'amount'));
        $left      = bcsub($soldTotal, (string) $totals['discount_total'], 2);
        $rate      = (string) ($header['exchange_rate'] ?? '1');

        if ($coupon->minimum !== null && bccomp(Decimal::round(bcmul($left, $rate, self::SCALE)), (string) $coupon->minimum, 2) < 0) {
            return ['refused' => 'This coupon is for sales of '.$format->money((string) $coupon->minimum, $workspace->base_currency).' or more.'];
        }

        return ['coupon' => $coupon, 'code' => $coupon->code, 'amount' => $this->amount($coupon, $eligible, $soldTotal, (string) $totals['discount_total'], $left, $rate)];
    }

    /** $taken refused at the form's coupon field. */
    public function refuseIf(?array $taken): void
    {
        if (isset($taken['refused'])) {
            throw ValidationException::withMessages(['coupon_code' => $taken['refused']]);
        }
    }

    /** The code of the coupon $document has, as its coupon is called now - for a save that does not say. */
    public function codeOf(SalesDocument $document): ?string
    {
        $redemption = $this->redemptions->forDocument($document);

        return $redemption ? ($redemption->coupon?->code ?? $redemption->code) : null;
    }

    /** $document, a draft invoice, kept with the coupon $taken - or none. */
    public function keep(SalesDocument $document, ?array $taken): void
    {
        if (! isset($taken['coupon'])) {
            $this->redemptions->forget($document);

            return;
        }

        $this->redemptions->keep($document, [
            'workspace_id' => $document->workspace_id,
            'coupon_id'    => $taken['coupon']->id,
            'code'         => $taken['code'],
            'channel'      => LoyaltyCouponRedemption::SALES,
            'contact_id'   => $document->contact_id,
            'amount'       => $taken['amount'],
            'currency'     => $document->currency,
            'base_amount'  => null,
            'redeemed_at'  => null,
            'released_at'  => null,
        ]);
    }

    /**
     * $document's coupon, if any, redeemed as it is issued, in the issue's
     * transaction: checked again - its days, its customers, its uses - with
     * the coupon locked, so two sales cannot both take its last use. What it
     * takes off stays as the draft was saved with.
     */
    public function redeem(Workspace $workspace, SalesDocument $document): void
    {
        $redemption = $this->redemptions->forDocument($document);

        if (! $redemption) {
            return;
        }

        $coupon  = $this->coupons->findLocked($workspace, $redemption->coupon_id);
        $refused = $coupon
            ? $this->refusal($workspace, $coupon, LoyaltyCouponRedemption::SALES, $document->contact_id, $this->day($document), $this->format($workspace))
            : 'it is no more.';

        if ($refused) {
            throw ValidationException::withMessages(['coupon_code' => "Coupon {$redemption->code} cannot be taken now: ".lcfirst($refused).' Take it off the invoice to issue it.']);
        }

        $this->redemptions->update($redemption, [
            'contact_id'  => $document->contact_id,
            'base_amount' => Decimal::round(bcmul((string) $redemption->amount, (string) $document->exchange_rate, self::SCALE)),
            'redeemed_at' => now(),
        ]);
    }

    /** $document's coupon a use no more: the invoice is voided. */
    public function release(SalesDocument $document): void
    {
        $this->redemptions->release($document);
    }

    /**
     * The coupon $taken (take()'s) redeemed on $invoice, a sale made at once
     * in $channel - at the Point of Sale (Phase G2c) - inside the sale's
     * transaction: checked again - its days, its customers, its uses - with
     * the coupon locked, so two sales cannot both take its last use. The
     * customer is $customerId: none for the walk-in one.
     */
    public function redeemAt(Workspace $workspace, SalesDocument $invoice, array $taken, string $channel, ?int $customerId): void
    {
        $coupon  = $this->coupons->findLocked($workspace, $taken['coupon']->id);
        $refused = $coupon
            ? $this->refusal($workspace, $coupon, $channel, $customerId, $this->day($invoice), $this->format($workspace))
            : 'it is no more.';

        if ($refused) {
            throw ValidationException::withMessages(['coupon_code' => "Coupon {$taken['code']} cannot be taken now: ".lcfirst($refused).' Take it off the sale to complete it.']);
        }

        $this->redemptions->keep($invoice, [
            'workspace_id' => $invoice->workspace_id,
            'coupon_id'    => $coupon->id,
            'code'         => $taken['code'],
            'channel'      => $channel,
            'contact_id'   => $invoice->contact_id,
            'amount'       => $taken['amount'],
            'currency'     => $invoice->currency,
            'base_amount'  => Decimal::round(bcmul($taken['amount'], (string) $invoice->exchange_rate, self::SCALE)),
            'redeemed_at'  => now(),
            'released_at'  => null,
        ]);
    }

    /** Why $coupon cannot be taken in $channel on a sale of $contactId's dated $day, if it cannot - what is checked again as the sale is made. */
    private function refusal(Workspace $workspace, LoyaltyCoupon $coupon, string $channel, ?int $contactId, string $day, DocumentFormat $format): ?string
    {
        return match (true) {
            ! WorkspaceApps::for($workspace)->has('loyalty')       => 'Coupons need the Loyalty app: turn it on in the Apps Center first.',
            $coupon->status === LoyaltyCoupon::DRAFT               => 'This coupon is a draft: make it active first.',
            $coupon->status === LoyaltyCoupon::DISABLED            => 'This coupon is disabled.',
            $coupon->stateOn($day) === LoyaltyCoupon::SCHEDULED    => 'This coupon is taken from '.$format->date($coupon->starts_on->toDateString()).'.',
            $coupon->stateOn($day) === LoyaltyCoupon::EXPIRED      => 'This coupon ended on '.$format->date($coupon->ends_on->toDateString()).'.',
            ! in_array($channel, $coupon->channels ?? [], true)    => 'This coupon is not taken '.self::WHERE[$channel].'.',
            $coupon->discount_type === LoyaltyCoupon::FREE_SHIPPING => 'This coupon takes off shipping, at the Online Store alone.',
            ! $coupon->all_customers && ! $contactId               => 'This coupon is for some customers only: choose the customer first.',
            ! $coupon->all_customers && ! $this->coupons->forCustomer($coupon, $contactId) => 'This coupon is not for this customer.',
            $coupon->usage_limit !== null && $this->coupons->uses($coupon) >= $coupon->usage_limit => 'This coupon has been used as many times as it may be.',
            $coupon->per_customer_limit !== null && ! $contactId   => "This coupon counts each customer's uses: choose the customer first.",
            $coupon->per_customer_limit !== null && $this->coupons->uses($coupon, $contactId) >= $coupon->per_customer_limit => 'This customer has used this coupon as many times as one may.',
            default                                                => null,
        };
    }

    /** Whether $coupon is for $itemId - itself, its category or its brand. */
    private function isFor(LoyaltyCoupon $coupon, ?int $itemId, array $kinds): bool
    {
        if (! $itemId) {
            return false;
        }

        $kind = $kinds[$itemId] ?? ['category_id' => null, 'brand_id' => null];

        return $coupon->items->contains(fn ($for) => ($for->item_id !== null && $for->item_id === $itemId)
            || ($for->item_category_id !== null && $for->item_category_id === $kind['category_id'])
            || ($for->item_brand_id !== null && $for->item_brand_id === $kind['brand_id']));
    }

    /**
     * What $coupon takes off $eligible's lines, in the sale's currency: their
     * amounts less their share of the sale's own discount, $own - a percentage
     * of that, at most its most, or its amount - never more than they or the
     * sale, $left after its own discount, come to. Its amounts are in the base
     * currency: divided by the sale's exchange rate, $rate.
     */
    private function amount(LoyaltyCoupon $coupon, array $eligible, string $soldTotal, string $own, string $left, string $rate): string
    {
        $sum  = Decimal::sum(array_column($eligible, 'amount'));
        $base = Decimal::isZero($soldTotal) ? '0.00' : bcsub($sum, Decimal::round(bcdiv(bcmul($own, $sum, self::SCALE), $soldTotal, self::SCALE)), 2);

        $amount = $coupon->discount_type === LoyaltyCoupon::PERCENTAGE
            ? Decimal::round(bcdiv(bcmul($base, (string) $coupon->discount_value, self::SCALE), '100', self::SCALE))
            : Decimal::round(bcdiv((string) $coupon->discount_value, $rate, self::SCALE));

        if ($coupon->discount_type === LoyaltyCoupon::PERCENTAGE && $coupon->max_discount !== null) {
            $amount = Decimal::min($amount, Decimal::round(bcdiv((string) $coupon->max_discount, $rate, self::SCALE)));
        }

        return Decimal::max('0.00', Decimal::min($amount, Decimal::min($base, $left)));
    }

    private function day(SalesDocument $document): string
    {
        return $document->document_date instanceof \DateTimeInterface ? $document->document_date->format('Y-m-d') : substr((string) $document->document_date, 0, 10);
    }

    private function format(Workspace $workspace): DocumentFormat
    {
        return new DocumentFormat($workspace->date_format ?? 'd M Y', $workspace->number_format ?? 'comma_dot');
    }
}
