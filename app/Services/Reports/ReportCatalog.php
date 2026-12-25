<?php

namespace App\Services\Reports;

use App\Enums\Edition;
use App\Models\Frontend\Application;
use App\Models\User\Workspace;
use App\Repositories\User\ExpenseReportRepository;
use App\Repositories\User\PurchaseReportRepository;
use App\Repositories\User\SalesReportRepository;
use App\Repositories\User\CrmSettingRepository;
use App\Services\Reports\Accounts\AccountTransactionsReport;
use App\Services\Reports\Crm\ActivityCompletionReport;
use App\Services\Reports\Crm\CampaignOpportunityReport;
use App\Services\Reports\Crm\ClosedOpportunitiesReport;
use App\Services\Reports\Crm\ForecastReport;
use App\Services\Reports\Crm\LeadRateReport;
use App\Services\Reports\Crm\LeadResponseReport;
use App\Services\Reports\Crm\LeadsByReport;
use App\Services\Reports\Crm\LostReasonsReport;
use App\Services\Reports\Crm\OpportunitiesByStageReport;
use App\Services\Reports\Crm\OpportunityListReport;
use App\Services\Reports\Crm\OverdueActivitiesReport;
use App\Services\Reports\Crm\PerformanceReport;
use App\Services\Reports\Crm\StageDurationReport;
use App\Services\Reports\Crm\WinRateReport;
use App\Services\Reports\Ecommerce\EcommerceAbandonedCartsReport;
use App\Services\Reports\Ecommerce\EcommerceAverageOrderReport;
use App\Services\Reports\Ecommerce\EcommerceCartConversionReport;
use App\Services\Reports\Ecommerce\EcommerceDigitalDeliveryReport;
use App\Services\Reports\Ecommerce\EcommerceDiscountsReport;
use App\Services\Reports\Ecommerce\EcommerceFulfilmentReport;
use App\Services\Reports\Ecommerce\EcommerceMarginReport;
use App\Services\Reports\Ecommerce\EcommerceOrdersByStatusReport;
use App\Services\Reports\Ecommerce\EcommercePaymentFailuresReport;
use App\Services\Reports\Ecommerce\EcommercePaymentMethodsReport;
use App\Services\Reports\Ecommerce\EcommerceReturnsRefundsReport;
use App\Services\Reports\Ecommerce\EcommerceReviewsReport;
use App\Services\Reports\Ecommerce\EcommerceSalesByReport;
use App\Services\Reports\Ecommerce\EcommerceShippingMethodsReport;
use App\Services\Reports\Expenses\ExpensesByCategoryReport;
use App\Services\Reports\Expenses\ExpenseSummaryReport;
use App\Services\Reports\Loyalty\CouponUsageReport;
use App\Services\Reports\Loyalty\GiftCardBalancesReport;
use App\Services\Reports\Loyalty\LoyaltyMembershipReport;
use App\Services\Reports\Loyalty\OutstandingPointsReport;
use App\Services\Reports\Loyalty\PointsEarnedReport;
use App\Services\Reports\Loyalty\PointsExpiredReport;
use App\Services\Reports\Loyalty\PointsRedeemedReport;
use App\Services\Reports\Loyalty\ReferralPerformanceReport;
use App\Services\Reports\Loyalty\RewardRedemptionReport;
use App\Services\Reports\Loyalty\TierPerformanceReport;
use App\Services\Reports\Marketing\AttributedSalesReport;
use App\Services\Reports\Marketing\AudienceGrowthReport;
use App\Services\Reports\Marketing\BounceComplaintReport;
use App\Services\Reports\Marketing\CampaignConversionReport;
use App\Services\Reports\Marketing\CampaignDeliveryReport;
use App\Services\Reports\Marketing\CampaignSummaryReport;
use App\Services\Reports\Marketing\CommunicationCostReport;
use App\Services\Reports\Marketing\ContactStatusReport;
use App\Services\Reports\Marketing\CustomerSatisfactionReport;
use App\Services\Reports\Marketing\EmailEngagementReport;
use App\Services\Reports\Marketing\FeedbackSummaryReport;
use App\Services\Reports\Marketing\LinkClicksReport;
use App\Services\Reports\Marketing\NetPromoterScoreReport;
use App\Services\Reports\Marketing\UnsubscribeReport;
use App\Services\Reports\Pos\PosAverageOrderReport;
use App\Services\Reports\Pos\PosCashMovementsReport;
use App\Services\Reports\Pos\PosCashVariancesReport;
use App\Services\Reports\Pos\PosDiscountsReport;
use App\Services\Reports\Pos\PosMarginReport;
use App\Services\Reports\Pos\PosPaymentMethodsReport;
use App\Services\Reports\Pos\PosReturnsReport;
use App\Services\Reports\Pos\PosSalesByReport;
use App\Services\Reports\Pos\PosSessionsReport;
use App\Services\Reports\Pos\PosTaxesReport;
use App\Services\Reports\Pos\PosTopItemsReport;
use App\Services\Reports\Pos\PosVoidsReport;
use App\Services\Reports\Subscriptions\SubscriptionActivationsReport;
use App\Services\Reports\Subscriptions\SubscriptionCancellationReasonsReport;
use App\Services\Reports\Subscriptions\SubscriptionCancellationsReport;
use App\Services\Reports\Subscriptions\SubscriptionCreditsReport;
use App\Services\Reports\Subscriptions\SubscriptionChurnReport;
use App\Services\Reports\Subscriptions\SubscriptionForecastReport;
use App\Services\Reports\Subscriptions\SubscriptionInvoicesReport;
use App\Services\Reports\Subscriptions\SubscriptionInvoicingIssuesReport;
use App\Services\Reports\Subscriptions\SubscriptionMrrMovementReport;
use App\Services\Reports\Subscriptions\SubscriptionMrrReport;
use App\Services\Reports\Subscriptions\SubscriptionPastDueReport;
use App\Services\Reports\Subscriptions\SubscriptionPausesReport;
use App\Services\Reports\Subscriptions\SubscriptionPaymentFailuresReport;
use App\Services\Reports\Subscriptions\SubscriptionPlanChangesReport;
use App\Services\Reports\Subscriptions\SubscriptionRenewalsReport;
use App\Services\Reports\Subscriptions\SubscriptionRevenueByPlanReport;
use App\Services\Reports\Subscriptions\SubscriptionRevenueReport;
use App\Services\Reports\Subscriptions\SubscriptionStatusReport;
use App\Services\Reports\Subscriptions\SubscriptionTrialsReport;
use App\Services\Reports\Subscriptions\SubscriptionUnpaidReport;
use App\Services\Reports\Subscriptions\SubscriptionUsageReport;
use App\Services\Reports\Purchases\OutstandingPurchasesReport;
use App\Services\Reports\Purchases\PaymentsMadeReport;
use App\Services\Reports\Purchases\PurchaseSummaryReport;
use App\Services\Reports\Sales\ContactStatementReport;
use App\Services\Reports\Sales\CreditExposureReport;
use App\Services\Reports\Sales\CreditNotesReport;
use App\Services\Reports\Sales\CreditRefundsReport;
use App\Services\Reports\Sales\DeliveryPerformanceReport;
use App\Services\Reports\Sales\DiscountReport;
use App\Services\Reports\Sales\ExpiredQuotationsReport;
use App\Services\Reports\Sales\InvoicePaymentsReport;
use App\Services\Reports\Sales\OrderBacklogReport;
use App\Services\Reports\Sales\OrdersToDeliverReport;
use App\Services\Reports\Sales\OrdersToInvoiceReport;
use App\Services\Reports\Sales\OutstandingInvoicesReport;
use App\Services\Reports\Sales\PaymentsReceivedReport;
use App\Services\Reports\Sales\PriceListUsageReport;
use App\Services\Reports\Sales\QuotationConversionReport;
use App\Services\Reports\Sales\QuotationPerformanceReport;
use App\Services\Reports\Sales\ReturnsReport;
use App\Services\Reports\Sales\SalesMarginReport;
use App\Services\Reports\Sales\SalesSummaryReport;
use App\Services\Reports\Sales\SalesTrendReport;
use App\Services\Reports\Sales\TaxDetailsReport;
use App\Services\Reports\Sales\TaxSummaryReport;
use App\Services\Reports\Sales\TopCustomersReport;
use App\Services\Reports\Sales\TopItemsReport;
use App\Services\Shared\WorkspaceAccess;
use App\Services\User\Apps\WorkspaceApps;
use Illuminate\Support\Collection;

/**
 * The Reports page's reports (Doc 07 section 2, Doc 08 section 22, Doc 09
 * section 19, Doc 10 section 18), by category, with the filters each takes
 * (section 3). An app's reports show while the business has its records -
 * on, or turned off since (Doc 06 section 19); Payments Made while
 * Purchases or Expenses has; Contact Statement while any of the three has;
 * Tax Summary and Tax Details while taxes are on or tax history exists (Doc
 * 07 section 16); Payment Account Transactions always; the full Sales app's
 * while it is on (Doc 16 section 16.26); CRM's while it is on (Doc 17 section
 * 17.29) - its leads', opportunities' and activities' (Phases H1 to H3) -
 * the lead reports while the business uses leads; POS's while the business
 * has its records (Doc 18 section 18.36); eCommerce's while the business has
 * its records (Doc 19 section 19.41); Subscriptions' while the business has
 * its records (Doc 20 section 20.35); Marketing's, and Loyalty's, while the
 * business has their records (Doc 21 section 21.35). Each only for a
 * role that may see what it shows, values included (PARTS) - the tax reports
 * with Tax Information too, the account's with its balances, CRM's with View
 * CRM Reports and the view of what each counts (CRM), POS's with View POS
 * Reports and the view of what each counts (POS), eCommerce's with View
 * eCommerce Reports and the view of what each counts (ECOMMERCE),
 * Subscriptions' with View Subscription Reports and View Subscriptions
 * (SUBSCRIPTIONS), Marketing's with View Marketing Reports and the view of
 * what each counts (MARKETING), Loyalty's with View Loyalty Reports and View
 * Loyalty (LOYALTY) - and eCommerce's exported only with Export eCommerce
 * Data, Subscriptions' with Export Subscription Data, Marketing's with Export
 * Marketing Data, Loyalty's with Export Loyalty Data (exportable()); another
 * is not found.
 */
class ReportCatalog
{
    /**
     * The document statuses a report narrows to (Doc 07 section 3): expired
     * quotations' and open orders'. Every other report counts issued or
     * recorded documents alone, or gives each status figures of its own.
     */
    public const STATUSES = ['draft', 'sent', 'confirmed', 'on_hold'];

    public const CATEGORIES = [
        'sales'     => 'Sales & Receivables',
        'purchases' => 'Purchases & Payables',
        'expenses'  => 'Expenses',
        'taxes'     => 'Taxes',
        'contacts'  => 'Contacts',
        'accounts'  => 'Payment Accounts',
        'crm'       => 'CRM',
        'pos'       => 'Point of Sale',
        'ecommerce' => 'eCommerce',
        'subscriptions' => 'Subscriptions',
        'marketing' => 'Marketing',
        'loyalty'   => 'Loyalty',
    ];

    /** Keys a report was known by before, and the report each is now. */
    private const ALIASES = ['customer-statement' => 'contact-statement'];

    /** The reports that are another one grouped one way, always (Doc 16 Phase H2a, Doc 17 Phases H1 and H3): the grouping each is built with. */
    public const GROUPED = [
        'sales-by-customer' => 'customer', 'sales-by-item' => 'item', 'sales-by-category' => 'category', 'sales-by-brand' => 'brand',
        'sales-by-location' => 'location', 'sales-by-salesperson' => 'salesperson', 'sales-by-team' => 'team', 'sales-by-source' => 'source',
        'leads-by-source'   => 'source', 'leads-by-owner' => 'owner', 'leads-by-status' => 'status',
        'sales-team-performance' => 'team', 'salesperson-performance' => 'owner',
        // Doc 18 Phase H1: POS Sales Summary, each grouped one way.
        'pos-sales-by-location' => 'location', 'pos-sales-by-register' => 'register', 'pos-sales-by-cashier' => 'cashier', 'pos-sales-by-salesperson' => 'salesperson',
        'pos-sales-by-item' => 'item', 'pos-sales-by-category' => 'category', 'pos-sales-by-brand' => 'brand', 'pos-sales-by-hour' => 'hour', 'pos-sales-by-day' => 'day',
        // Doc 19 Phase J3: eCommerce Sales Summary, each grouped one way - Sales by Source or Campaign by either of two (DEFAULT_GROUPS).
        'ecommerce-sales-by-storefront' => 'storefront', 'ecommerce-sales-by-product' => 'product', 'ecommerce-sales-by-category' => 'category',
        'ecommerce-sales-by-brand' => 'brand', 'ecommerce-sales-by-country' => 'country', 'ecommerce-sales-by-customer' => 'customer',
        // Doc 20 Phase J1: Subscription Revenue Summary by customer.
        'subscription-revenue-by-customer' => 'customer',
    ];

    /** How a report with a Group By groups its rows unless told - by month for any not named. */
    public const DEFAULT_GROUPS = [
        'expenses-by-category' => 'category', 'pipeline-value' => 'stage', 'pos-sales-summary' => 'day', 'pos-average-order' => 'day',
        'ecommerce-sales-summary' => 'day', 'ecommerce-orders-by-status' => 'order_status', 'ecommerce-sales-by-source' => 'source', 'ecommerce-average-order' => 'day',
        'ecommerce-fulfilment' => 'month', 'ecommerce-digital-delivery' => 'product',
        'subscription-mrr' => 'plan', 'subscription-mrr-movement' => 'month', 'subscription-revenue-summary' => 'month', 'subscription-billing-forecast' => 'month',
        'subscription-new' => 'source', 'subscription-churn' => 'month', 'subscription-trials' => 'month', 'subscription-unpaid' => 'customer', 'subscription-credits' => 'month', 'subscription-usage' => 'metric',
        'marketing-campaign-delivery' => 'campaign', 'marketing-email-engagement' => 'campaign', 'marketing-campaign-conversion' => 'campaign', 'marketing-attributed-sales' => 'campaign',
        'marketing-unsubscribes' => 'campaign', 'marketing-bounces-complaints' => 'reason', 'marketing-audience-growth' => 'month', 'marketing-communication-cost' => 'month',
        'marketing-feedback-summary' => 'about', 'marketing-net-promoter-score' => 'month', 'marketing-customer-satisfaction' => 'month',
        'loyalty-membership' => 'programme', 'loyalty-points-earned' => 'source', 'loyalty-points-redeemed' => 'source', 'loyalty-points-expired' => 'month', 'loyalty-outstanding-points' => 'programme',
        'loyalty-coupon-usage' => 'coupon', 'loyalty-reward-redemption' => 'reward', 'loyalty-gift-card-balances' => 'card_status', 'loyalty-referral-performance' => 'programme',
    ];

    /**
     * What CRM's reports need (Doc 17 section 17.29): CRM on, View CRM
     * Reports, and the view of what each counts - leads (while the business
     * uses them), opportunities or activities.
     */
    private const CRM = ['crm_leads' => 'crm.leads.view', 'crm_opportunities' => 'crm.opportunities.view', 'crm_activities' => 'crm.activities.view', 'crm_campaigns' => 'crm.opportunities.view'];

    /**
     * What POS's reports need (Doc 18 section 18.36): View POS Reports, and
     * the view of what each counts - its orders, for its sales (Phase H1) -
     * and (Phase H2) its returns, taxes besides, or items' costs besides -
     * and (Phase H3) its sessions, or its cash movements.
     */
    private const POS = [
        'pos_sales'   => ['pos.orders.view'],
        'pos_returns' => ['pos.returns.view'],
        'pos_taxes'   => ['pos.orders.view', 'taxes.view'],
        'pos_costs'   => ['pos.orders.view', 'items.costs'],
        'pos_sessions' => ['pos.sessions.view'],
        'pos_cash'    => ['pos.cash.view'],
    ];

    /**
     * What eCommerce's reports need (Doc 19 section 19.41): View eCommerce
     * Reports, and the view of what each counts - its orders, for its sales
     * (Phase J3) - and (Phase J5b) items' costs besides, for the margin, or
     * Moderate Reviews, for its reviews.
     */
    private const ECOMMERCE = [
        'ecommerce_sales'   => ['ecommerce.orders.view'],
        'ecommerce_costs'   => ['ecommerce.orders.view', 'items.costs'],
        'ecommerce_reviews' => ['ecommerce.reviews.moderate'],
    ];

    /**
     * What Subscriptions' reports need (Doc 20 section 20.35 - Phase J1):
     * View Subscription Reports, and the view of what they count - its
     * subscriptions and the invoices they make.
     */
    private const SUBSCRIPTIONS = ['subscriptions' => ['subscriptions.subscriptions.view']];

    /**
     * What Marketing's reports need (Doc 21 section 21.35 - Phase J1): View
     * Marketing Reports and View Marketing - and Sales' values besides, for
     * the one that is all amounts, or (Phase J4) View Feedback, for those on
     * feedback.
     */
    private const MARKETING = [
        'marketing'          => ['marketing.marketing.view'],
        'marketing_sales'    => ['marketing.marketing.view', 'sales.values.view'],
        'marketing_feedback' => ['marketing.marketing.view', 'marketing.feedback.view'],
    ];

    /**
     * What Loyalty's reports need (Doc 21 section 21.35 - Phase J3a): View
     * Loyalty Reports and View Loyalty. What sales came to shows in them only
     * with Sales' values.
     */
    private const LOYALTY = ['loyalty' => ['loyalty.loyalty.view']];

    /**
     * What the full Sales app's reports need (Doc 16 section 16.26): the app
     * on, and sales seen - and for two of them a permission more.
     */
    private const FULL_SALES = [
        'sales_full'       => null,
        'sales_costs'      => 'items.costs',
        'sales_lists'      => 'sales.price_lists.view',
        'sales_quotes'     => 'sales.quotations.view',
        'sales_orders'     => 'sales.orders.view',
        // Delivery Performance and the Returns Report show no values, so they need this alone.
        'sales_deliveries' => 'sales.deliveries.view',
        'sales_returns'    => 'sales.returns.view',
    ];

    /**
     * Each report: its name, category, class, filters, what it shows, and what
     * it needs - Sales, Purchases or Expenses records, Purchases' or Expenses'
     * (payables), any app's (contacts), tax too, the full Sales app
     * (FULL_SALES), or nothing.
     */
    private const REPORTS = [
        'sales-summary'        => ['Sales Summary', 'sales', SalesSummaryReport::class, ['period', 'group_by', 'location', 'currency', 'item', 'category'], 'Invoices less credit notes for a period - by day, week, month, customer, item, location or currency.', 'sales'],
        'sales-trend'          => ['Sales Trend', 'sales', SalesTrendReport::class, ['period', 'location'], 'Net sales over time, by day, week or month.', 'sales'],
        'top-items'            => ['Top-Selling Items', 'sales', TopItemsReport::class, ['period', 'location', 'category'], 'What sold most, less what was credited.', 'sales'],
        'top-customers'        => ['Top Customers', 'sales', TopCustomersReport::class, ['period', 'location'], 'Who bought most, what they paid, and what they still owe.', 'sales'],
        'outstanding-invoices' => ['Outstanding Invoices', 'sales', OutstandingInvoicesReport::class, ['as_of', 'location', 'contact', 'currency', 'payment_status'], 'Invoices still to be paid on a day, and how overdue they are.', 'sales'],
        'payments-received'    => ['Payments Received', 'sales', PaymentsReceivedReport::class, ['period', 'location', 'contact', 'currency', 'payment_account'], 'Customer payments and advances by date, less refunds, with tax withheld apart.', 'sales'],
        'credit-notes'         => ['Credit Note Details', 'sales', CreditNotesReport::class, ['period', 'location', 'contact'], 'Credit notes issued, and what became of their credit.', 'sales'],
        // The full Sales app's (Doc 16 Phase H2a): Sales Summary, each grouped one way (GROUPED).
        'sales-by-customer'    => ['Sales by Customer', 'sales', SalesSummaryReport::class, ['period', 'location', 'currency'], 'Invoices less credit notes for a period, before tax, by customer - biggest first.', 'sales_full'],
        'sales-by-item'        => ['Sales by Item', 'sales', SalesSummaryReport::class, ['period', 'location', 'currency'], 'Invoices less credit notes for a period, before tax, by item - biggest first.', 'sales_full'],
        'sales-by-category'    => ['Sales by Category', 'sales', SalesSummaryReport::class, ['period', 'location', 'currency'], "Invoices less credit notes for a period, before tax, by each item's category now.", 'sales_full'],
        'sales-by-brand'       => ['Sales by Brand', 'sales', SalesSummaryReport::class, ['period', 'location', 'currency'], "Invoices less credit notes for a period, before tax, by each item's brand now.", 'sales_full'],
        'sales-by-location'    => ['Sales by Location', 'sales', SalesSummaryReport::class, ['period', 'currency'], 'Invoices less credit notes for a period, before tax, by location.', 'sales_full'],
        'sales-by-salesperson' => ['Sales by Salesperson', 'sales', SalesSummaryReport::class, ['period', 'location', 'currency'], 'Invoices less credit notes for a period, before tax, by the salesperson each names.', 'sales_full'],
        'sales-by-team'        => ['Sales by Sales Team', 'sales', SalesSummaryReport::class, ['period', 'location', 'currency'], 'Invoices less credit notes for a period, before tax, by the sales team each names.', 'sales_full'],
        'sales-by-source'      => ['Sales by Source', 'sales', SalesSummaryReport::class, ['period', 'location', 'currency'], 'Invoices less credit notes for a period, before tax, by the app that made each.', 'sales_full'],
        // Phase H3a's, for those who see quotations.
        'quotation-performance' => ['Quotation Performance', 'sales', QuotationPerformanceReport::class, ['period', 'group_by', 'location', 'currency'], 'Quotations that went out in a period - accepted, converted, rejected, expired or still open - by month, customer, salesperson or team.', 'sales_quotes'],
        'quotation-conversion' => ['Quotation Conversion Rate', 'sales', QuotationConversionReport::class, ['period', 'group_by', 'location', 'currency'], 'The share of quotations won - accepted or converted - by number and by value.', 'sales_quotes'],
        'expired-quotations'   => ['Expired Quotations', 'sales', ExpiredQuotationsReport::class, ['as_of', 'location', 'contact', 'status'], 'Draft and sent quotations past their expiry date, to revise, convert or follow up.', 'sales_quotes'],
        // Phase H3b's: the orders' for those who see orders, Delivery Performance - no values - for those who see deliveries.
        'order-backlog'        => ['Sales Order Backlog', 'sales', OrderBacklogReport::class, ['group_by', 'location', 'currency', 'status'], 'Confirmed and held orders - their value, and what is left to deliver and to invoice - by month, customer, salesperson or team.', 'sales_orders'],
        'orders-to-deliver'    => ['Orders to Deliver', 'sales', OrdersToDeliverReport::class, ['location', 'contact', 'status'], 'Open orders with goods still to deliver, the earliest expected first, and how late each is.', 'sales_orders'],
        'orders-to-invoice'    => ['Orders to Invoice', 'sales', OrdersToInvoiceReport::class, ['location', 'contact', 'currency', 'status'], 'Open orders not invoiced in full, and what is left to invoice.', 'sales_orders'],
        'delivery-performance' => ['Delivery Performance', 'sales', DeliveryPerformanceReport::class, ['period', 'group_by', 'location'], 'Deliveries that arrived in a period, on time or late against the expected day - by month, customer or carrier.', 'sales_deliveries'],
        // Phase H3c's: the money for those who see sales, returns - no values - for those who see returns.
        'invoice-payments'     => ['Invoice and Payment Report', 'sales', InvoicePaymentsReport::class, ['period', 'location', 'contact', 'currency'], 'Invoices of a period and how each was settled - payments, advances, credit and tax withheld - and what is still owed.', 'sales_full'],
        'returns'              => ['Returns Report', 'sales', ReturnsReport::class, ['period', 'group_by', 'location'], 'Returns of a period - open, received or rejected - by month, item, customer, condition or resolution.', 'sales_returns'],
        'credit-refunds'       => ['Credit Notes and Refunds', 'sales', CreditRefundsReport::class, ['period', 'group_by', 'location', 'currency'], 'Credit notes of a period and what became of their credit: applied, refunded or still available.', 'sales_full'],
        // Phase H2b's: the margin for those who see costs, price list usage for those who see price lists.
        'discounts'            => ['Discount Report', 'sales', DiscountReport::class, ['period', 'location', 'contact', 'currency'], 'Invoices that gave a discount, on their lines or the whole, who sold them, and why one went past a limit.', 'sales_full'],
        'price-list-usage'     => ['Price List Usage', 'sales', PriceListUsageReport::class, ['period', 'location', 'currency'], 'The invoice lines each price list and rule priced, and their sales before tax.', 'sales_lists'],
        // Phase H3c's, as of today: where Doc 16 lists it.
        'credit-exposure'      => ['Customer Credit Exposure', 'sales', CreditExposureReport::class, [], "Each customer's exposure against their credit limit - what they owe, less the credit they hold.", 'sales_full'],
        'sales-margin'         => ['Estimated Sales Margin', 'sales', SalesMarginReport::class, ['period', 'location', 'category'], "Sales by item less each item's cost now - an estimate, not a Profit and Loss Statement.", 'sales_costs'],
        'purchase-summary'     => ['Purchase Summary', 'purchases', PurchaseSummaryReport::class, ['period', 'group_by', 'location', 'currency', 'item', 'category'], 'Recorded purchases for a period - by day, week, month, supplier, item, category, location or currency.', 'purchases'],
        'outstanding-purchases' => ['Outstanding Purchases', 'purchases', OutstandingPurchasesReport::class, ['as_of', 'location', 'contact', 'currency', 'payment_status'], 'Purchases still to be paid on a day, and how overdue they are.', 'purchases'],
        'payments-made'        => ['Payments Made', 'purchases', PaymentsMadeReport::class, ['period', 'location', 'contact', 'currency', 'payment_account'], 'Supplier and expense payments by date, with tax withheld apart.', 'payables'],
        'expense-summary'      => ['Expense Summary', 'expenses', ExpenseSummaryReport::class, ['period', 'location', 'contact', 'currency', 'expense_category'], 'Each recorded expense for a period, with the tax that can be claimed back apart.', 'expenses'],
        'expenses-by-category' => ['Expenses by Category', 'expenses', ExpensesByCategoryReport::class, ['period', 'group_by', 'location', 'currency', 'expense_category'], 'What was spent, paid and still owed - by expense category, payee, location, month or currency.', 'expenses'],
        'tax-summary'          => ['Tax Summary', 'taxes', TaxSummaryReport::class, ['period', 'location', 'tax_treatment'], 'Tax charged on invoices, reversed by credit notes and paid on purchases and expenses, by rate and treatment.', 'taxes'],
        'tax-details'          => ['Tax Details', 'taxes', TaxDetailsReport::class, ['period', 'location', 'tax_treatment', 'tax'], "Each invoice's, credit note's, purchase's and expense's tax, in its own currency and the base currency.", 'taxes'],
        'contact-statement'    => ['Contact Statement', 'contacts', ContactStatementReport::class, ['period', 'contact', 'side', 'currency'], "A customer's or supplier's documents and payments, with a running balance.", 'contacts'],
        'account-transactions' => ['Payment Account Transactions', 'accounts', AccountTransactionsReport::class, ['period', 'payment_account'], "An account's money in and out, with its running balance.", null],
        // CRM's (Doc 17 Phase H1): its leads, while the business uses them - the leads added in the period, none of them sales.
        'leads-by-source'         => ['Leads by Source', 'crm', LeadsByReport::class, ['period', 'location', 'sales_team', 'owner'], 'The leads added in a period by the source each came with, and what became of them.', 'crm_leads'],
        'leads-by-status'         => ['Leads by Status', 'crm', LeadsByReport::class, ['period', 'location', 'sales_team', 'owner', 'lead_source'], 'The leads added in a period by where each stands now.', 'crm_leads'],
        'leads-by-owner'          => ['Leads by Owner', 'crm', LeadsByReport::class, ['period', 'location', 'sales_team', 'lead_source'], 'The leads added in a period by whom each is given to, and what became of them.', 'crm_leads'],
        'lead-response-time'      => ['Lead Response Time', 'crm', LeadResponseReport::class, ['period', 'group_by', 'location', 'sales_team', 'owner', 'lead_source'], 'How soon the leads added in a period were first contacted, and how many in time.', 'crm_leads'],
        'lead-qualification-rate' => ['Lead Qualification Rate', 'crm', LeadRateReport::class, ['period', 'group_by', 'location', 'sales_team', 'owner', 'lead_source'], 'The share of the leads added in a period that were qualified.', 'crm_leads'],
        'lead-conversion-rate'    => ['Lead Conversion Rate', 'crm', LeadRateReport::class, ['period', 'group_by', 'location', 'sales_team', 'owner', 'lead_source'], 'The share of the leads added in a period that became opportunities.', 'crm_leads'],
        // Phase H2: its opportunities - estimates in the base currency, archived ones left out.
        'opportunities-by-stage'     => ['Opportunities by Stage', 'crm', OpportunitiesByStageReport::class, ['location', 'sales_team', 'owner', 'lead_source', 'pipeline'], 'The open opportunities at each stage now, their value, days at the stage and how many are stale.', 'crm_opportunities'],
        'pipeline-value'             => ['Pipeline Value', 'crm', ForecastReport::class, ['group_by', 'location', 'sales_team', 'owner', 'lead_source', 'pipeline', 'stage'], "The open opportunities' expected value now, by stage, closing month, owner or sales team.", 'crm_opportunities'],
        'weighted-forecast'          => ['Weighted Forecast', 'crm', ForecastReport::class, ['group_by', 'location', 'sales_team', 'owner', 'lead_source', 'pipeline', 'stage'], 'Expected value × probability of the open opportunities, by closing month, stage, owner or sales team.', 'crm_opportunities'],
        'stage-duration'             => ['Stage Duration', 'crm', StageDurationReport::class, ['period', 'location', 'sales_team', 'owner', 'lead_source', 'pipeline'], 'How long opportunities stayed at each stage, and how long those there now have been.', 'crm_opportunities'],
        'opportunities-closing-soon' => ['Opportunities Closing Soon', 'crm', OpportunityListReport::class, ['location', 'sales_team', 'owner', 'lead_source', 'pipeline', 'stage'], 'The open opportunities expected to close within the closing-soon period, the soonest first.', 'crm_opportunities'],
        'won-lost-opportunities'     => ['Won and Lost Opportunities', 'crm', ClosedOpportunitiesReport::class, ['period', 'location', 'sales_team', 'owner', 'lead_source', 'pipeline'], 'Each opportunity won or lost in a period, its value, and why a lost one was lost.', 'crm_opportunities'],
        'win-rate'                   => ['Win Rate', 'crm', WinRateReport::class, ['period', 'group_by', 'location', 'sales_team', 'owner', 'lead_source', 'pipeline'], 'The share of the opportunities closed in a period that were won, by number and by value.', 'crm_opportunities'],
        'lost-reasons'               => ['Lost Reasons', 'crm', LostReasonsReport::class, ['period', 'location', 'sales_team', 'owner', 'lead_source', 'pipeline'], 'Why the opportunities lost in a period were lost, and to whom.', 'crm_opportunities'],
        // Phase H3: people and activity.
        'sales-team-performance'     => ['Sales Team Performance', 'crm', PerformanceReport::class, ['period', 'location'], "Each sales team's leads, opportunities won and lost, value won, open pipeline and activities done.", 'crm_opportunities'],
        'salesperson-performance'    => ['Salesperson Performance', 'crm', PerformanceReport::class, ['period', 'location', 'sales_team'], "Each salesperson's leads, opportunities won and lost, value won, open pipeline and activities done.", 'crm_opportunities'],
        'activity-completion'        => ['Activity Completion', 'crm', ActivityCompletionReport::class, ['period', 'group_by', 'location', 'owner'], 'The activities due in a period: completed, on time, cancelled and still planned.', 'crm_activities'],
        'overdue-activities'         => ['Overdue Activities', 'crm', OverdueActivitiesReport::class, ['location', 'owner'], 'The planned activities past their due time now, the longest overdue first.', 'crm_activities'],
        'opportunities-without-follow-up' => ['Opportunities Without Follow-up', 'crm', OpportunityListReport::class, ['location', 'sales_team', 'owner', 'lead_source', 'pipeline', 'stage'], 'The open opportunities with no activity planned, the longest without activity first.', 'crm_opportunities'],
        // Doc 21 Phase D3a: what each Marketing campaign brought CRM - while CRM is on and Marketing is, or was.
        'campaign-opportunity-results' => ['Campaign-to-Opportunity Results', 'crm', CampaignOpportunityReport::class, ['period', 'location', 'sales_team', 'owner'], 'The leads and opportunities each Marketing campaign brought in a period, and what became of them.', 'crm_campaigns'],
        // Point of Sale's (Doc 18 Phase H1): its completed sales less their returns, at the registers of the user's locations.
        'pos-sales-summary'        => ['POS Sales Summary', 'pos', PosSalesByReport::class, ['period', 'group_by', 'location', 'register', 'cashier'], 'Completed POS sales less their returns for a period - by day, week, month, location, register, cashier, salesperson, hour, item, category or brand.', 'pos_sales'],
        'pos-sales-by-location'    => ['Sales by Location', 'pos', PosSalesByReport::class, ['period', 'cashier'], 'POS sales less returns for a period, before tax, by location.', 'pos_sales'],
        'pos-sales-by-register'    => ['Sales by Register', 'pos', PosSalesByReport::class, ['period', 'location', 'cashier'], 'POS sales less returns for a period, before tax, by register.', 'pos_sales'],
        'pos-sales-by-cashier'     => ['Sales by Cashier', 'pos', PosSalesByReport::class, ['period', 'location', 'register'], 'POS sales less returns for a period, before tax, by the cashier who made each.', 'pos_sales'],
        'pos-sales-by-salesperson' => ['Sales by Salesperson', 'pos', PosSalesByReport::class, ['period', 'location', 'register'], 'POS sales less returns for a period, before tax, by the salesperson each names.', 'pos_sales'],
        'pos-sales-by-item'        => ['Sales by Item', 'pos', PosSalesByReport::class, ['period', 'location', 'register', 'cashier'], 'The items POS sold for a period, less those returned - quantities and sales before tax.', 'pos_sales'],
        'pos-sales-by-category'    => ['Sales by Category', 'pos', PosSalesByReport::class, ['period', 'location', 'register', 'cashier'], "POS sales less returns for a period, before tax, by each item's category now.", 'pos_sales'],
        'pos-sales-by-brand'       => ['Sales by Brand', 'pos', PosSalesByReport::class, ['period', 'location', 'register', 'cashier'], "POS sales less returns for a period, before tax, by each item's brand now.", 'pos_sales'],
        'pos-sales-by-hour'        => ['Sales by Hour', 'pos', PosSalesByReport::class, ['period', 'location', 'register', 'cashier'], "POS sales less returns for a period, before tax, by the hour of the business's day.", 'pos_sales'],
        'pos-sales-by-day'         => ['Sales by Day', 'pos', PosSalesByReport::class, ['period', 'location', 'register', 'cashier'], 'POS sales less returns for each day of a period, before tax.', 'pos_sales'],
        'pos-payment-methods'      => ['Sales by Payment Method', 'pos', PosPaymentMethodsReport::class, ['period', 'location', 'register', 'cashier'], 'What each payment method took for POS sales in a period, and paid back for returns.', 'pos_sales'],
        'pos-average-order'        => ['Average Order Value', 'pos', PosAverageOrderReport::class, ['period', 'group_by', 'location', 'register', 'cashier'], 'What a POS sale comes to on average, and how many items it has - by day, week, month, location, register or cashier.', 'pos_sales'],
        // Phase H2's: discounts, taxes, returns, what was called off, and items - the margin for those who see costs.
        'pos-discounts'            => ['Discounts and Price Overrides', 'pos', PosDiscountsReport::class, ['period', 'location', 'register', 'cashier'], 'POS sales that gave a discount or had a price overridden, why, and who approved a discount beyond the limit.', 'pos_sales'],
        'pos-taxes'                => ['Taxes Collected', 'pos', PosTaxesReport::class, ['period', 'location', 'register', 'cashier'], 'The tax POS sales charged, less what their returns gave back, by rate.', 'pos_taxes'],
        'pos-returns'              => ['Returns and Refunds', 'pos', PosReturnsReport::class, ['period', 'location', 'register', 'cashier'], 'POS returns of a period, what each credited, and how it was paid back.', 'pos_returns'],
        'pos-voids'                => ['Void and Cancellation Report', 'pos', PosVoidsReport::class, ['period', 'location', 'register', 'cashier'], 'Held orders cancelled or expired, and payments and refunds declined - who called each off, and why.', 'pos_sales'],
        'pos-top-items'            => ['Top-Selling Items', 'pos', PosTopItemsReport::class, ['period', 'location', 'register', 'cashier', 'category'], 'What POS sold most, by quantity, less what came back.', 'pos_sales'],
        'pos-margin'               => ['Estimated POS Margin', 'pos', PosMarginReport::class, ['period', 'location', 'register', 'cashier', 'category'], "POS sales by item less each item's cost now - an estimate, not a Profit and Loss Statement.", 'pos_costs'],
        // Phase H3's: sessions and cash.
        'pos-sessions'             => ['Session Summary', 'pos', PosSessionsReport::class, ['period', 'location', 'register', 'cashier'], 'The sessions opened in a period - what each took, the cash it should have held, what was counted, and the difference.', 'pos_sessions'],
        'pos-cash-movements'       => ['Cash Movement Report', 'pos', PosCashMovementsReport::class, ['period', 'location', 'register', 'cashier'], 'Cash put into and taken out of the drawers in a period - each kind, where it went, why, and who approved it.', 'pos_cash'],
        'pos-cash-variances'       => ['Cash Variance Report', 'pos', PosCashVariancesReport::class, ['period', 'location', 'register', 'cashier'], 'Sessions closed over or short in a period, why, and who approved the difference.', 'pos_sessions'],
        // eCommerce's (Doc 19 Phase J3): its orders' issued invoices less their credit notes, at the user's locations - and its orders by where they stand.
        'ecommerce-sales-summary'       => ['eCommerce Sales Summary', 'ecommerce', EcommerceSalesByReport::class, ['period', 'group_by', 'location', 'storefront'], "Online orders' invoices less their refunds for a period - by day, week, month, storefront, location, country, customer, source, campaign, product, category or brand.", 'ecommerce_sales'],
        'ecommerce-orders-by-status'    => ['Orders by Status', 'ecommerce', EcommerceOrdersByStatusReport::class, ['period', 'group_by', 'location', 'storefront'], 'The online orders placed in a period by where each stands now - its order, payment or delivery status.', 'ecommerce_sales'],
        'ecommerce-sales-by-storefront' => ['Sales by Storefront', 'ecommerce', EcommerceSalesByReport::class, ['period', 'location'], 'Online sales less refunds for a period, before tax, by storefront.', 'ecommerce_sales'],
        'ecommerce-sales-by-product'    => ['Sales by Product', 'ecommerce', EcommerceSalesByReport::class, ['period', 'location', 'storefront'], 'The products sold online for a period, less those refunded - quantities and sales before tax.', 'ecommerce_sales'],
        'ecommerce-sales-by-category'   => ['Sales by Category', 'ecommerce', EcommerceSalesByReport::class, ['period', 'location', 'storefront'], "Online sales of products less refunds for a period, before tax, by each item's category now.", 'ecommerce_sales'],
        'ecommerce-sales-by-brand'      => ['Sales by Brand', 'ecommerce', EcommerceSalesByReport::class, ['period', 'location', 'storefront'], "Online sales of products less refunds for a period, before tax, by each item's brand now.", 'ecommerce_sales'],
        'ecommerce-sales-by-country'    => ['Sales by Country or Region', 'ecommerce', EcommerceSalesByReport::class, ['period', 'location', 'storefront'], 'Online sales less refunds for a period, before tax, by the country each order went to.', 'ecommerce_sales'],
        'ecommerce-sales-by-customer'   => ['Sales by Customer', 'ecommerce', EcommerceSalesByReport::class, ['period', 'location', 'storefront'], 'Online sales less refunds for a period, before tax, by customer - biggest first.', 'ecommerce_sales'],
        'ecommerce-sales-by-source'     => ['Sales by Source or Campaign', 'ecommerce', EcommerceSalesByReport::class, ['period', 'group_by', 'location', 'storefront'], "Online sales less refunds for a period, before tax, by the source or campaign each order's visit came from.", 'ecommerce_sales'],
        // Phase J4a's: payments - and the average order.
        'ecommerce-payment-methods'     => ['Payment Method Performance', 'ecommerce', EcommercePaymentMethodsReport::class, ['period', 'location', 'storefront'], 'The online orders placed in a period by the payment method chosen at checkout - how many were paid in full, what came in, and how often a payment failed.', 'ecommerce_sales'],
        'ecommerce-payment-failures'    => ['Payment Failures', 'ecommerce', EcommercePaymentFailuresReport::class, ['period', 'location', 'storefront'], "Each time an online order's payment was marked failed in a period - its method, what it owed, why, and where its payment stands now.", 'ecommerce_sales'],
        // Phase J4b's: delivery - in 19.41's order, before the average order - and promotions after it.
        'ecommerce-shipping-methods'    => ['Shipping Method Performance', 'ecommerce', EcommerceShippingMethodsReport::class, ['period', 'location', 'storefront'], 'The online orders placed in a period by their shipping method or pickup point - what delivery was charged, and how many arrived, in how many days.', 'ecommerce_sales'],
        'ecommerce-fulfilment'          => ['Fulfilment Performance', 'ecommerce', EcommerceFulfilmentReport::class, ['period', 'group_by', 'location', 'storefront'], 'Shipments and pickups sent in a period - how soon each went, how long it took to arrive, and whether on time - by month, week, day, location, carrier or delivery method.', 'ecommerce_sales'],
        'ecommerce-average-order'       => ['Average Order Value', 'ecommerce', EcommerceAverageOrderReport::class, ['period', 'group_by', 'location', 'storefront'], 'What an online order comes to on average, and how many items it has - by day, week, month, storefront or location.', 'ecommerce_sales'],
        'ecommerce-discounts'           => ['Discount and Promotion Usage', 'ecommerce', EcommerceDiscountsReport::class, ['period', 'location', 'storefront'], 'The discount codes and automatic discounts the online orders of a period took - how often, and what each gave.', 'ecommerce_sales'],
        // Phase J5a's: carts, returns and refunds.
        'ecommerce-abandoned-carts'     => ['Abandoned Cart Report', 'ecommerce', EcommerceAbandonedCartsReport::class, ['period', 'location', 'storefront'], 'Each cart abandoned in a period - its customer, what it held, its recovery e-mail, and whether it was placed since.', 'ecommerce_sales'],
        'ecommerce-cart-conversion'     => ['Cart Conversion Rate', 'ecommerce', EcommerceCartConversionReport::class, ['period', 'group_by', 'location', 'storefront'], 'The carts started in a period - how many reached checkout, were abandoned, placed or recovered - by month, week, day or storefront.', 'ecommerce_sales'],
        'ecommerce-returns-refunds'     => ['Return and Refund Report', 'ecommerce', EcommerceReturnsRefundsReport::class, ['period', 'group_by', 'location', 'storefront'], 'The returns asked for and the refunds made in a period - what was asked back, credited, paid back and kept - by month, week, day, storefront, why or what was asked for.', 'ecommerce_sales'],
        // Phase J5b's: digital delivery, reviews for those who moderate them, and the margin for those who see costs.
        'ecommerce-digital-delivery'    => ['Digital Product Delivery', 'ecommerce', EcommerceDigitalDeliveryReport::class, ['period', 'group_by', 'location', 'storefront'], 'The digital products and services on the online orders of a period - delivered, waiting or revoked, downloads, and days to deliver - by product, how each is delivered, or month.', 'ecommerce_sales'],
        'ecommerce-reviews'             => ['Product Review Summary', 'ecommerce', EcommerceReviewsReport::class, ['period', 'location', 'storefront'], 'The product reviews written in a period, by product - the average rating shown, and how many are shown, waiting, reported, rejected or archived.', 'ecommerce_reviews'],
        'ecommerce-margin'              => ['Estimated Online Sales Margin', 'ecommerce', EcommerceMarginReport::class, ['period', 'location', 'storefront'], "Online sales by product less each item's cost now - an estimate, not a Profit and Loss Statement.", 'ecommerce_costs'],
        // Doc 20 Phase J1: Subscriptions' recurring revenue (20.35).
        'subscription-mrr'                 => ['MRR Summary', 'subscriptions', SubscriptionMrrReport::class, ['group_by', 'location', 'plan'], 'The subscriptions billed now and their monthly and annual recurring revenue - by plan, customer, location, currency or billing interval.', 'subscriptions'],
        'subscription-mrr-movement'        => ['MRR Movement', 'subscriptions', SubscriptionMrrMovementReport::class, ['period', 'group_by', 'location', 'plan'], 'The MRR new subscriptions added and ended ones took in a period, and the net - by month, week or day.', 'subscriptions'],
        'subscription-revenue-summary'     => ['Subscription Revenue Summary', 'subscriptions', SubscriptionRevenueReport::class, ['period', 'group_by', 'location'], 'Recurring invoices less their credits for a period, before tax - by month, week, day, customer or location.', 'subscriptions'],
        'subscription-revenue-by-plan'     => ['Revenue by Plan', 'subscriptions', SubscriptionRevenueByPlanReport::class, ['period', 'location'], 'Recurring revenue for a period by the plan each charge was billed on - recurring, one-time, part periods and changes - less credits.', 'subscriptions'],
        'subscription-revenue-by-customer' => ['Revenue by Customer', 'subscriptions', SubscriptionRevenueReport::class, ['period', 'location'], 'Recurring invoices less their credits for a period, before tax, by customer.', 'subscriptions'],
        'subscription-billing-forecast'    => ['Billing Forecast', 'subscriptions', SubscriptionForecastReport::class, ['period', 'group_by', 'location', 'plan'], 'What the subscriptions billed now are still to invoice, from today to the end of a period, at their charges now - by month, week, plan or customer.', 'subscriptions'],
        // Doc 20 Phase J2a: Subscriptions' standing, new and cancelled ones.
        'subscription-status'              => ['Subscriptions by Status', 'subscriptions', SubscriptionStatusReport::class, ['location', 'plan'], 'Every subscription as it stands today - Draft to Cancelled, Past Due and Suspended among them - how many, their share and their MRR.', 'subscriptions'],
        'subscription-new'                 => ['New Subscriptions', 'subscriptions', SubscriptionActivationsReport::class, ['period', 'group_by', 'location', 'plan'], 'The subscriptions made active in a period and the MRR they added - by source, month, week, day, plan or location.', 'subscriptions'],
        'subscription-cancellations'       => ['Cancelled Subscriptions', 'subscriptions', SubscriptionCancellationsReport::class, ['period', 'location', 'plan'], 'Each subscription cancelled in a period - who asked and when, why, how long it was active, its credit note and the MRR it took.', 'subscriptions'],
        'subscription-cancellation-reasons' => ['Cancellation Reasons', 'subscriptions', SubscriptionCancellationReasonsReport::class, ['period', 'location', 'plan'], 'The subscriptions cancelled in a period by their reason - how many, who asked, and the MRR lost.', 'subscriptions'],
        // Doc 20 Phase J2b: churn, trials, plan changes and renewals.
        'subscription-churn'                => ['Churn Rate', 'subscriptions', SubscriptionChurnReport::class, ['period', 'group_by', 'location', 'plan'], 'Each month\'s or week\'s subscriptions active at its start, made active and ended, and the share that ended - by count and by MRR.', 'subscriptions'],
        'subscription-trials'               => ['Trial Conversion', 'subscriptions', SubscriptionTrialsReport::class, ['period', 'group_by', 'location', 'plan'], 'The trials begun in a period and how they went - converted, not converted or still in trial - with the conversion rate and the days it took, by month, week or plan.', 'subscriptions'],
        'subscription-plan-changes'         => ['Plan Changes', 'subscriptions', SubscriptionPlanChangesReport::class, ['period', 'location', 'plan'], 'The plan changes that took effect in a period, by the plans changed from and to - upgrades, downgrades and the MRR they moved.', 'subscriptions'],
        'subscription-renewals'             => ['Upcoming Renewals', 'subscriptions', SubscriptionRenewalsReport::class, ['period', 'location', 'plan'], 'The terms ending from today to the end of a period - renewing by themselves, waiting for confirmation, or ending - and their MRR.', 'subscriptions'],
        // Doc 20 Phase J3a: invoicing, and what is owed.
        'subscription-invoices'             => ['Recurring Invoices', 'subscriptions', SubscriptionInvoicesReport::class, ['period', 'location', 'plan'], 'Every invoice Subscriptions made in a period - a draft to review, issued, e-mailed or void - the billing periods it bills, its total and what is left to pay.', 'subscriptions'],
        'subscription-invoicing-issues'     => ['Missed and Failed Invoicing', 'subscriptions', SubscriptionInvoicingIssuesReport::class, ['period', 'location', 'plan'], 'The billing periods of a period invoiced after their day - missed and caught up - or failed, with the tries and why.', 'subscriptions'],
        'subscription-unpaid'               => ['Unpaid Subscription Invoices', 'subscriptions', SubscriptionUnpaidReport::class, ['group_by', 'location', 'plan'], "Subscriptions' invoices with something left to pay today, by how long overdue, by customer or subscription.", 'subscriptions'],
        'subscription-past-due'             => ['Past Due Subscriptions', 'subscriptions', SubscriptionPastDueReport::class, ['location', 'plan'], 'The subscriptions Past Due or suspended today - since when, the invoices and amount overdue, the reminders sent and the MRR at risk.', 'subscriptions'],
        // Doc 20 Phase J3b: payments, credits, pauses and usage.
        'subscription-payment-failures'     => ['Payment Failures', 'subscriptions', SubscriptionPaymentFailuresReport::class, ['period', 'location', 'plan'], "The payments for subscriptions' invoices that failed in a period - reversed as failed, or reported and not received - why, and whether the invoice has been paid since.", 'subscriptions'],
        'subscription-credits'              => ['Credits and Refunds', 'subscriptions', SubscriptionCreditsReport::class, ['period', 'group_by', 'location', 'plan'], "The credit notes of Subscriptions' invoices - for cancellations, pauses and changes, or made in Sales - and what became of them: applied, refunded or left as credit.", 'subscriptions'],
        'subscription-pauses'               => ['Paused Subscriptions', 'subscriptions', SubscriptionPausesReport::class, ['period', 'location', 'plan'], 'The pauses begun in a period and those in force today - for how long, billing and access meanwhile, why, and the MRR paused.', 'subscriptions'],
        'subscription-usage'                => ['Usage Summary', 'subscriptions', SubscriptionUsageReport::class, ['period', 'group_by', 'location', 'plan'], 'The usage recorded in a period by metric, customer or subscription - pending, approved, invoiced, rejected and reversed - and the usage charged.', 'subscriptions'],
        // Doc 21 Phase J1: Marketing's campaigns and journeys (21.35) - what they sent, what was done with it, and what it brought.
        'marketing-campaign-summary'    => ['Campaign Summary', 'marketing', CampaignSummaryReport::class, ['period', 'location', 'campaign'], 'The campaigns and journeys whose e-mails went in a period - whom to, how many, the share opened and clicked, and the purchases they led to.', 'marketing'],
        'marketing-campaign-delivery'   => ['Campaign Delivery', 'marketing', CampaignDeliveryReport::class, ['period', 'group_by', 'location', 'campaign'], 'What became of the campaign e-mails of a period - sent, failed, skipped, cancelled or queued - by campaign, day, week or month, or by why they did not go.', 'marketing'],
        'marketing-email-engagement'    => ['Email Engagement', 'marketing', EmailEngagementReport::class, ['period', 'group_by', 'location', 'campaign'], 'How many of the e-mails that went in a period were opened, clicked, led to your store or ended in an unsubscribe - by campaign, day, week or month.', 'marketing'],
        'marketing-link-clicks'         => ['Link Clicks', 'marketing', LinkClicksReport::class, ['period', 'location', 'campaign'], 'The links of campaign e-mails clicked in a period - how many times, in how many e-mails, and in which campaign.', 'marketing'],
        'marketing-campaign-conversion' => ['Campaign Conversion', 'marketing', CampaignConversionReport::class, ['period', 'group_by', 'location', 'campaign'], 'How the e-mails that went in a period have turned into orders, sales and new customers - by campaign, day, week or month.', 'marketing'],
        'marketing-attributed-sales'    => ['Attributed Sales', 'marketing', AttributedSalesReport::class, ['period', 'group_by', 'location', 'campaign'], 'The orders and sales of a period that campaign e-mails brought, before tax and less credit notes - by campaign, day, week, month or location.', 'marketing_sales'],
        // Doc 21 Phase J2: its contacts, and what reaching them costs.
        'marketing-unsubscribes'        => ['Unsubscribe Report', 'marketing', UnsubscribeReport::class, ['period', 'group_by', 'campaign'], 'The addresses unsubscribed in a period - by the campaign or journey they came through, by how, day, week or month - and how many have been allowed again since.', 'marketing'],
        'marketing-bounces-complaints'  => ['Bounce and Complaint Report', 'marketing', BounceComplaintReport::class, ['period', 'group_by'], 'The e-mails the mail service refused in a period, and the addresses put on the suppression list as a hard bounce, invalid or a complaint - by reason, channel, day, week or month.', 'marketing'],
        'marketing-audience-growth'     => ['Audience Growth', 'marketing', AudienceGrowthReport::class, ['period', 'group_by'], 'How many contacts you may send marketing to: who joined and left in a period, by month, week or day, or by how they agreed.', 'marketing'],
        'marketing-contact-status'      => ['Marketing Contact Status', 'marketing', ContactStatusReport::class, [], 'How your active contacts stand on each channel today: subscribed, waiting to confirm it, unsubscribed, suppressed, invalid or not set.', 'marketing'],
        'marketing-communication-cost'  => ['Communication Cost', 'marketing', CommunicationCostReport::class, ['period', 'group_by', 'location', 'campaign'], 'The campaign e-mails a period took, by month or campaign, against your plan\'s number a month - and what a provider charged for them.', 'marketing'],
        // Phase J4: the feedback customers gave, and its scores.
        'marketing-feedback-summary'      => ['Feedback Summary', 'marketing', FeedbackSummaryReport::class, ['period', 'group_by', 'location'], 'The feedback given in a period - how many answers, whether they were good or bad, their average rating, Satisfaction Score and Net Promoter Score - by what it is about, template, location, day, week or month.', 'marketing_feedback'],
        'marketing-net-promoter-score'    => ['Net Promoter Score', 'marketing', NetPromoterScoreReport::class, ['period', 'group_by', 'location'], 'How likely customers said they are to recommend you, from 0 to 10: your Promoters, Passives and Detractors, and the score they come to - by month, week, day, what the feedback is about, template, location or answer.', 'marketing_feedback'],
        'marketing-customer-satisfaction' => ['Customer Satisfaction Score', 'marketing', CustomerSatisfactionReport::class, ['period', 'group_by', 'location'], 'How satisfied customers said they were, and the share who were satisfied - by month, week, day, what the feedback is about, template, location or answer.', 'marketing_feedback'],
        // Doc 21 Phase J3a: Loyalty's members and points (21.35).
        'loyalty-membership'         => ['Loyalty Membership', 'loyalty', LoyaltyMembershipReport::class, ['period', 'group_by', 'location', 'programme'], 'Who joined your loyalty programmes in a period and whose membership was closed - by programme or tier with the members of each today, or by day, week or month.', 'loyalty'],
        'loyalty-points-earned'      => ['Points Earned', 'loyalty', PointsEarnedReport::class, ['period', 'group_by', 'location', 'programme'], 'The points members earned in a period, and those taken back - by how: on sales, for joining, birthdays or a referral, or added by your team - or by programme, day, week or month.', 'loyalty'],
        'loyalty-points-redeemed'    => ['Points Redeemed', 'loyalty', PointsRedeemedReport::class, ['period', 'group_by', 'location', 'programme'], 'The points members spent in a period, on sales and for rewards, those given back, and what they took off sales - by what they were spent on, programme, day, week or month.', 'loyalty'],
        'loyalty-points-expired'     => ['Points Expired', 'loyalty', PointsExpiredReport::class, ['period', 'group_by', 'location', 'programme'], 'The points lost unspent in a period, past their day or as a membership was closed - by month, week, day or programme - and those about to expire.', 'loyalty'],
        'loyalty-outstanding-points' => ['Outstanding Loyalty Points', 'loyalty', OutstandingPointsReport::class, ['group_by', 'location', 'programme'], 'The points members hold today and what they would take off sales - by programme, by tier or by when they expire.', 'loyalty'],
        'loyalty-tier-performance'   => ['Loyalty Tier Performance', 'loyalty', TierPerformanceReport::class, ['period', 'location', 'programme'], "Each tier's members today, what they bought in a period, the points they earned and redeemed, and who moved into it and out of it.", 'loyalty'],
        // Phase J3b: what it gives customers - coupons, rewards, gift cards and referrals.
        'loyalty-coupon-usage'         => ['Coupon Usage', 'loyalty', CouponUsageReport::class, ['period', 'group_by', 'location'], 'The sales of a period that took a coupon, what the coupons took off and what the sales came to - by coupon, by where the sale was made, or by day, week or month.', 'loyalty'],
        'loyalty-reward-redemption'    => ['Reward Redemption', 'loyalty', RewardRedemptionReport::class, ['period', 'group_by', 'location', 'programme'], 'The rewards members redeemed in a period, the points they took, and whether their codes were used - by reward, programme, day, week or month.', 'loyalty'],
        'loyalty-gift-card-balances'   => ['Gift Card Balances', 'loyalty', GiftCardBalancesReport::class, ['as_of', 'group_by'], 'What is left on your gift cards on a day - by status, with what they were issued for and what was spent, card by card, or by when they expire.', 'loyalty'],
        'loyalty-referral-performance' => ['Referral Performance', 'loyalty', ReferralPerformanceReport::class, ['period', 'group_by', 'location'], 'The new customers referred in a period, where their referrals stand, what they bought and what was given for them - by referral programme, referrer, where they bought, or day, week or month.', 'loyalty'],
    ];

    /**
     * What seeing a part of a report takes besides Reports' View (Doc 12
     * sections 14 and 21): its records' View and their app's values. A report
     * that draws on several apps needs every part it has records for, so none
     * shows half.
     */
    private const PARTS = [
        'sales'             => ['sales.invoices.view', 'sales.values.view'],
        'purchases'         => ['purchases.purchases.view', 'purchases.values.view'],
        'expenses'          => ['expenses.expenses.view', 'expenses.values.view'],
        'supplier_payments' => ['purchases.payments.view', 'purchases.values.view'],
        'expense_payments'  => ['expenses.payments.view', 'expenses.values.view'],
    ];

    public function __construct(
        protected SalesReportRepository $salesReportRepository,
        protected PurchaseReportRepository $purchaseReportRepository,
        protected ExpenseReportRepository $expenseReportRepository,
        protected WorkspaceAccess $access,
        protected CrmSettingRepository $crmSettings,
    ) {}

    /**
     * @return list<array{key: string, name: string, category: string, description: string, filters: list<string>, link: ?string}>
     *         the reports the business can open
     */
    public function available(Workspace $workspace): array
    {
        $apps      = WorkspaceApps::for($workspace);
        $sales     = $apps->hasHistory('sales');
        $purchases = $apps->hasHistory('purchases');
        $expenses  = $apps->hasHistory('expenses');
        $has       = [
            'sales'     => $sales,
            'purchases' => $purchases,
            'expenses'  => $expenses,
            'payables'  => $purchases || $expenses,
            'contacts'  => $sales || $purchases || $expenses,
            'taxes'     => ($sales || $purchases || $expenses) && ($workspace->usesTaxes()
                || ($sales && $this->salesReportRepository->hasTaxHistory($workspace))
                || ($purchases && $this->purchaseReportRepository->hasTaxHistory($workspace))
                || ($expenses && $this->expenseReportRepository->hasTaxHistory($workspace))),
            // The full Sales app's own (Doc 16 section 16.26): while it is on.
            ...array_fill_keys(array_keys(self::FULL_SALES), $apps->has('sales', Edition::Full)),
            // CRM's (Doc 17 section 17.29): while it is on - the leads' while the business uses them.
            'crm_leads'         => $apps->has('crm') && $this->crmSettings->forWorkspace($workspace)->usesLeads(),
            'crm_opportunities' => $apps->has('crm'),
            'crm_activities'    => $apps->has('crm'),
            // Doc 21 Phase D3a: Campaign-to-Opportunity Results, while Marketing is on or was.
            'crm_campaigns'     => $apps->has('crm') && $apps->hasHistory('marketing'),
            // POS's (Doc 18 section 18.36): while the business has its records.
            ...array_fill_keys(array_keys(self::POS), $apps->hasHistory('pos')),
            // Taxes Collected while taxes are on, or sales kept tax (Phase H2).
            'pos_taxes'         => $apps->hasHistory('pos') && ($workspace->usesTaxes() || $this->salesReportRepository->hasTaxHistory($workspace)),
            // eCommerce's (Doc 19 section 19.41): while the business has its records.
            ...array_fill_keys(array_keys(self::ECOMMERCE), $apps->hasHistory('ecommerce')),
            // Subscriptions' (Doc 20 section 20.35): while the business has its records.
            ...array_fill_keys(array_keys(self::SUBSCRIPTIONS), $apps->hasHistory('subscriptions')),
            // Marketing's (Doc 21 section 21.35): while the business has its records.
            ...array_fill_keys(array_keys(self::MARKETING), $apps->hasHistory('marketing')),
            // Loyalty's (Doc 21 section 21.35 - Phase J3a): while the business has its records.
            ...array_fill_keys(array_keys(self::LOYALTY), $apps->hasHistory('loyalty')),
        ];
        $entries = [];

        foreach (self::REPORTS as $key => [$name, $category, , $filters, $description, $needs]) {
            if ((! $needs || $has[$needs]) && $this->opens($needs ?? 'accounts', $sales, $purchases, $expenses)) {
                $entries[] = ['key' => $key, 'name' => $name, 'category' => self::CATEGORIES[$category], 'description' => $description, 'filters' => $filters, 'link' => null];
            }
        }

        return $entries;
    }

    /**
     * The reports app $family brings to the Reports page (Doc 13 section 6):
     * its own, and - shared - those it draws on with the other apps.
     *
     * @return list<array{name: string, shared: bool, edition: ?string}>
     */
    public static function namesFor(string $family): array
    {
        return array_values(self::broughtBy($family));
    }

    /** @return array<string, array{name: string, shared: bool, edition: ?string}> namesFor()'s, by the report's key */
    private static function broughtBy(string $family): array
    {
        $shared = match ($family) {
            'sales'                 => ['contacts', 'taxes'],
            'purchases', 'expenses' => ['payables', 'contacts', 'taxes'],
            default                 => [],
        };

        $reports = [];

        foreach (self::REPORTS as $key => [$name, , , , , $needs]) {
            // The full Sales app's own count as Sales', marked as the full edition's (Doc 16 Phase H2a); CRM's as CRM's (Doc 17 Phase H1), POS's as POS's (Doc 18 Phase H1),
            // eCommerce's as eCommerce's (Doc 19 Phase J3), Marketing's as Marketing's and Loyalty's as Loyalty's (Doc 21 Phases J1 and J3a).
            $edition = array_key_exists($needs ?? '', self::FULL_SALES) ? 'full' : null;
            $needs   = match (true) {
                $edition !== null                             => 'sales',
                array_key_exists($needs ?? '', self::CRM)       => 'crm',
                array_key_exists($needs ?? '', self::POS)       => 'pos',
                array_key_exists($needs ?? '', self::ECOMMERCE) => 'ecommerce',
                array_key_exists($needs ?? '', self::SUBSCRIPTIONS) => 'subscriptions',
                array_key_exists($needs ?? '', self::MARKETING) => 'marketing',
                array_key_exists($needs ?? '', self::LOYALTY)   => 'loyalty',
                default                                       => $needs,
            };

            if ($needs === $family || in_array($needs, $shared, true)) {
                $reports[$key] = ['name' => $name, 'shared' => $needs !== $family, 'edition' => $edition];
            }
        }

        return $reports;
    }

    /**
     * How many reports a plan with $apps - its editions - has: each of
     * theirs once, by its key, as two apps may each have one by the same name,
     * and those every business has (Doc 13 section 2). As available() lists
     * them with those apps on and taxes used.
     *
     * @param  iterable<Application>  $apps
     */
    public static function countWith(iterable $apps): int
    {
        $families  = collect($apps)->groupBy('family_key');
        $everyones = count(array_filter(self::REPORTS, fn (array $report) => $report[5] === null));
        // The full Sales app's need that edition; a campaign's opportunities, Marketing too.
        $lacks     = fn (string $key, array $report, Collection $editions) => ($report['edition'] === 'full' && ! $editions->contains(fn (Application $app) => $app->edition === Edition::Full))
            || (self::REPORTS[$key][5] === 'crm_campaigns' && ! $families->has('marketing'));

        return $everyones + $families
            ->flatMap(fn (Collection $editions, string $family) => collect(self::broughtBy($family))->reject(fn (array $report, string $key) => $lacks($key, $report, $editions))->keys())
            ->unique()
            ->count();
    }

    /**
     * The reports that leave the Reports page as $app is turned off (Doc 13
     * section 8): CRM's, and the full Sales app's own - which go as it moves
     * back to Lite too - as available() has them only while those are on. The
     * other apps' stay, with their records (Doc 21 section 21.37 - Phase J5a).
     *
     * @return list<string> their names
     */
    public static function leavingWith(Application $app): array
    {
        $needs = array_keys(match (true) {
            $app->family_key === 'crm'                                       => self::CRM,
            $app->family_key === 'sales' && $app->edition === Edition::Full => self::FULL_SALES,
            default                                                          => [],
        });

        return array_values(array_map(fn (array $report) => $report[0], array_filter(self::REPORTS, fn (array $report) => in_array($report[5], $needs, true))));
    }

    /** @return array{key: string, name: string, class: class-string<Report>, filters: list<string>} a report the business can open, by its key or one it had before - 404 otherwise */
    public function find(Workspace $workspace, string $key): array
    {
        $key   = self::ALIASES[$key] ?? $key;
        $entry = collect($this->available($workspace))->firstWhere('key', $key);

        abort_unless($entry && ! $entry['link'], 404, 'There is no such report, or its app is not on.');

        return [...$entry, 'class' => self::REPORTS[$key][2]];
    }

    /**
     * Whether the signed-in user may take report $key's data away as CSV or
     * Excel, besides Reports' Export: eCommerce's only with Export eCommerce
     * Data (Doc 19 section 19.42 - Phase J3), Subscriptions' only with Export
     * Subscription Data (Doc 20 Phase J1), Marketing's only with Export
     * Marketing Data (Doc 21 section 21.36 - Phase J1), Loyalty's only with
     * Export Loyalty Data (Phase J3a). Its PDF is printing it.
     */
    public function exportable(string $key): bool
    {
        return match (self::REPORTS[self::ALIASES[$key] ?? $key][1] ?? null) {
            'ecommerce'     => $this->access->can('ecommerce.reports.export'),
            'subscriptions' => $this->access->can('subscriptions.reports.export'),
            'marketing'     => $this->access->can('marketing.reports.export'),
            'loyalty'       => $this->access->can('loyalty.reports.export'),
            default         => true,
        };
    }

    /**
     * Whether the signed-in user may see a statement's $side whole (PARTS): a
     * customer's sales, a supplier's purchases and expenses - those the
     * business has records of.
     */
    public function showsSide(Workspace $workspace, string $side): bool
    {
        $apps = WorkspaceApps::for($workspace);

        return $side === 'customer'
            ? $this->sees(['sales' => true])
            : $this->sees(['purchases' => $apps->hasHistory('purchases'), 'expenses' => $apps->hasHistory('expenses')]);
    }

    /** Whether the signed-in user may open a report that shows $needs, the business having the apps' records it says (PARTS). */
    private function opens(string $needs, bool $sales, bool $purchases, bool $expenses): bool
    {
        return match ($needs) {
            'sales', 'purchases', 'expenses' => $this->sees([$needs => true]),
            'sales_full', 'sales_costs', 'sales_lists', 'sales_quotes', 'sales_orders' => $this->sees(['sales' => true]) && (self::FULL_SALES[$needs] === null || $this->access->can(self::FULL_SALES[$needs])),
            'sales_deliveries', 'sales_returns' => $this->access->can(self::FULL_SALES[$needs]),
            'crm_leads', 'crm_opportunities', 'crm_activities', 'crm_campaigns' => $this->access->can('crm.reports.view') && $this->access->can(self::CRM[$needs]),
            'pos_sales', 'pos_returns', 'pos_taxes', 'pos_costs', 'pos_sessions', 'pos_cash' => $this->access->can('pos.reports.view') && collect(self::POS[$needs])->every(fn (string $permission) => $this->access->can($permission)),
            'ecommerce_sales', 'ecommerce_costs', 'ecommerce_reviews' => $this->access->can('ecommerce.reports.view') && collect(self::ECOMMERCE[$needs])->every(fn (string $permission) => $this->access->can($permission)),
            'subscriptions' => $this->access->can('subscriptions.reports.view') && collect(self::SUBSCRIPTIONS[$needs])->every(fn (string $permission) => $this->access->can($permission)),
            'marketing', 'marketing_sales', 'marketing_feedback' => $this->access->can('marketing.reports.view') && collect(self::MARKETING[$needs])->every(fn (string $permission) => $this->access->can($permission)),
            'loyalty'    => $this->access->can('loyalty.reports.view') && collect(self::LOYALTY[$needs])->every(fn (string $permission) => $this->access->can($permission)),
            'payables'   => $this->sees(['supplier_payments' => $purchases, 'expense_payments' => $expenses]),
            'taxes'      => $this->access->can('taxes.view') && $this->sees(['sales' => $sales, 'purchases' => $purchases, 'expenses' => $expenses]),
            // A statement for either side: a customer's, or a supplier's.
            'contacts'   => $this->access->can('contacts.view')
                && ($sales && $this->sees(['sales' => true]) || ($purchases || $expenses) && $this->sees(['purchases' => $purchases, 'expenses' => $expenses])),
            default      => $this->access->can('payment_accounts.view') && $this->access->can('payment_accounts.balances'),
        };
    }

    /** @param  array<string, bool>  $parts  each part, and whether it counts */
    private function sees(array $parts): bool
    {
        return collect($parts)->filter()->keys()->every(fn (string $part) => collect(self::PARTS[$part])->every(fn (string $permission) => $this->access->can($permission)));
    }
}
