<?php

namespace App\Services\Api\Reports;

use App\Enums\DocumentType;
use App\Enums\Edition;
use App\Enums\ItemLabel;
use App\Models\User\PaymentAccount;
use App\Models\User\Workspace;
use App\Repositories\User\BusinessSettingRepository;
use App\Repositories\User\ContactRepository;
use App\Repositories\User\ExpenseCategoryRepository;
use App\Repositories\User\ItemLabelRepository;
use App\Repositories\User\ItemRepository;
use App\Repositories\User\LoyaltyReportRepository;
use App\Repositories\User\MarketingReportRepository;
use App\Repositories\User\PaymentAccountRepository;
use App\Repositories\User\PosRegisterRepository;
use App\Repositories\User\PosReportRepository;
use App\Repositories\User\StorefrontRepository;
use App\Repositories\User\CustomerPlanRepository;
use App\Services\Documents\DocumentFormat;
use App\Services\Documents\DocumentTemplates;
use App\Services\Documents\GotenbergClient;
use App\Services\Reports\ReportCatalog;
use App\Services\Reports\ReportPeriod;
use App\Services\Reports\ReportTable;
use App\Services\Reports\Sales\SalesSummaryReport;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\WorkspaceAccess;
use App\Services\User\Apps\WorkspaceApps;
use App\Support\Csv;
use App\Support\Xlsx;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The Reports page (Doc 07): its catalog, a report run with its filters, and
 * the same report as CSV, Excel or PDF (section 4) - each built from the
 * source records as it is asked for. Exports are logged.
 */
class ReportService
{
    /** The most periods a grouping by $grain may have. */
    private const MAX_PERIODS = ['day' => 366, 'week' => 400];

    public function __construct(
        protected ReportCatalog $reportCatalog,
        protected ReportPeriod $reportPeriod,
        protected ContactRepository $contactRepository,
        protected ItemRepository $itemRepository,
        protected ItemLabelRepository $itemLabelRepository,
        protected ExpenseCategoryRepository $expenseCategoryRepository,
        protected PaymentAccountRepository $paymentAccountRepository,
        protected BusinessSettingRepository $businessSettingRepository,
        protected DocumentTemplates $documentTemplates,
        protected GotenbergClient $gotenbergClient,
        protected WorkspaceAccess $access,
        protected PosRegisterRepository $posRegisterRepository,
        protected PosReportRepository $posReportRepository,
        protected StorefrontRepository $storefrontRepository,
        protected CustomerPlanRepository $customerPlanRepository,
        protected MarketingReportRepository $marketingReportRepository,
        protected LoyaltyReportRepository $loyaltyReportRepository,
    ) {}

    public function catalog(Workspace $workspace): array
    {
        return $this->reportCatalog->available($workspace);
    }

    /** $input is validated (see RunReportRequest). */
    public function run(Workspace $workspace, string $key, array $input): ReportTable
    {
        return $this->built($workspace, $key, $input)[1];
    }

    /** The report as CSV: its columns, its rows, then its totals - plain numbers, for a spreadsheet. */
    public function csv(Workspace $workspace, string $key, array $input): StreamedResponse
    {
        [$key, $table] = $this->built($workspace, $key, $input, true);

        $this->logged($workspace, $table, 'CSV');

        return Csv::download("{$key}-{$this->reportPeriod->today($workspace)}.csv", array_column($table->columns, 'label'), array_map(
            fn (array $row) => array_map(fn (array $column) => (string) ($row[$column['key']] ?? ''), $table->columns),
            $this->withTotals($table),
        ));
    }

    /** @return array{0: string, 1: string} the report as an Excel workbook - CSV's columns and rows, in typed cells - and its file name */
    public function xlsx(Workspace $workspace, string $key, array $input): array
    {
        [$key, $table] = $this->built($workspace, $key, $input, true);

        $this->logged($workspace, $table, 'Excel');

        return ["{$key}-{$this->reportPeriod->today($workspace)}.xlsx", Xlsx::make($table->title, $table->columns, $this->withTotals($table), (bool) $table->totals)];
    }

    /**
     * @return array{0: string, 1: string} the report as a PDF - in the business's date and number formats, on its
     *                                     paper, landscape when it is wide (Doc 11 section 5) - and its file name
     */
    public function pdf(Workspace $workspace, string $key, array $input): array
    {
        [$key, $table] = $this->built($workspace, $key, $input);
        $template      = $this->documentTemplates->settingsFor($workspace, DocumentType::Invoice, null);

        $this->logged($workspace, $table, 'PDF');

        $html = view('reports.report', [
            'table'    => $table,
            'business' => $this->businessSettingRepository->findFor($workspace)?->business_name ?: $workspace->name,
            'format'   => DocumentFormat::of($workspace->regional()),
            'color'    => $template['color'],
        ])->render();

        // A report is made today: "Powered by izSuite" as the business's plan has it now (Doc 13 section 18).
        $footer = view('documents.footer', ['template' => ['footer_text' => null], 'poweredBy' => ! $workspace->terms()?->removes_branding])->render();

        $paper = $workspace->paper_size === 'letter' ? 'letter' : 'a4';

        return ["{$key}-{$this->reportPeriod->today($workspace)}.pdf", $this->gotenbergClient->pdf($html, count($table->columns) > 8 ? "{$paper}_landscape" : $paper, $footer)];
    }

    /**
     * @return array{0: string, 1: ReportTable} the report's own key - a key it had before gives the one it has now - and
     *                                         the report; $exported as CSV or Excel, eCommerce's only for whoever may
     *                                         export its data (Doc 19 Phase J3)
     */
    private function built(Workspace $workspace, string $key, array $input, bool $exported = false): array
    {
        $entry = $this->reportCatalog->find($workspace, $key);

        abort_if($exported && ! $this->reportCatalog->exportable($entry['key']), 403, WorkspaceAccess::REFUSED);

        // Its own name and key, for one that is another grouped one way (Doc 16 Phase H2a) or one of a class's several (Doc 17 Phase H1).
        return [$entry['key'], app($entry['class'])->build($workspace, [...$this->filters($workspace, $entry['key'], $input), 'report_name' => $entry['name'], 'report_key' => $entry['key']])];
    }

    /** Its rows, then its totals when it has them. */
    private function withTotals(ReportTable $table): array
    {
        return [...$table->rows, ...($table->totals ? [$table->totals] : [])];
    }

    /**
     * The dates and filters a report is built with: the range, an as-of day,
     * the grouping - unless told, its own default (ReportCatalog::
     * DEFAULT_GROUPS) or by month, and always its own for a "Sales by",
     * "Leads by" or performance report - and what it is narrowed to: with
     * the contact, item, category, expense category and account named, each
     * the business's own. CRM's reports (Doc 17 Phase H) also take a sales
     * team, an owner, a lead source, a pipeline and a stage - ids of another
     * business find nothing - and count what the signed-in user sees; POS's
     * (Doc 18 Phase H1) a register and a cashier, at the user's locations;
     * eCommerce's (Doc 19 Phase J3) a storefront at the user's locations;
     * Marketing's (Doc 21 Phase J1) a campaign or a journey at them, and
     * Loyalty's (Phase J3a) a programme.
     */
    private function filters(Workspace $workspace, string $key, array $input): array
    {
        [$from, $to] = $this->reportPeriod->range($workspace, $input['range'] ?? null, $input['date_from'] ?? null, $input['date_to'] ?? null);

        $filters = [
            'from'                => $from,
            'to'                  => $to,
            'as_of'               => $input['as_of'] ?? $this->reportPeriod->today($workspace),
            'group_by'            => ReportCatalog::GROUPED[$key] ?? $input['group_by'] ?? ReportCatalog::DEFAULT_GROUPS[$key] ?? 'month',
            'location_id'         => $input['location_id'] ?? null,
            'location_ids'        => $this->access->locations(),
            'contact_id'          => $input['contact_id'] ?? null,
            'currency'            => $input['currency'] ?? null,
            'item_id'             => $input['item_id'] ?? null,
            'category_id'         => $input['category_id'] ?? null,
            'expense_category_id' => $input['expense_category_id'] ?? null,
            'status'              => $input['status'] ?? null,
            'payment_status'      => $input['payment_status'] ?? null,
            'payment_account_id'  => $input['payment_account_id'] ?? null,
            'tax_treatment'       => $input['tax_treatment'] ?? null,
            'tax'                 => $input['tax'] ?? null,
            'sales_team_id'       => $input['sales_team_id'] ?? null,
            'owner_id'            => $input['owner_id'] ?? null,
            'lead_source_id'      => $input['lead_source_id'] ?? null,
            'pipeline_id'         => $input['pipeline_id'] ?? null,
            'stage_id'            => $input['stage_id'] ?? null,
            'register_id'         => $input['register_id'] ?? null,
            'cashier_id'          => $input['cashier_id'] ?? null,
            'storefront_id'       => $input['storefront_id'] ?? null,
            'customer_plan_id'    => $input['customer_plan_id'] ?? null,
            'campaign_id'         => $input['campaign_id'] ?? null,
            'journey_id'          => $input['journey_id'] ?? null,
            'programme_id'        => $input['programme_id'] ?? null,
            'user'                => $this->access->user(),
            'week_start'          => $workspace->weekStartDay(),
            'date_format'         => $workspace->date_format,
        ];

        // The full Sales app's groupings, only while it is on (Doc 16 Phase H2a).
        if ($key === 'sales-summary' && in_array($filters['group_by'], SalesSummaryReport::FULL_GROUPS, true) && ! WorkspaceApps::for($workspace)->has('sales', Edition::Full)) {
            throw ValidationException::withMessages(['group_by' => 'Only the full Sales app groups sales that way.']);
        }

        $max = self::MAX_PERIODS[$filters['group_by']] ?? null;

        if (in_array($key, ['sales-summary', 'purchase-summary', 'pos-sales-summary', 'pos-sales-by-day', 'pos-average-order', 'ecommerce-sales-summary', 'ecommerce-average-order', 'ecommerce-fulfilment', 'subscription-mrr-movement', 'subscription-revenue-summary', 'subscription-billing-forecast', 'subscription-new', 'subscription-churn', 'subscription-trials', 'subscription-credits', 'ecommerce-cart-conversion', 'ecommerce-returns-refunds', 'marketing-campaign-delivery', 'marketing-email-engagement', 'marketing-campaign-conversion', 'marketing-attributed-sales', 'marketing-unsubscribes', 'marketing-bounces-complaints', 'marketing-audience-growth', 'marketing-feedback-summary', 'marketing-net-promoter-score', 'marketing-customer-satisfaction', 'loyalty-membership', 'loyalty-points-earned', 'loyalty-points-redeemed', 'loyalty-points-expired', 'loyalty-coupon-usage', 'loyalty-reward-redemption', 'loyalty-referral-performance'], true) && $max && count($this->reportPeriod->buckets($from, $to, $filters['group_by'])) >= $max) {
            throw ValidationException::withMessages(['group_by' => 'That range is too long to show '.($filters['group_by'] === 'day' ? 'day by day' : 'week by week').'. Group it by month instead.']);
        }

        if ($key === 'contact-statement') {
            $filters['contact'] = $filters['contact_id'] ? $this->contactRepository->findFor($workspace, (int) $filters['contact_id']) : null;

            if (! $filters['contact']) {
                throw ValidationException::withMessages(['contact_id' => 'Choose the contact to make the statement for.']);
            }

            // One side at a time: as asked, else the contact's own - a contact who is both, as a customer.
            $filters['side'] = $input['side'] ?? ($filters['contact']->isCustomer() ? 'customer' : 'supplier');

            // A side shows its apps' records and values (Doc 12 section 14).
            abort_unless($this->reportCatalog->showsSide($workspace, $filters['side']), 403, WorkspaceAccess::REFUSED);
        }

        if ($filters['item_id']) {
            $filters['item'] = $this->itemRepository->findFor($workspace, (int) $filters['item_id'])
                ?? throw ValidationException::withMessages(['item_id' => 'Choose one of your items.']);
        }

        if ($filters['category_id']) {
            $filters['category'] = $this->itemLabelRepository->findFor($workspace, ItemLabel::Category, (int) $filters['category_id'])
                ?? throw ValidationException::withMessages(['category_id' => 'Choose one of your item categories.']);
        }

        if ($filters['expense_category_id']) {
            $filters['expense_category'] = $this->expenseCategoryRepository->findFor($workspace, (int) $filters['expense_category_id'])
                ?? throw ValidationException::withMessages(['expense_category_id' => 'Choose one of your expense categories.']);
        }

        // POS's (Doc 18 Phase H1): a register, or a cashier who sold or took returns, at the user's locations.
        if ($filters['register_id']) {
            $filters['register'] = $this->posRegisterRepository->findFor($workspace, (int) $filters['register_id'], $filters['location_ids'])
                ?? throw ValidationException::withMessages(['register_id' => 'Choose one of your registers.']);
        }

        if ($filters['cashier_id']) {
            $filters['cashier'] = $this->posReportRepository->cashiers($workspace, $filters['location_ids'])->firstWhere('id', (int) $filters['cashier_id'])
                ?? throw ValidationException::withMessages(['cashier_id' => 'Choose one of your cashiers.']);
        }

        // eCommerce's (Doc 19 Phase J3): a storefront at the user's locations.
        if ($filters['storefront_id']) {
            $filters['storefront'] = $this->storefrontRepository->findFor($workspace, (int) $filters['storefront_id'], $filters['location_ids'])
                ?? throw ValidationException::withMessages(['storefront_id' => 'Choose one of your storefronts.']);
        }

        // Subscriptions' (Doc 20 Phase J1): one of the business's plans.
        if ($filters['customer_plan_id']) {
            $filters['plan'] = $this->customerPlanRepository->findFor($workspace, (int) $filters['customer_plan_id'])
                ?? throw ValidationException::withMessages(['customer_plan_id' => 'Choose one of your plans.']);
        }

        // Marketing's (Doc 21 Phase J1): one of the business's campaigns, or of its journeys, at the user's locations.
        if ($filters['campaign_id']) {
            $filters['campaign_name'] = $this->marketingReportRepository->campaignName($workspace, (int) $filters['campaign_id'], $filters['location_ids'])
                ?? throw ValidationException::withMessages(['campaign_id' => 'Choose one of your campaigns.']);
        }

        if ($filters['journey_id']) {
            $filters['campaign_name'] = 'Journey: '.($this->marketingReportRepository->journeyName($workspace, (int) $filters['journey_id'], $filters['location_ids'])
                ?? throw ValidationException::withMessages(['journey_id' => 'Choose one of your journeys.']));
        }

        // Loyalty's (Doc 21 Phase J3a): one of the business's programmes, seen at the user's locations.
        if ($filters['programme_id']) {
            $filters['programme_name'] = $this->loyaltyReportRepository->programmeName($workspace, (int) $filters['programme_id'], $filters['location_ids'])
                ?? throw ValidationException::withMessages(['programme_id' => 'Choose one of your loyalty programmes.']);
        }

        if ($filters['payment_account_id'] || $key === 'account-transactions') {
            $filters['account']            = $this->account($workspace, $filters['payment_account_id']);
            $filters['payment_account_id'] = $filters['account']->id;
        }

        return $filters;
    }

    /** The account asked for - or, with none, the first active one: Payment Account Transactions shows one account at a time. */
    private function account(Workspace $workspace, mixed $id): PaymentAccount
    {
        if ($id) {
            return $this->paymentAccountRepository->findFor($workspace, (int) $id, $this->access->locations())
                ?? throw ValidationException::withMessages(['payment_account_id' => 'Choose one of your payment accounts.']);
        }

        $accounts = $this->paymentAccountRepository->getFor($workspace, $this->access->locations());

        return $accounts->firstWhere('is_active', true) ?? $accounts->first()
            ?? throw ValidationException::withMessages(['payment_account_id' => 'Add a payment account to see its transactions.']);
    }

    private function logged(Workspace $workspace, ReportTable $table, string $format): void
    {
        ActivityLogService::record('exported', "Exported the {$table->title} report as {$format}", $workspace, ['source' => 'api', 'period' => $table->period]);
    }
}
