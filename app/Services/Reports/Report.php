<?php

namespace App\Services\Reports;

use App\Enums\TaxTreatment;
use App\Models\User\Workspace;
use App\Repositories\User\ExpenseReportRepository;
use App\Repositories\User\PurchaseReportRepository;
use App\Repositories\User\SalesReportRepository;
use App\Support\Decimal;
use App\Support\RegionalDefaults;
use Illuminate\Support\Str;

/**
 * One of Basic Reports (Doc 07): built from the source records each time it
 * is asked for - never stored (section 19) - with the filters ReportService
 * has worked out: from, to, as_of, group_by, location_id, contact_id,
 * currency and those a report takes of its own (item_id, category_id,
 * expense_category_id, status, payment_status, payment_account_id,
 * tax_treatment, tax) - and the business's week_start and date_format (Doc
 * 11 section 5).
 */
abstract class Report
{
    public function __construct(
        protected SalesReportRepository $sales,
        protected SalesFigures $figures,
        protected ReportPeriod $period,
        protected PurchaseReportRepository $purchases,
        protected ExpenseReportRepository $expenses,
    ) {}

    abstract public function build(Workspace $workspace, array $filters): ReportTable;

    /** $period, and the one document status the report is narrowed to (section 3), so a printed or exported one says so. */
    protected function inStatus(string $period, array $filters): string
    {
        return isset($filters['status']) ? $period.' · '.Str::headline($filters['status']) : $period;
    }

    /** A column: text, number, money, date or percent; a money column in $currency, or each row's own when null. */
    protected function column(string $key, string $label, string $type = 'text', ?string $currency = null): array
    {
        return ['key' => $key, 'label' => $label, 'type' => $type, 'currency' => $currency];
    }

    /** "01 Oct 2026 - 31 Oct 2026". */
    protected function between(array $filters): string
    {
        return $this->day($filters['from'], $filters).' - '.$this->day($filters['to'], $filters);
    }

    /** A day in the business's date format. */
    protected function day(string $date, array $filters): string
    {
        return date($filters['date_format'] ?? RegionalDefaults::BASE['date_format'], strtotime($date));
    }

    /**
     * Whether tax columns show (section 16): while the business uses taxes,
     * or has tax on sales documents, purchases or expenses from before it
     * stopped.
     */
    protected function taxesShown(Workspace $workspace): bool
    {
        return $workspace->usesTaxes()
            || $this->sales->hasTaxHistory($workspace)
            || $this->purchases->hasTaxHistory($workspace)
            || $this->expenses->hasTaxHistory($workspace);
    }

    /** Whether tax withheld shows: while withholding is on, or anything was withheld - from a customer's payment, a supplier's or an expense's. */
    protected function withholdingShown(Workspace $workspace): bool
    {
        return (bool) $workspace->withholding_tax
            || $this->sales->hasWithholdingHistory($workspace)
            || $this->purchases->hasWithholdingHistory($workspace)
            || $this->expenses->hasWithholdingHistory($workspace);
    }

    /** Doc 21 Phase H2a: whether gift cards show - once any gift card paid one of the business's invoices. */
    protected function giftCardsShown(Workspace $workspace): bool
    {
        return $this->sales->hasGiftCardPayments($workspace);
    }

    /**
     * Drill Down (section 4) from a row that sums documents: the Documents
     * page with the issued invoices and credit notes behind it - its dates,
     * the report's location and currency, and what the row narrows them to.
     */
    protected function documentsLink(string $from, string $to, array $filters, array $narrower = []): string
    {
        return '/documents?'.http_build_query(array_filter([
            'status'      => 'issued',
            'date_from'   => $from,
            'date_to'     => $to,
            'location_id' => $filters['location_id'] ?? null,
            'currency'    => $filters['currency'] ?? null,
            ...$narrower,
        ]));
    }

    /** A tax a document kept, as one key: its name, rate and treatment - what Tax Summary rows and Tax Details share. */
    protected function taxKey(array $tax): string
    {
        return implode('|', [$tax['name'], $tax['rate'], $tax['treatment'] ?? TaxTreatment::Standard->value]);
    }

    /** "VAT 15%" for a charged rate; the tax's name - "Exempt" - for one that charges nothing. */
    protected function taxLabel(array $tax): string
    {
        $treatment = TaxTreatment::tryFrom($tax['treatment'] ?? '') ?? TaxTreatment::Standard;
        $rate      = str_contains((string) $tax['rate'], '.') ? rtrim(rtrim((string) $tax['rate'], '0'), '.') : (string) $tax['rate'];

        return $treatment->charges() ? "{$tax['name']} {$rate}%" : $tax['name'];
    }

    /** Each of $keys summed over $rows, to the cent. */
    protected function totals(array $rows, array $keys): array
    {
        return collect($keys)->mapWithKeys(fn (string $key) => [$key => Decimal::sum(array_column($rows, $key))])->all();
    }

    /** $part as a percentage of $whole, to one place - "12.5" - and none of nothing. */
    protected function percent(string $part, string $whole): ?string
    {
        return Decimal::isZero($whole) ? null : Decimal::round(bcdiv(bcmul($part, '100', 10), $whole, 10), 1);
    }

    /** As percent(), of two counts (Doc 17 Phase H's CRM reports). */
    protected function share(int $part, int $whole): ?string
    {
        return $whole > 0 ? $this->percent((string) $part, (string) $whole) : null;
    }

    protected function add(string $a, string $b): string
    {
        return bcadd($a, $b, 2);
    }

    protected function subtract(string $a, string $b): string
    {
        return bcsub($a, $b, 2);
    }

    protected function negative(string $amount): string
    {
        return bcsub('0', $amount, 2);
    }
}
