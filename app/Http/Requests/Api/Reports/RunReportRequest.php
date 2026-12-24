<?php

namespace App\Http\Requests\Api\Reports;

use App\Enums\TaxTreatment;
use App\Services\Reports\Crm\ActivityReport;
use App\Services\Reports\Crm\LeadReport;
use App\Services\Reports\Crm\OpportunityReport;
use App\Services\Reports\Ecommerce\EcommerceAverageOrderReport;
use App\Services\Reports\Ecommerce\EcommerceCartConversionReport;
use App\Services\Reports\Ecommerce\EcommerceDigitalDeliveryReport;
use App\Services\Reports\Ecommerce\EcommerceFulfilmentReport;
use App\Services\Reports\Ecommerce\EcommerceReturnsRefundsReport;
use App\Services\Reports\Ecommerce\EcommerceOrdersByStatusReport;
use App\Services\Reports\Ecommerce\EcommerceSalesByReport;
use App\Services\Reports\Expenses\ExpensesByCategoryReport;
use App\Services\Reports\Loyalty\CouponUsageReport;
use App\Services\Reports\Loyalty\GiftCardBalancesReport;
use App\Services\Reports\Loyalty\LoyaltyMembershipReport;
use App\Services\Reports\Loyalty\OutstandingPointsReport;
use App\Services\Reports\Loyalty\PointsEarnedReport;
use App\Services\Reports\Loyalty\PointsExpiredReport;
use App\Services\Reports\Loyalty\PointsRedeemedReport;
use App\Services\Reports\Loyalty\ReferralPerformanceReport;
use App\Services\Reports\Loyalty\RewardRedemptionReport;
use App\Services\Reports\Marketing\AttributedSalesReport;
use App\Services\Reports\Marketing\AudienceGrowthReport;
use App\Services\Reports\Marketing\BounceComplaintReport;
use App\Services\Reports\Marketing\CampaignConversionReport;
use App\Services\Reports\Marketing\CampaignDeliveryReport;
use App\Services\Reports\Marketing\CommunicationCostReport;
use App\Services\Reports\Marketing\CustomerSatisfactionReport;
use App\Services\Reports\Marketing\EmailEngagementReport;
use App\Services\Reports\Marketing\FeedbackSummaryReport;
use App\Services\Reports\Marketing\NetPromoterScoreReport;
use App\Services\Reports\Marketing\UnsubscribeReport;
use App\Services\Reports\Pos\PosAverageOrderReport;
use App\Services\Reports\Pos\PosSalesByReport;
use App\Services\Reports\Purchases\PurchaseSummaryReport;
use App\Services\Reports\ReportCatalog;
use App\Services\Reports\ReportPeriod;
use App\Services\Reports\Sales\DeliveryPerformanceReport;
use App\Services\Reports\Sales\OrderBacklogReport;
use App\Services\Reports\Sales\OutstandingInvoicesReport;
use App\Services\Reports\Sales\QuotationReport;
use App\Services\Reports\Sales\ReturnsReport;
use App\Services\Reports\Sales\SalesSummaryReport;
use App\Services\Reports\Subscriptions\SubscriptionActivationsReport;
use App\Services\Reports\Subscriptions\SubscriptionChurnReport;
use App\Services\Reports\Subscriptions\SubscriptionCreditsReport;
use App\Services\Reports\Subscriptions\SubscriptionForecastReport;
use App\Services\Reports\Subscriptions\SubscriptionMrrMovementReport;
use App\Services\Reports\Subscriptions\SubscriptionMrrReport;
use App\Services\Reports\Subscriptions\SubscriptionRevenueReport;
use App\Services\Reports\Subscriptions\SubscriptionTrialsReport;
use App\Services\Reports\Subscriptions\SubscriptionUnpaidReport;
use App\Services\Reports\Subscriptions\SubscriptionUsageReport;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RunReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * A report's filters (Doc 07 section 3), each used where the report takes
     * it: a range by name - This Month unless told - or two dates, an as-of
     * day, a grouping, a location, contact, currency, item, item category,
     * expense category, document status, payment status, payment account and
     * tax treatment - the one rate a Tax Summary row opens Tax Details for, and the side a
     * Contact Statement shows: customer or supplier - and (Doc 17 Phase H)
     * for CRM's reports a sales team, an owner, a lead source, a pipeline and
     * a stage - and (Doc 18 Phase H1) for POS's a register and a cashier - and
     * (Doc 19 Phase J3) for eCommerce's a storefront - and (Doc 20 Phase J1)
     * for Subscriptions' a plan - and (Doc 21 Phase J1) for Marketing's a
     * campaign or a journey, and (Phase J3a) for Loyalty's a programme.
     */
    public function rules(): array
    {
        return [
            'range'               => ['nullable', Rule::in(ReportPeriod::RANGES)],
            'date_from'           => ['nullable', 'required_with:date_to', 'date_format:Y-m-d'],
            'date_to'             => ['nullable', 'required_with:date_from', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'as_of'               => ['nullable', 'date_format:Y-m-d'],
            'group_by'            => ['nullable', Rule::in(array_keys([
                ...SalesSummaryReport::GROUPS, ...PurchaseSummaryReport::GROUPS, ...ExpensesByCategoryReport::GROUPS, ...QuotationReport::GROUPS, ...OrderBacklogReport::GROUPS,
                ...DeliveryPerformanceReport::GROUPS, ...ReturnsReport::GROUPS, ...LeadReport::GROUPS, ...OpportunityReport::GROUPS, ...ActivityReport::GROUPS,
                ...PosSalesByReport::GROUPS, ...PosAverageOrderReport::GROUPS, ...EcommerceSalesByReport::GROUPS, ...EcommerceOrdersByStatusReport::GROUPS, ...EcommerceAverageOrderReport::GROUPS,
                ...EcommerceFulfilmentReport::GROUPS, ...EcommerceCartConversionReport::GROUPS, ...EcommerceReturnsRefundsReport::GROUPS, ...EcommerceDigitalDeliveryReport::GROUPS,
                ...SubscriptionMrrReport::GROUPS, ...SubscriptionMrrMovementReport::GROUPS, ...SubscriptionRevenueReport::GROUPS, ...SubscriptionForecastReport::GROUPS,
                ...SubscriptionActivationsReport::GROUPS, ...SubscriptionChurnReport::GROUPS, ...SubscriptionTrialsReport::GROUPS, ...SubscriptionUnpaidReport::GROUPS, ...SubscriptionCreditsReport::GROUPS, ...SubscriptionUsageReport::GROUPS,
                ...CampaignDeliveryReport::GROUPS, ...EmailEngagementReport::GROUPS, ...CampaignConversionReport::GROUPS, ...AttributedSalesReport::GROUPS,
                ...UnsubscribeReport::GROUPS, ...BounceComplaintReport::GROUPS, ...AudienceGrowthReport::GROUPS, ...CommunicationCostReport::GROUPS,
                ...FeedbackSummaryReport::GROUPS, ...NetPromoterScoreReport::GROUPS, ...CustomerSatisfactionReport::GROUPS,
                ...LoyaltyMembershipReport::GROUPS, ...PointsEarnedReport::GROUPS, ...PointsRedeemedReport::GROUPS, ...PointsExpiredReport::GROUPS, ...OutstandingPointsReport::GROUPS,
                ...CouponUsageReport::GROUPS, ...RewardRedemptionReport::GROUPS, ...GiftCardBalancesReport::GROUPS, ...ReferralPerformanceReport::GROUPS,
            ]))],
            'location_id'         => ['nullable', 'integer'],
            'contact_id'          => ['nullable', 'integer'],
            'currency'            => ['nullable', 'string', 'size:3'],
            'item_id'             => ['nullable', 'integer'],
            'category_id'         => ['nullable', 'integer'],
            'expense_category_id' => ['nullable', 'integer'],
            'status'              => ['nullable', Rule::in(ReportCatalog::STATUSES)],
            'payment_status'      => ['nullable', Rule::in(array_keys(OutstandingInvoicesReport::PAYMENT_STATUSES))],
            'payment_account_id'  => ['nullable', 'integer'],
            'tax_treatment'       => ['nullable', Rule::enum(TaxTreatment::class)],
            'tax'                 => ['nullable', 'string', 'max:150'],
            'side'                => ['nullable', Rule::in(['customer', 'supplier'])],
            'sales_team_id'       => ['nullable', 'integer'],
            'owner_id'            => ['nullable', 'integer'],
            'lead_source_id'      => ['nullable', 'integer'],
            'pipeline_id'         => ['nullable', 'integer'],
            'stage_id'            => ['nullable', 'integer'],
            'register_id'         => ['nullable', 'integer'],
            'cashier_id'          => ['nullable', 'integer'],
            'storefront_id'       => ['nullable', 'integer'],
            'customer_plan_id'    => ['nullable', 'integer'],
            'campaign_id'         => ['nullable', 'integer'],
            'journey_id'          => ['nullable', 'integer'],
            'programme_id'        => ['nullable', 'integer'],
        ];
    }

    public function messages(): array
    {
        return [
            'date_from.required_with' => 'Choose both dates of the range.',
            'date_to.required_with'   => 'Choose both dates of the range.',
            'date_to.after_or_equal'  => 'The range ends before it starts.',
        ];
    }
}
