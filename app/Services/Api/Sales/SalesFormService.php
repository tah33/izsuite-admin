<?php

namespace App\Services\Api\Sales;

use App\Enums\DocumentType;
use App\Enums\Edition;
use App\Models\User\SalesSetting;
use App\Models\User\TaxRate;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\ContactRepository;
use App\Repositories\User\SalesSettingRepository;
use App\Repositories\User\SalesTeamRepository;
use App\Repositories\User\TaxRateRepository;
use App\Services\Api\Loyalty\LoyaltyPointSales;
use App\Services\Api\Loyalty\LoyaltyReferralIntake;
use App\Services\Api\BusinessSetup\ExchangeRateService;
use App\Services\Crm\OpportunityDocuments;
use App\Services\Shared\WorkspaceAccess;
use App\Services\Api\Taxes\TransactionOverrides;
use App\Services\Shared\LocationAccess;
use App\Services\User\Apps\WorkspaceApps;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;

/**
 * What the sales document form needs from the server: what a new document
 * starts with, and its totals as it is filled in.
 *
 * defaults() follows the customer once one is chosen (Doc 08 sections 4, 17
 * and 18): their sales currency and that day's exchange rate, their payment
 * terms - or the business's - for an invoice's due date, Settings > Sales'
 * validity for a quotation's or proforma's expiry date, and the taxes new
 * lines start with (Doc 11 section 11): the customer's own tax treatment -
 * zero-rated, exempt (an exemption number with none chosen is exempt), out of
 * scope or no tax - takes the business's sales rate of that treatment, or no
 * tax when it has none; otherwise the item's own tax or the business's
 * default.
 *
 * calculate() is SalesCalculator's answer for what the form holds now - the
 * same arithmetic every save uses, so the form shows the totals the document
 * will have.
 */
class SalesFormService
{
    public function __construct(
        protected SalesSettingRepository $salesSettingRepository,
        protected ContactRepository $contactRepository,
        protected LocationAccess $locationAccess,
        protected TaxRateRepository $taxRateRepository,
        protected ExchangeRateService $exchangeRateService,
        protected SalesDocumentService $salesDocumentService,
        protected SalesLines $salesLines,
        protected SalesTeamRepository $salesTeams,
        protected OpportunityDocuments $opportunityDocuments,
        protected WorkspaceAccess $access,
        protected LoyaltyPointSales $loyaltyPointSales,
        protected LoyaltyReferralIntake $loyaltyReferralIntake,
        protected TransactionOverrides $transactionOverrides,
    ) {}

    /**
     * $query is validated: an optional customer, date and currency. On the
     * full Sales app (Doc 16 Phase H1) a new document also starts with
     * Settings > Sales's shipping terms, and - when it says so - $user as its
     * salesperson, while they may be one.
     */
    public function defaults(Workspace $workspace, DocumentType $type, array $query, ?User $user = null): array
    {
        $date     = $query['document_date'] ?? $this->salesDocumentService->today($workspace);
        $settings = $this->salesSettingRepository->forWorkspace($workspace);
        $from     = $this->opportunity($workspace, $type, $query, $user);
        $contact  = isset($query['contact_id']) ? $this->contactRepository->findFor($workspace, (int) $query['contact_id']) : ($from['contact'] ?? null);
        $currency = $query['currency']
            ?? (in_array($from['currency'] ?? null, $workspace->currencyCodes(), true) ? $from['currency'] : null)
            ?? (in_array($contact?->sales_currency, $workspace->currencyCodes(), true) ? $contact->sales_currency : $workspace->base_currency);
        $terms    = $contact?->customer_payment_terms ?? $settings->payment_terms;
        $days     = fn (int $days) => CarbonImmutable::parse($date)->addDays($days)->toDateString();
        $taxes     = $workspace->usesTaxes();
        $default   = $taxes ? $this->taxRateRepository->defaultFor($workspace, TaxRate::SALES) : null;
        $treatment = $taxes ? $contact?->salesTaxTreatment() : null;

        return [
            'document_date'      => $date,
            'due_date'           => $type === DocumentType::Invoice ? $days($terms) : null,
            'expiry_date'        => $type->isOffer() ? $days($type === DocumentType::Quotation ? $settings->quotation_validity : $settings->proforma_validity) : null,
            'payment_terms'      => $type === DocumentType::Invoice ? $terms : null,
            'currency'           => $currency,
            'exchange_rate'      => $this->exchangeRateService->rateOn($workspace, $currency, $date),
            'location_id'        => $this->locationAccess->defaultFor($workspace),
            'notes'              => $settings->notes,
            'terms'              => $settings->terms,
            'price_tax_mode'     => $workspace->price_tax_mode,
            'tax_rounding'       => $workspace->tax_rounding,
            'taxes_enabled'      => $taxes,
            'line_discounts'     => $settings->line_discounts,
            // What this user may price and discount (Doc 16 Phase F2): the largest discount - null for no limit - and whether a price is typed by hand.
            'max_discount'       => app(SalesPricingChecks::class)->limit($workspace),
            'prices_by_hand'     => ! WorkspaceApps::for($workspace)->has('sales', Edition::Full) || app(\App\Services\Shared\WorkspaceAccess::class)->can(SalesPricingChecks::OVERRIDE),
            'document_discounts' => $settings->document_discounts,
            'rate_by_hand'       => $this->transactionOverrides->mayChangeRates(),
            'taxes_by_hand'      => $this->transactionOverrides->mayChangeTaxes(),
            'default_tax_id'     => $default && $this->inEffect($default, $date) ? $default->id : null,
            'customer_treatment' => $treatment?->value,
            'customer_tax_id'    => $treatment ? $this->taxRateRepository->forSalesWithTreatment($workspace, $treatment, $date)?->id : null,
            // The customer a sale started from their profile goes to (Doc 03
            // section 10) - while they can still be sold to.
            'customer'           => $contact && $contact->is_active && $contact->isCustomer() ? $contact : null,
            ...$this->fullDefaults($workspace, $type, $settings, $user),
            // The CRM opportunity it is made from (Doc 17 Phase F1), with what it starts with.
            'opportunity'        => $from,
        ];
    }

    /**
     * The opportunity $query asks a new document to be made from, and what
     * the document starts with - its location only where the user may use
     * it, and with the full Sales app its owner as the salesperson (while a
     * member) and its team - or null: none asked, or one the user does not
     * see or may not make documents from (OpportunityDocuments).
     */
    private function opportunity(Workspace $workspace, DocumentType $type, array $query, ?User $user): ?array
    {
        $opportunity = isset($query['opportunity_id']) && $user && $type !== DocumentType::CreditNote
            ? $this->opportunityDocuments->seen($workspace, $user, (int) $query['opportunity_id'])
            : null;

        if (! $opportunity || $this->opportunityDocuments->refusal($opportunity, null)) {
            return null;
        }

        $start = $this->opportunityDocuments->start($opportunity);
        $full  = WorkspaceApps::for($workspace)->has('sales', Edition::Full);

        return [
            ...$start,
            'location_id'    => $start['location_id'] && $this->access->usesLocation($start['location_id']) ? $start['location_id'] : null,
            'salesperson_id' => $full && $start['owner_id'] && $this->salesTeams->isMember($workspace, $start['owner_id']) ? $start['owner_id'] : null,
            'sales_team_id'  => $full && $start['sales_team_id'] && $this->salesTeams->find($workspace, $start['sales_team_id']) ? $start['sales_team_id'] : null,
        ];
    }

    /** @return array{shipping_terms: ?string, salesperson_id: ?int} */
    private function fullDefaults(Workspace $workspace, DocumentType $type, SalesSetting $settings, ?User $user): array
    {
        if (! WorkspaceApps::for($workspace)->has('sales', Edition::Full) || $type === DocumentType::CreditNote) {
            return ['shipping_terms' => null, 'salesperson_id' => null];
        }

        return [
            'shipping_terms' => $settings->default_shipping_terms,
            'salesperson_id' => $user && $settings->salesperson_is_creator && $this->salesTeams->isMember($workspace, $user->id) ? $user->id : null,
        ];
    }

    /**
     * $data is validated: the lines and what the totals depend on. With a
     * coupon code - an invoice's (Doc 21 Phase G2a) - its lines' items, its
     * customer and its date too: the coupon is taken, or why it is not said,
     * the totals still worked out.
     */
    public function calculate(Workspace $workspace, array $data): array
    {
        $lines  = $workspace->usesTaxes() ? $data['lines'] : array_map(fn (array $line) => [...$line, 'tax_rate_id' => null], $data['lines']);
        $header = [
            'discount_type'  => $data['discount_type'] ?? null,
            'discount_value' => $data['discount_value'] ?? null,
            'price_tax_mode' => $data['price_tax_mode'] ?? $workspace->price_tax_mode,
            'tax_rounding'   => $data['tax_rounding'] ?? $workspace->tax_rounding,
            'exchange_rate'  => $data['exchange_rate'] ?? '1',
            'contact_id'     => $data['contact_id'] ?? null,
            'document_date'  => $data['document_date'] ?? $this->salesDocumentService->today($workspace),
            // Doc 21 Phase G3b: where it is sold - a programme may redeem at some locations.
            'location_id'    => $data['location_id'] ?? null,
        ];

        // Doc 21 Phase H3e: an invoice's referral code, when its form asks - none of its totals.
        $referral = array_key_exists('referral_code', $data) ? $this->loyaltyReferralIntake->review($workspace, $header['document_date'], $data['referral_code'], $header['contact_id']) : [];

        if (! array_key_exists('coupon_code', $data) && ! array_key_exists('loyalty_points', $data)) {
            [$totals, $rows] = $this->salesDocumentService->totals($header, $this->salesLines->rows($workspace, $lines));

            return [...$totals, 'lines' => $this->calculated($rows), ...$referral];
        }

        [$totals, $rows, $taken, $spent] = $this->salesDocumentService->couponTotals($workspace, $header, $this->salesLines->rows($workspace, $lines), $data['coupon_code'] ?? null, $data['loyalty_points'] ?? null);

        return [
            ...$totals,
            'lines'          => $this->calculated($rows),
            'coupon'         => isset($taken['coupon']) ? ['code' => $taken['code'], 'amount' => $taken['amount']] : null,
            'coupon_refused' => $taken['refused'] ?? null,
            // Doc 21 Phase G3a: the points spent, or why they cannot be.
            'points'         => isset($spent['amount']) ? ['points' => $spent['points'], 'amount' => $spent['amount']] : null,
            'points_refused' => $spent['refused'] ?? null,
            // Doc 21 Phase G3b: the customer's points available to spend here, when the form asks.
            'points_available' => array_key_exists('loyalty_points', $data) ? $this->loyaltyPointSales->available($workspace, $header['contact_id'], $header['location_id']) : null,
            ...$referral,
        ];
    }

    private function calculated(array $rows): array
    {
        return array_map(fn (array $row) => Arr::only($row, ['discount_amount', 'amount', 'tax_amount']), $rows);
    }

    private function inEffect(TaxRate $rate, string $date): bool
    {
        return $rate->is_active && $rate->effective_from <= $date && (! $rate->effective_to || $rate->effective_to >= $date);
    }
}
