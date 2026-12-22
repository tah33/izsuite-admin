<?php

namespace App\Services\Api\Ecommerce;

use App\Enums\DocumentType;
use App\Enums\SalesDocumentStatus;
use App\Models\User\Contact;
use App\Models\User\EcommerceOrder;
use App\Models\User\EcommerceOrderLine;
use App\Models\User\LoyaltyCouponRedemption;
use App\Models\User\SalesDocument;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\LocationRepository;
use App\Repositories\User\SalesDocumentRepository;
use App\Repositories\User\SalesSettingRepository;
use App\Services\Api\BusinessSetup\ExchangeRateService;
use App\Services\Api\Loyalty\LoyaltyCouponSales;
use App\Services\Api\Loyalty\LoyaltyPointSales;
use App\Services\Api\Loyalty\LoyaltyReferralSales;
use App\Services\Api\Loyalty\LoyaltySales;
use App\Services\Api\Sales\SalesLines;
use App\Services\Api\Sales\SalesSnapshots;
use App\Services\Documents\DocumentNumbers;
use App\Services\Documents\DocumentTemplates;
use App\Services\Sales\SalesCalculator;
use App\Services\User\Apps\WorkspaceApps;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;

/**
 * An online order's invoice, issued as the order is confirmed (Doc 19
 * section 19.20 - Phase F2), so the order counts as a sale once from then:
 *
 * - numbered as the business's invoices are, dated the day it is confirmed
 *   and due that day, at the order's location, for its contact (or the one
 *   it was merged into since), in its currency at its rate;
 * - its lines the order's - its products, then its shipping - each at the
 *   price, and with the tax, the order has, totalled as checkout totalled
 *   them (SalesLines, SalesCalculator): a tax changed since is not applied;
 *   less the order's discount (Phase F5b), as the amount it takes off;
 * - the business, customer and template kept as issuing keeps them, the
 *   customer's billing and shipping addresses as the order gives them, the
 *   order's number as the customer's reference, and Settings → Sales's notes
 *   and terms, as a new invoice has them;
 * - made by eCommerce (its source app), so the Sales apps list it.
 */
class EcommerceOrderInvoicing
{
    private const TOTALS = ['subtotal', 'discount_total', 'tax_total', 'grand_total', 'net_total', 'base_grand_total', 'base_tax_total', 'base_net_total', 'taxes'];

    private const TAX = ['tax_rate_id', 'tax_name', 'tax_code', 'tax_rate', 'tax_treatment'];

    public function __construct(
        protected SalesDocumentRepository $salesDocuments,
        protected SalesSettingRepository $salesSettings,
        protected LocationRepository $locations,
        protected SalesLines $salesLines,
        protected SalesCalculator $calculator,
        protected SalesSnapshots $snapshots,
        protected DocumentTemplates $templates,
        protected DocumentNumbers $documentNumbers,
        protected ExchangeRateService $exchangeRates,
        protected EcommerceOrderTotals $totals,
        protected LoyaltySales $loyaltySales,
        protected LoyaltyCouponSales $couponSales,
        protected LoyaltyPointSales $pointSales,
        protected LoyaltyReferralSales $referralSales,
    ) {}

    /** $order's invoice, issued on $today by $user to $contact - inside the transaction that confirms the order. */
    public function issue(Workspace $workspace, User $user, EcommerceOrder $order, Contact $contact, string $today): SalesDocument
    {
        $rows     = $this->rows($workspace, $order);
        $result   = $this->calculate($order, $rows);
        $location = $order->location_id ? $this->locations->findFor($workspace, $order->location_id) : null;
        $settings = $this->salesSettings->forWorkspace($workspace);
        // Doc 21 Phase G2e: the loyalty coupon it took, a part of its discount.
        $coupon   = $this->couponOf($order);

        $invoice = $this->salesDocuments->createMadeBy($workspace, [
            'type'               => DocumentType::Invoice,
            'number'             => $this->documentNumbers->next(
                $workspace,
                DocumentType::Invoice,
                CarbonImmutable::parse($today),
                fn (string $number) => $this->salesDocuments->numberTaken($workspace, DocumentType::Invoice, $number),
                $order->location_id,
            ),
            'status'             => SalesDocumentStatus::Issued,
            'payment_status'     => bccomp($result['grand_total'], '0', 2) > 0 ? SalesDocument::PAYMENT_UNPAID : 'paid',
            'contact_id'         => $contact->id,
            'location_id'        => $order->location_id,
            'document_date'      => $today,
            'due_date'           => $today,
            'payment_terms'      => 0,
            'currency'           => $order->currency,
            'exchange_rate'      => (string) $order->exchange_rate,
            ...$this->exchangeRates->originOf($workspace, $order->currency, $today, (string) $order->exchange_rate),
            'price_tax_mode'     => $order->price_tax_mode,
            'tax_rounding'       => $order->tax_rounding,
            'customer_reference' => $order->number,
            ...$this->discount($order),
            'notes'              => $settings->notes,
            'terms'              => $settings->terms,
            ...Arr::only($result, self::TOTALS),
            'coupon_discount'    => $this->couponPart($coupon, $result),
            // Doc 21 Phase G3e: the loyalty points it spent, their part of its discount.
            ...$this->pointsPart($order, $coupon, $result),
            'balance_due'        => $result['grand_total'],
            'issued_at'          => now(),
            'business_snapshot'  => $this->snapshots->business($workspace, $location, $order->currency),
            'customer_snapshot'  => $this->customer($contact, $order),
            'template_snapshot'  => $this->templates->snapshot($workspace, DocumentType::Invoice),
            'created_by'         => $user->id,
            'updated_by'         => $user->id,
        ], WorkspaceApps::for($workspace)->row('ecommerce')?->app_id);

        $this->salesDocuments->replaceLines($invoice, array_map(fn (array $row, array $calculated) => [...$row, ...$calculated], $rows, $result['lines']));

        // Doc 21 Phase F2c: its loyalty points, pending.
        $this->loyaltySales->issued($invoice);

        // Doc 21 Phase G2e: its coupon's use linked to it - voiding it gives the use back.
        $this->couponSales->invoiced($coupon, $invoice);

        // Doc 21 Phase G3e: the points it spent linked to it - voiding or crediting it gives them back.
        $this->pointSales->invoicedOrder($order, $invoice);

        // Doc 21 Phase H3a: the referral it carries linked to it - qualified on it (Phase H3c).
        $this->referralSales->invoiced($order, $invoice);

        return $invoice;
    }

    /**
     * Phase F5: $order's issued invoice changed with the order - edited while
     * nothing settles it - inside the transaction that edits it: its lines and
     * totals the order's again, owing all of it, and the customer's addresses
     * as the order gives them now. Its number, day and contact stay.
     */
    public function refresh(Workspace $workspace, User $user, EcommerceOrder $order, SalesDocument $invoice, ?Contact $contact): void
    {
        $rows   = $this->rows($workspace, $order);
        $result = $this->calculate($order, $rows);
        $coupon = $this->couponOf($order);

        $this->salesDocuments->replaceLines($invoice, array_map(fn (array $row, array $calculated) => [...$row, ...$calculated], $rows, $result['lines']));
        $this->salesDocuments->update($invoice, [
            ...Arr::only($result, self::TOTALS),
            ...$this->discount($order),
            // Doc 21 Phase G2e: its coupon's part, within the discount as it is now.
            'coupon_discount'   => $this->couponPart($coupon, $result),
            // Doc 21 Phase G3e: its points' part too, after the coupon's.
            ...$this->pointsPart($order, $coupon, $result),
            'payment_status'    => bccomp($result['grand_total'], '0', 2) > 0 ? SalesDocument::PAYMENT_UNPAID : 'paid',
            'balance_due'       => $result['grand_total'],
            // Its contact gone from Contacts: its customer kept as it was issued.
            'customer_snapshot' => $contact ? $this->customer($contact, $order) : $invoice->customer_snapshot,
            'updated_by'        => $user->id,
        ]);

        // Doc 21 Phase F2c: its loyalty points as it is now.
        $this->loyaltySales->rewritten($invoice);

        // Doc 21 Phase H3c: and its referral, where the order comes to nothing, or no longer does.
        $this->referralSales->follow($invoice);
    }

    /** Doc 21 Phase G2e: the loyalty coupon $order took, while it is a use. */
    private function couponOf(EcommerceOrder $order): ?LoyaltyCouponRedemption
    {
        $coupon = $this->couponSales->ofOrder($order);

        return $coupon?->released_at === null ? $coupon : null;
    }

    /** Doc 21 Phase G2e: what $coupon took off - a part of the invoice's discount, $result's, so never more than it: the business may have lowered it. */
    private function couponPart(?LoyaltyCouponRedemption $coupon, array $result): string
    {
        return $coupon ? Decimal::min((string) $coupon->amount, (string) $result['discount_total']) : '0.00';
    }

    /**
     * Doc 21 Phase G3e: the points $order spent and their part of $result's
     * discount - what they took off, within what is left of it after
     * $coupon's part: the business may have lowered it.
     */
    private function pointsPart(EcommerceOrder $order, ?LoyaltyCouponRedemption $coupon, array $result): array
    {
        $left = Decimal::max('0.00', bcsub((string) $result['discount_total'], $this->couponPart($coupon, $result), 2));

        return ['points_redeemed' => (int) $order->points_redeemed, 'points_discount' => Decimal::min((string) $order->points_discount, $left)];
    }

    /** $rows totalled as the order is: its discount (Phase F5b) an amount, shared over them as Sales shares an invoice's. */
    private function calculate(EcommerceOrder $order, array $rows): array
    {
        $off = $this->totals->discountOff($order);

        return $this->calculator->calculate(array_map(fn (array $row) => $this->salesLines->forCalculation($row), $rows), $off === null ? null : EcommerceOrder::AMOUNT, $off, $order->price_tax_mode, $order->tax_rounding, (string) $order->exchange_rate);
    }

    /** Phase F5b: the invoice's discount - the order's, as the amount it takes off - so Sales works its total out alike. */
    private function discount(EcommerceOrder $order): array
    {
        $off = $this->totals->discountOff($order);

        return ['discount_type' => $off === null ? null : EcommerceOrder::AMOUNT, 'discount_value' => $off];
    }

    /**
     * The order's lines as invoice rows, in their order: each product as
     * SalesLines keeps an item's line (its combo's components, its warranty),
     * its variant's options as its description - and the shipping - each with
     * the order's price and tax, never the tax as it is now.
     */
    private function rows(Workspace $workspace, EcommerceOrder $order): array
    {
        $lines = $order->lines->values();
        $rows  = $this->salesLines->rows($workspace, $lines->map(fn (EcommerceOrderLine $line) => [
            'item_id'            => $line->kind === EcommerceOrderLine::PRODUCT ? $line->item_id : null,
            'name'               => $line->name,
            'description'        => $line->options ? implode(', ', array_map(fn (array $option) => trim(($option['name'] ?? '').': '.($option['value'] ?? ''), ': '), $line->options)) : null,
            'quantity'           => (string) $line->quantity,
            'unit'               => $line->unit,
            'unit_price'         => (string) $line->unit_price,
            'price_list_id'      => $line->price_list_id,
            'price_list_rule_id' => $line->price_list_rule_id,
        ])->all());

        return array_map(fn (array $row, EcommerceOrderLine $line) => [
            ...$row,
            ...$line->only(self::TAX),
            'tax_rate' => $line->tax_rate === null ? null : (string) $line->tax_rate,
        ], $rows, $lines->all());
    }

    /** The customer as issuing keeps them, with the addresses the order gives: its shipping one only when it is shipped. */
    private function customer(Contact $contact, EcommerceOrder $order): array
    {
        $address = fn (array $given) => $this->snapshots->addressLines([...Arr::except($given, 'region'), 'state' => $given['region'] ?? null]);

        return [
            ...$this->snapshots->customer($contact),
            'billing_address'  => $address($order->billing_address ?? []),
            'shipping_address' => $order->shipping_address ? $address($order->shipping_address) : null,
        ];
    }
}
