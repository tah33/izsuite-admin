<?php

namespace App\Services\Api\Sales;

use App\Services\Api\BusinessSetup\ExchangeRateService;
use App\Services\Api\Loyalty\LoyaltyCouponSales;
use App\Services\Api\Loyalty\LoyaltyPointSales;
use App\Services\Api\Loyalty\LoyaltyReferralIntake;
use App\Services\Shared\EditConflicts;
use App\Enums\DocumentType;
use App\Enums\SalesDocumentStatus;
use App\Models\User\SalesDocument;
use App\Models\User\User;
use App\Models\User\TaxRate;
use App\Models\User\Workspace;
use App\Repositories\User\ContactRepository;
use App\Repositories\User\SalesDocumentRepository;
use App\Repositories\User\SalesSettingRepository;
use App\Services\Sales\SalesCalculator;
use App\Services\Sales\SalesDocumentRules;
use App\Services\Sales\SalesOrderProgress;
use App\Services\Api\Taxes\TransactionOverrides;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\BusinessCalendar;
use App\Services\Shared\WorkspaceAccess;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Sales Lite's quotations, proforma invoices and invoices as they are made
 * and changed (Doc 08 sections 4 to 12): the lists, one document, a new one,
 * an edit, and deleting a draft. Issuing, sending and the other status changes
 * are SalesDocumentFlow's; conversions SalesConversionService's.
 *
 * Every save works the totals out again from the lines (SalesCalculator):
 * what a form shows is never taken as a total. A document takes the business's
 * tax settings when it is made and keeps them, so its totals do not move when
 * those change.
 *
 * An issued invoice cannot be changed. A sent quotation or proforma can, and
 * when the change is one its customer would see, the version before it is
 * kept as a revision (Doc 08 section 12). A confirmed sales order changes only
 * by amend(), with a reason (Doc 16 Phase B).
 */
class SalesDocumentService
{
    use RefusesConflicts;

    private const TOTALS = ['subtotal', 'discount_total', 'tax_total', 'grand_total', 'net_total', 'base_grand_total', 'base_tax_total', 'base_net_total', 'taxes'];

    public function __construct(
        protected SalesDocumentRepository $salesDocumentRepository,
        protected SalesSettingRepository $salesSettingRepository,
        protected ContactRepository $contactRepository,
        protected SalesLines $salesLines,
        protected SalesSnapshots $salesSnapshots,
        protected SalesCalculator $salesCalculator,
        protected SalesDocumentRules $salesDocumentRules,
        protected BusinessCalendar $businessCalendar,
        protected WorkspaceAccess $access,
        protected ExchangeRateService $exchangeRateService,
        protected SalesOrderProgress $salesOrderProgress,
        protected SalesOrderAmendments $salesOrderAmendments,
        protected SalesOrderDeposits $salesOrderDeposits,
        protected SalesPricingChecks $salesPricingChecks,
        protected TransactionOverrides $transactionOverrides,
        protected LoyaltyCouponSales $loyaltyCouponSales,
        protected LoyaltyPointSales $loyaltyPointSales,
        protected LoyaltyReferralIntake $loyaltyReferralIntake,
    ) {}

    /** The business's today, which expiry and overdue are measured by: "2026-10-28". */
    public function today(Workspace $workspace): string
    {
        return $this->businessCalendar->today($workspace)->toDateString();
    }

    public function list(Workspace $workspace, DocumentType $type, array $filters, int $perPage): LengthAwarePaginator
    {
        return $this->salesDocumentRepository->paginateFor($workspace, $type, [...$filters, 'location_ids' => $this->access->locations()], $perPage, $this->today($workspace));
    }

    /** Another business's document - or one of another type - answers like one that does not exist. */
    public function find(Workspace $workspace, DocumentType $type, int $id): SalesDocument
    {
        return $this->salesDocumentRepository->findFor($workspace, $type, $id)
            ?? abort(404, "{$type->label()} not found.");
    }

    /** $data is validated (see SaveSalesDocumentRequest). */
    public function create(Workspace $workspace, DocumentType $type, User $user, array $data): SalesDocument
    {
        $document = DB::transaction(function () use ($workspace, $type, $user, $data) {
            $header = [
                ...$this->header($workspace, $type, $data),
                'type'           => $type,
                // The CRM opportunity it is made from, checked by SaveSalesDocumentRequest (Doc 17 Phase F1).
                'opportunity_id' => $data['opportunity_id'] ?? null,
                'price_tax_mode' => $workspace->price_tax_mode,
                'tax_rounding'   => $workspace->tax_rounding,
                'created_by'     => $user->id,
                'updated_by'     => $user->id,
            ];

            // Made here, it comes from no order, so it deducts no deposit (Doc 16 Phase D2).
            $lines = $this->salesOrderDeposits->checkLines(null, $this->salesLines->rows($workspace, $data['lines'] ?? []));

            // Its prices and discounts, within what the user may give (Doc 16 Phase F2).
            $this->salesPricingChecks->check($workspace, $header, $lines, null);
            $this->transactionOverrides->check($workspace, TaxRate::SALES, $header, $lines);

            // An invoice's coupon, on what it comes to (Doc 21 Phase G2a).
            // Doc 21 Phase G3a: and the loyalty points its customer spends on it.
            [$totals, $rows, $coupon, $points] = $this->couponTotals($workspace, $header, $lines, $type === DocumentType::Invoice ? ($data['coupon_code'] ?? null) : null, $type === DocumentType::Invoice ? ($data['loyalty_points'] ?? null) : null);
            $this->loyaltyCouponSales->refuseIf($coupon);
            $this->loyaltyPointSales->refuseIf($points);

            // Doc 21 Phase H3e: the referral code its customer gives, kept until it is issued.
            $referral = $type === DocumentType::Invoice ? $this->loyaltyReferralIntake->kept($workspace, $header['document_date'], $data['referral_code'] ?? null, $header['contact_id']) : null;

            $document = $this->salesDocumentRepository->create($workspace, [...$header, ...$totals, 'referral_code' => $referral]);

            if ($type === DocumentType::Invoice) {
                $this->loyaltyCouponSales->keep($document, $coupon);
            }
            // Made here, it comes from nothing: its lines link to none - nor to a subscription's period (Doc 20 Phase C1).
            $this->salesDocumentRepository->replaceLines($document, array_map(fn (array $row) => [...$row, 'source_line_id' => null, 'customer_subscription_period_id' => null], $rows));

            return $document;
        });

        $document = $this->salesDocumentRepository->loadShown($document);

        // Each write is logged here, by what it is, so LogApiWriteActivity does
        // not add its own vaguer "POST api/v1/sales/invoices" entry.
        ActivityLogService::record('created', 'Added '.$this->describe($document), $document, ['source' => 'api']);

        return $document;
    }

    public function update(Workspace $workspace, DocumentType $type, int $id, User $user, array $data): SalesDocument
    {
        $document = $this->find($workspace, $type, $id);

        // Changed by someone else since it was opened: refused (Doc 14 section 22).
        EditConflicts::ensureUnchanged($document, 'this document');
        $today    = $this->today($workspace);

        if (! $this->salesDocumentRules->allows($document, 'edit', $today)) {
            $this->refuse($type === DocumentType::Invoice
                ? 'An issued invoice cannot be changed. Correct it with a credit note.'
                : "This {$this->noun($type)} is {$this->salesDocumentRules->status($document, $today)} and can no longer be changed.");
        }

        $before  = $this->salesSnapshots->document($document);
        $revised = DB::transaction(function () use ($workspace, $type, $user, $data, $document, $before) {
            $header = [...$this->header($workspace, $type, $data), 'updated_by' => $user->id];

            // An invoice of a sales order keeps deducting its deposits, within what each has left (Doc 16 Phase D2).
            $lines = $this->salesOrderDeposits->checkLines($document, $this->salesLines->rows($workspace, $data['lines'] ?? []));

            // Its prices and discounts, within what the user may give (Doc 16 Phase F2).
            $this->salesPricingChecks->check($workspace, $header, $lines, $document);
            $this->transactionOverrides->check($workspace, TaxRate::SALES, $header, $lines, [$document, $document->source]);

            // An invoice's coupon - the form's, or the one it has when the form does not say - on what it comes to now (Doc 21 Phase G2a).
            $code = $type !== DocumentType::Invoice ? null
                : (array_key_exists('coupon_code', $data) ? $data['coupon_code'] : $this->loyaltyCouponSales->codeOf($document));
            // Doc 21 Phase G3a: its loyalty points - the form's, or those it holds when the form does not say.
            $spend = $type !== DocumentType::Invoice ? null
                : (array_key_exists('loyalty_points', $data) ? $data['loyalty_points'] : ((int) $document->points_redeemed ?: null));
            [$totals, $rows, $coupon, $points] = $this->couponTotals($workspace, [...$header, ...$document->only(['price_tax_mode', 'tax_rounding'])], $lines, $code, $spend);
            $this->loyaltyCouponSales->refuseIf($coupon);
            $this->loyaltyPointSales->refuseIf($points);
            // Doc 21 Phase H3e: its referral code - the form's, or the one it has when the form does not say.
            $referral = $type !== DocumentType::Invoice ? null
                : $this->loyaltyReferralIntake->kept($workspace, $header['document_date'], array_key_exists('referral_code', $data) ? $data['referral_code'] : $document->referral_code, $header['contact_id'], (bool) $document->is_deposit);
            $rows = $this->subscriptionLinks($document, $this->sourceLinks($document, $rows));

            $this->salesDocumentRepository->update($document, [...$header, ...$totals, 'referral_code' => $referral]);

            if ($type === DocumentType::Invoice) {
                $this->loyaltyCouponSales->keep($document, $coupon);
            }

            // A sales order's lines keep who they are, for what is made from them (Doc 16 Phase B).
            $type === DocumentType::SalesOrder
                ? $this->salesDocumentRepository->syncLines($document, $rows)
                : $this->salesDocumentRepository->replaceLines($document, $rows);

            $after = $this->salesSnapshots->document($this->salesDocumentRepository->loadShown($document));

            if ($document->status !== SalesDocumentStatus::Sent || ! $this->salesSnapshots->differ($before, $after)) {
                return false;
            }

            $this->salesDocumentRepository->addRevision($document, $document->revision, $before, $user->id);
            $this->salesDocumentRepository->update($document, ['revision' => $document->revision + 1]);

            return true;
        });

        ActivityLogService::record('updated', 'Updated '.$this->describe($document).($revised ? " - now revision {$document->revision}" : ''), $document, ['source' => 'api']);

        return $this->salesDocumentRepository->loadShown($document);
    }

    /**
     * A confirmed or held sales order changed (Doc 16 section 16.9: "Controlled
     * amendments are allowed with permission and a recorded reason"). Its
     * customer and currency stay. A line keeps at least what was delivered or
     * invoiced of it, and one with any of that - or a line made from it -
     * stays (SalesOrderAmendments). The version before is kept as a revision
     * with $reason, and the customer as the order now shows them.
     */
    public function amend(Workspace $workspace, DocumentType $type, int $id, User $user, array $data, string $reason): SalesDocument
    {
        $document = $this->find($workspace, $type, $id);

        EditConflicts::ensureUnchanged($document, 'this order');

        if (! $this->salesDocumentRules->allows($document, 'amend', $this->today($workspace))) {
            $this->refuse('Only a confirmed sales order, or one on hold, can be amended.');
        }

        $this->salesOrderAmendments->check($document, $data);

        $before = $this->salesSnapshots->document($document);

        DB::transaction(function () use ($workspace, $type, $user, $data, $document, $before, $reason) {
            $header = [...$this->header($workspace, $type, $data), 'updated_by' => $user->id];

            [$totals, $rows] = $this->totals([...$header, ...$document->only(['price_tax_mode', 'tax_rounding'])], $this->salesLines->rows($workspace, $data['lines'] ?? []));

            $this->salesDocumentRepository->update($document, [...$header, ...$totals]);
            $this->salesDocumentRepository->syncLines($document, $rows);
            $this->salesDocumentRepository->addRevision($document, $document->revision, $before, $user->id, $reason);
            $this->salesDocumentRepository->loadLineItems($document);
            $this->salesDocumentRepository->update($document, [
                'revision'          => $document->revision + 1,
                'customer_snapshot' => $this->salesSnapshots->customerOf($document),
                'delivery_status'   => $this->salesOrderProgress->deliveryStatus($document),
                'invoice_status'    => $this->salesOrderProgress->invoiceStatus($document),
            ]);
        });

        ActivityLogService::record('updated', 'Amended '.$this->describe($document)." - now revision {$document->revision}: {$reason}", $document, ['source' => 'api', 'reason' => $reason]);

        return $this->salesDocumentRepository->loadShown($document);
    }

    /**
     * $rows' links to the lines of the document $document was made from, kept
     * through an edit - an invoice's to its sales order's, which count what it
     * bills (Doc 16 Phase B2). A link to any other line is dropped.
     */
    /**
     * A recurring invoice's draft reviewed (Doc 20 Phase C1): each line keeps
     * the subscription's billing period it bills - one its lines bill
     * already; any other is none.
     */
    private function subscriptionLinks(SalesDocument $document, array $rows): array
    {
        $own = $this->salesDocumentRepository->subscriptionPeriodIdsOf($document);

        return array_map(fn (array $row) => [...$row, 'customer_subscription_period_id' => in_array($row['customer_subscription_period_id'] ?? null, $own, true) ? $row['customer_subscription_period_id'] : null], $rows);
    }

    private function sourceLinks(SalesDocument $document, array $rows): array
    {
        $linked  = array_values(array_filter(array_column($rows, 'source_line_id')));
        $allowed = $document->source_id ? $this->salesDocumentRepository->lineIdsOf($document->source_id, $linked) : [];

        return array_map(fn (array $row) => [...$row, 'source_line_id' => in_array($row['source_line_id'] ?? null, $allowed, true) ? $row['source_line_id'] : null], $rows);
    }

    public function delete(Workspace $workspace, DocumentType $type, int $id): void
    {
        $document = $this->find($workspace, $type, $id);

        if (! $this->salesDocumentRules->allows($document, 'delete', $this->today($workspace))) {
            $this->refuse('Only a draft can be deleted. '.($type->isOffer() ? 'Cancel it instead.' : "Void an issued {$this->noun($type)} instead."));
        }

        $this->salesDocumentRepository->delete($document);

        ActivityLogService::record('deleted', 'Deleted '.$this->describe($document), $document, ['source' => 'api']);
    }

    /**
     * The totals of a document with $header's discount, tax settings and
     * exchange rate, and its line rows with their amounts filled in.
     *
     * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>}
     */
    public function totals(array $header, array $rows): array
    {
        $result = $this->salesCalculator->calculate(
            array_map(fn (array $row) => $this->salesLines->forCalculation($row), $rows),
            $header['discount_type'] ?? null,
            isset($header['discount_value']) ? (string) $header['discount_value'] : null,
            $header['price_tax_mode'],
            $header['tax_rounding'],
            (string) $header['exchange_rate'],
        );

        foreach ($rows as $key => $row) {
            $rows[$key] = [...$row, ...$result['lines'][$key]];
        }

        return [Arr::only($result, self::TOTALS), $rows];
    }

    /**
     * Its totals with the coupon $code, if any (Doc 21 Phase G2a): worked out
     * on what the sale comes to with its own discount, what the coupon takes
     * off then joins that discount - shared over its lines before tax, as the
     * online store's codes are. A role's discount limit counts its own alone.
     *
     * (Doc 21 Phase G3a) Then the loyalty $points its customer spends, on what
     * it comes to with its coupon: what they take off joins its discount too.
     *
     * @return array{0: array, 1: array, 2: ?array, 3: ?array} the totals with coupon_discount, points_redeemed and points_discount, the rows, the coupon taken and the points spent - or why not
     */
    public function couponTotals(Workspace $workspace, array $header, array $lines, ?string $code, ?int $points = null): array
    {
        [$totals, $rows] = $this->totals($header, $lines);
        $taken           = $this->loyaltyCouponSales->take($workspace, $header, $rows, $totals, $code);
        $coupon          = isset($taken['amount']) && ! Decimal::isZero($taken['amount']) ? $taken['amount'] : '0.00';

        if (! Decimal::isZero($coupon)) {
            [$totals, $rows] = $this->totals([...$header, 'discount_type' => 'amount', 'discount_value' => bcadd((string) $totals['discount_total'], $coupon, 2)], $lines);
        }

        $spent = $this->loyaltyPointSales->take($workspace, $header, $rows, $totals, $points);
        $off   = $spent['amount'] ?? '0.00';

        if (! Decimal::isZero($off)) {
            [$totals, $rows] = $this->totals([...$header, 'discount_type' => 'amount', 'discount_value' => bcadd((string) $totals['discount_total'], $off, 2)], $lines);
        }

        return [[...$totals, 'coupon_discount' => $coupon, 'points_redeemed' => isset($spent['amount']) ? $spent['points'] : 0, 'points_discount' => $off], $rows, $taken, $spent];
    }

    /** What the log calls it: "invoice INV-00001", or "draft invoice for "Uddin Traders"". */
    public function describe(SalesDocument $document): string
    {
        $noun = $this->noun($document->type);

        return $document->number
            ? "{$noun} {$document->number}"
            : "draft {$noun} for \"".Str::limit($document->contact?->name ?? 'a customer', 100).'"';
    }

    private function noun(DocumentType $type): string
    {
        return Str::lower($type->label());
    }

    /**
     * The header fields as kept. An invoice's due date is the form's, or its
     * date plus the payment terms - the form's, the customer's or the
     * business's (Doc 11 section 14). A sales order keeps its terms for the
     * invoices made from it (Doc 16 section 16.9). A document in the base
     * currency has an exchange rate of 1.
     */
    private function header(Workspace $workspace, DocumentType $type, array $data): array
    {
        $discount = ($data['discount_type'] ?? null) && ! Decimal::isZero(isset($data['discount_value']) ? (string) $data['discount_value'] : null);
        $terms    = in_array($type, [DocumentType::Invoice, DocumentType::SalesOrder], true) ? $this->paymentTerms($workspace, $data) : null;
        $rate     = $data['currency'] === $workspace->base_currency ? '1' : (string) ($data['exchange_rate'] ?? '1');

        return [
            'contact_id'           => $data['contact_id'] ?? null,
            'location_id'          => $data['location_id'] ?? null,
            'document_date'        => $data['document_date'],
            'due_date'             => $type === DocumentType::Invoice
                ? ($data['due_date'] ?? CarbonImmutable::parse($data['document_date'])->addDays($terms)->toDateString())
                : null,
            'expiry_date'          => $type->isOffer() ? ($data['expiry_date'] ?? null) : null,
            'payment_terms'        => $terms,
            'currency'             => $data['currency'],
            'exchange_rate'        => $rate,
            ...$this->exchangeRateService->originOf($workspace, $data['currency'], $data['document_date'], $rate),
            'customer_reference'   => $data['customer_reference'] ?? null,
            'sales_reference'      => $data['sales_reference'] ?? null,
            'discount_type'        => $discount ? $data['discount_type'] : null,
            'discount_value'       => $discount ? (string) $data['discount_value'] : null,
            'notes'                => $data['notes'] ?? null,
            'internal_notes'       => $data['internal_notes'] ?? null,
            'terms'                => $data['terms'] ?? null,
            'payment_instructions' => $data['payment_instructions'] ?? null,
            ...$this->fullFields($data),
            // An invoice made from a sales order: why it may bill beyond what the order has left - kept unless its form says (Phase B2).
            ...($type === DocumentType::Invoice && array_key_exists('over_invoice_reason', $data) ? ['over_invoice_reason' => filled($data['over_invoice_reason']) ? trim($data['over_invoice_reason']) : null] : []),
            // Why its discount goes past what the user's role gives (Doc 16 Phase F2).
            ...(array_key_exists('discount_reason', $data) ? ['discount_reason' => filled($data['discount_reason']) ? trim($data['discount_reason']) : null] : []),
        ];
    }

    /**
     * The full Sales app's fields $data carries (Doc 16 Phase A) - none from
     * Sales Lite's form, which leaves them as they are. An address with
     * nothing in it is none: the customer's.
     */
    private function fullFields(array $data): array
    {
        $fields = Arr::only($data, SalesDocument::FULL_FIELDS);

        foreach (['billing_address', 'shipping_address'] as $address) {
            if (array_key_exists($address, $fields)) {
                $parts            = array_filter(Arr::only((array) $fields[$address], SalesDocument::ADDRESS_PARTS), fn ($part) => filled($part));
                $fields[$address] = $parts ? [...array_fill_keys(SalesDocument::ADDRESS_PARTS, null), ...array_map(fn ($part) => trim((string) $part), $parts)] : null;
            }
        }

        foreach (['shipping_method', 'shipping_terms'] as $text) {
            if (array_key_exists($text, $fields)) {
                $fields[$text] = filled($fields[$text]) ? trim($fields[$text]) : null;
            }
        }

        return $fields;
    }

    private function paymentTerms(Workspace $workspace, array $data): int
    {
        return (int) ($data['payment_terms']
            ?? ($data['contact_id'] ?? null ? $this->contactRepository->findFor($workspace, $data['contact_id'])?->customer_payment_terms : null)
            ?? $this->salesSettingRepository->forWorkspace($workspace)->payment_terms);
    }
}
