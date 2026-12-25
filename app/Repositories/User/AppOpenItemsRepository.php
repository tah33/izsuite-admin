<?php

namespace App\Repositories\User;

use App\Enums\DocumentType;
use App\Enums\Edition;
use App\Enums\ExpenseStatus;
use App\Enums\PurchaseStatus;
use App\Enums\SalesDocumentStatus;
use App\Models\User\CatalogProduct;
use App\Models\User\CrmActivity;
use App\Models\User\CrmLead;
use App\Models\User\CrmOpportunity;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionPause;
use App\Models\User\CustomerSubscriptionPaymentReport;
use App\Models\User\CustomerUsageRecord;
use App\Models\User\EcommerceCart;
use App\Models\User\EcommerceOrder;
use App\Models\User\EcommerceQuoteRequest;
use App\Models\User\EcommerceReturn;
use App\Models\User\EcommerceReview;
use App\Models\User\FeedbackAnswer;
use App\Models\User\LoyaltyReferral;
use App\Models\User\MarketingCampaign;
use App\Models\User\MarketingJourney;
use App\Models\User\MarketingJourneyEnrolment;
use App\Models\User\PosHeldOrder;
use App\Models\User\PosOrder;
use App\Models\User\PosRegister;
use App\Models\User\PosReturn;
use App\Models\User\PosSession;
use App\Models\User\SalesDelivery;
use App\Models\User\SalesReturn;
use App\Models\User\Storefront;
use App\Models\User\Workspace;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What is still open in an app's records (Doc 13 section 8): drafts not yet
 * issued or recorded, documents not yet paid, and work under way - sessions,
 * orders, returns, leads - which turning the app off would leave without
 * their pages until it is on again - and what an app does on its own, which
 * stops meanwhile.
 */
class AppOpenItemsRepository
{
    /**
     * @param  Edition|null  $remaining  the edition it goes back to, if any: then only what that one cannot finish
     * @return list<array{label: string, count: int}> the kinds with any, for $family's records
     */
    public function for(Workspace $workspace, string $family, ?Edition $remaining = null): array
    {
        $counts = match ($family) {
            'sales'     => $this->sales($workspace, $remaining),
            'purchases' => [
                'Draft purchases'  => $workspace->purchases()->where('status', PurchaseStatus::Draft)->count(),
                'Unpaid purchases' => $workspace->purchases()->where('status', PurchaseStatus::Recorded)->where('balance_due', '>', 0)->count(),
            ],
            'expenses'  => [
                'Draft expenses'  => $workspace->expenses()->where('status', ExpenseStatus::Draft)->count(),
                'Unpaid expenses' => $workspace->expenses()->where('status', ExpenseStatus::Recorded)->where('balance_due', '>', 0)->count(),
            ],
            // Doc 20 Phase J4a: a subscription not yet started, usage to approve, a payment a customer told of.
            'subscriptions' => [
                'Draft subscriptions'        => DB::table('customer_subscriptions')->where('workspace_id', $workspace->id)->where('status', CustomerSubscription::DRAFT)->count(),
                'Usage waiting for approval' => DB::table('customer_usage_records')->where('workspace_id', $workspace->id)->where('status', CustomerUsageRecord::PENDING)->count(),
                'Reported payments to check' => DB::table('customer_subscription_payment_reports')->where('workspace_id', $workspace->id)->where('status', CustomerSubscriptionPaymentReport::REPORTED)->count(),
            ],
            // Doc 13 section 8: the till's day not closed, the sales and refunds waiting at it.
            'pos'       => [
                'Register sessions not closed' => $this->count($workspace, 'pos_sessions', [PosSession::OPEN, PosSession::SUSPENDED, PosSession::CLOSING]),
                'Held sales'                   => $this->count($workspace, 'pos_held_orders', [PosHeldOrder::HELD]),
                'Sales waiting for payment'    => $this->count($workspace, 'pos_orders', [PosOrder::PAYMENT_PENDING]),
                'Refunds waiting'              => $this->count($workspace, 'pos_returns', [PosReturn::PENDING], 'refund_status'),
            ],
            'ecommerce' => [
                'Online orders to finish'            => $this->count($workspace, 'ecommerce_orders', [EcommerceOrder::PENDING, EcommerceOrder::CONFIRMED, EcommerceOrder::ON_HOLD, EcommerceOrder::PROCESSING]),
                'Online returns to settle'           => $this->count($workspace, 'ecommerce_returns', [EcommerceReturn::REQUESTED, EcommerceReturn::APPROVED, EcommerceReturn::RECEIVED]),
                'Quote requests without a quotation' => DB::table('ecommerce_quote_requests')->where('workspace_id', $workspace->id)->where('kind', EcommerceQuoteRequest::KIND_QUOTE)->whereNull('sales_document_id')->count(),
                'Reviews to check'                   => $this->count($workspace, 'ecommerce_reviews', [EcommerceReview::PENDING, EcommerceReview::REPORTED]),
            ],
            'crm'       => [
                'Open leads'         => $this->count($workspace, 'crm_leads', CrmLead::OPEN),
                'Open opportunities' => $this->count($workspace, 'crm_opportunities', [CrmOpportunity::OPEN]),
                'Planned activities' => $this->count($workspace, 'crm_activities', [CrmActivity::PLANNED]),
            ],
            // Its scheduled campaigns and journeys are said as what stops (AppStops).
            'marketing' => [
                'Draft campaigns'                => $this->campaigns($workspace, MarketingCampaign::DRAFT),
                'Campaigns waiting for approval' => $this->campaigns($workspace, MarketingCampaign::AWAITING_APPROVAL),
                'Feedback to follow up'          => $this->answersToFollowUp($workspace),
            ],
            'loyalty'   => [
                'Referrals not settled yet' => $this->count($workspace, 'loyalty_referrals', LoyaltyReferral::OPEN),
            ],
            default     => [],
        };

        return array_values(array_map(
            fn (string $label) => ['label' => $label, 'count' => $counts[$label]],
            array_keys(array_filter($counts)),
        ));
    }

    /**
     * Sales': its drafts and unpaid invoices, which Lite can finish - and the
     * orders, deliveries and returns only its full edition can (Doc 16
     * sections 16.9 to 16.12), their drafts counted by themselves when Lite
     * comes back.
     *
     * @return array<string, int>
     */
    private function sales(Workspace $workspace, ?Edition $remaining): array
    {
        $orders = [SalesDocumentStatus::Confirmed, SalesDocumentStatus::OnHold];

        return [
            ...($remaining ? [] : [
                'Drafts not yet issued' => $workspace->salesDocuments()->where('status', SalesDocumentStatus::Draft)->count(),
                'Unpaid invoices'       => $workspace->salesDocuments()->where('type', DocumentType::Invoice)->where('status', SalesDocumentStatus::Issued)->where('balance_due', '>', 0)->count(),
            ]),
            'Sales orders to finish' => $workspace->salesDocuments()->where('type', DocumentType::SalesOrder)->whereIn('status', $remaining ? [SalesDocumentStatus::Draft, ...$orders] : $orders)->count(),
            'Deliveries to finish'   => $this->count($workspace, 'sales_deliveries', [SalesDelivery::DRAFT, SalesDelivery::READY]),
            'Returns to finish'      => $this->count($workspace, 'sales_returns', [SalesReturn::DRAFT, SalesReturn::SUBMITTED, SalesReturn::AUTHORISED, SalesReturn::RECEIVED]),
        ];
    }

    /** The feedback answers someone should get back to, as FeedbackAnswer::wantsFollowUp() says it for one. */
    private function answersToFollowUp(Workspace $workspace): int
    {
        return DB::table('feedback_answers')->where('workspace_id', $workspace->id)
            ->where(fn (Builder $query) => $query->whereNotNull('contact_id')->orWhereNotNull('given_contact'))
            ->whereNull('followed_up_at')
            ->where(fn (Builder $query) => $query->where('may_contact', true)
                ->orWhere(fn (Builder $query) => $query->where('mood', FeedbackAnswer::NEGATIVE)->whereNull('may_contact')))
            ->count();
    }

    /** How many of $workspace's rows in $table are in one of $statuses. */
    private function count(Workspace $workspace, string $table, array $statuses, string $column = 'status'): int
    {
        return DB::table($table)->where('workspace_id', $workspace->id)->whereIn($column, $statuses)->count();
    }

    /** The quotations $workspace's customers were sent and have not answered, those expired before $today aside: by their links they accept or reject them, on the full Sales app (Doc 16 section 16.8). */
    public function quotationsAwaitingAnswer(Workspace $workspace, string $today): int
    {
        return $workspace->salesDocuments()->where('type', DocumentType::Quotation)->where('status', SalesDocumentStatus::Sent)
            ->where(fn ($query) => $query->whereNull('expiry_date')->orWhere('expiry_date', '>=', $today))
            ->count();
    }

    /** The registers $workspace can open now: with Point of Sale off, none is. */
    public function registersInUse(Workspace $workspace): int
    {
        return $this->count($workspace, 'pos_registers', [PosRegister::ACTIVE]);
    }

    /**
     * What eCommerce does on its own for $workspace, stopped while it is off
     * (Doc 13 section 8): its storefronts open to visitors, and the carts
     * whose customer is known - which would be marked abandoned once unused.
     *
     * @return array{live: int, carts: int}
     */
    public function ecommerceAtWork(Workspace $workspace): array
    {
        return [
            'live'  => $this->count($workspace, 'storefronts', [Storefront::LIVE]),
            'carts' => DB::table('ecommerce_carts')->where('workspace_id', $workspace->id)->where('status', EcommerceCart::ACTIVE)->whereNotNull('customer_email')->where('expires_at', '>', now())->count(),
        ];
    }

    /**
     * What CRM does on its own for $workspace, stopped while it is off (Doc
     * 13 section 8): the reminders of planned activities still to be sent,
     * and the rules its open leads are scored by every hour.
     *
     * @return array{reminders: int, rules: int}
     */
    public function crmAtWork(Workspace $workspace): array
    {
        return [
            'reminders' => DB::table('crm_activities')->where('workspace_id', $workspace->id)->where('status', CrmActivity::PLANNED)->whereNotNull('remind_at')->whereNull('reminded_at')->count(),
            'rules'     => DB::table('crm_scoring_rules')->where('workspace_id', $workspace->id)->where('is_active', true)->count(),
        ];
    }

    /**
     * What Subscriptions does on its own for $workspace, stopped while it is
     * off (Doc 20 section 20.38 - Phases J4a and J5a): its active
     * subscriptions - to be cancelled among them - its paused ones, those
     * suspended for not paying aside, and its trials; its upcoming invoices -
     * the subscriptions whose next invoice is made on its day, from $today
     * to the day before $after (invoicedNext()); its customers Past Due - suspended
     * among them; the customers with a portal link, and the plans on sale
     * online.
     *
     * @return array{active: int, paused: int, trials: int, upcoming: int, past_due: int, portal: int, online: int}
     */
    public function subscriptionsAtWork(Workspace $workspace, string $today, string $after): array
    {
        $subscriptions = fn () => DB::table('customer_subscriptions')->where('workspace_id', $workspace->id);
        $scheduled     = [CustomerSubscription::ACTIVE, CustomerSubscription::CANCELLATION_SCHEDULED, CustomerSubscription::PAUSED];

        return [
            'active'   => $subscriptions()->whereIn('status', [CustomerSubscription::ACTIVE, CustomerSubscription::CANCELLATION_SCHEDULED])->count(),
            'paused'   => $subscriptions()->where('status', CustomerSubscription::PAUSED)
                ->where(fn ($query) => $query->whereNull('dunning')->orWhere('dunning', '<>', CustomerSubscription::SUSPENDED))->count(),
            'trials'   => $subscriptions()->where('status', CustomerSubscription::TRIALING)->count(),
            'upcoming' => $this->invoicedNext($subscriptions())->where('customer_subscriptions.next_invoice_date', '>=', $today)->where('customer_subscriptions.next_invoice_date', '<', $after)->count(),
            'past_due' => $subscriptions()->whereIn('status', $scheduled)->whereIn('dunning', [CustomerSubscription::PAST_DUE, CustomerSubscription::SUSPENDED])
                ->distinct()->count('contact_id'),
            'portal'   => DB::table('customer_portal_links')->where('workspace_id', $workspace->id)->whereNull('revoked_at')->distinct()->count('contact_id'),
            // As the stores show them, from their first day to their last: a scheduled one goes on sale by itself.
            'online'   => DB::table('catalog_products')->where('workspace_id', $workspace->id)->where('sales_method', CatalogProduct::SUBSCRIPTION)
                ->whereIn('status', [CatalogProduct::PUBLISHED, CatalogProduct::SCHEDULED])
                ->where(fn (Builder $query) => $query->whereNull('available_from')->orWhereDate('available_from', '<=', $today))
                ->where(fn (Builder $query) => $query->whereNull('available_until')->orWhereDate('available_until', '>=', $today))
                ->count(),
        ];
    }

    /**
     * What fell due in Subscriptions for $workspace before $today - while it
     * was off (Doc 20 Phase J5b): the subscriptions whose next invoice was to
     * be made on a day gone by (invoicedNext()), their billing periods missed
     * - from the first day one fell due, the first $listed of them with their
     * customers, by that day - its trials ended and its cancellations due.
     *
     * @return array{missed: int, since: ?string, listed: list<array{subscription: string, customer: string, since: string}>, trials: int, cancellations: int}
     */
    public function subscriptionsFallenDue(Workspace $workspace, string $today, int $listed): array
    {
        $subscriptions = fn () => DB::table('customer_subscriptions')->where('customer_subscriptions.workspace_id', $workspace->id);
        $missed        = fn () => $this->invoicedNext($subscriptions())->where('customer_subscriptions.next_invoice_date', '<', $today);
        $since         = $missed()->min('customer_subscriptions.next_invoice_date');

        return [
            'missed'        => $missed()->count(),
            'since'         => $since === null ? null : substr((string) $since, 0, 10),
            'listed'        => $missed()->leftJoin('contacts', 'contacts.id', '=', 'customer_subscriptions.contact_id')
                ->orderBy('customer_subscriptions.next_invoice_date')->orderBy('customer_subscriptions.id')->limit($listed)
                ->get(['customer_subscriptions.number', 'contacts.name', 'customer_subscriptions.next_invoice_date'])
                ->map(fn ($row) => ['subscription' => (string) $row->number, 'customer' => $row->name ?? 'Removed', 'since' => substr((string) $row->next_invoice_date, 0, 10)])
                ->all(),
            'trials'        => $subscriptions()->where('status', CustomerSubscription::TRIALING)->where('trial_end_date', '<', $today)->count(),
            'cancellations' => $subscriptions()->where('status', CustomerSubscription::CANCELLATION_SCHEDULED)->where('cancels_on', '<', $today)->count(),
        ];
    }

    /**
     * What Marketing does on its own for $workspace, paused or refused while
     * it is off (Doc 21 section 21.37 - Phase J5a): its scheduled campaigns,
     * the recurring ones among them, and those going out - a journey's own
     * e-mails aside, as the Campaigns page leaves them; its active journeys,
     * and the customers on their way in them; and the feedback links that
     * take answers.
     *
     * @return array{scheduled: int, sending: int, journeys: int, on_their_way: int, links: int}
     */
    public function marketingAtWork(Workspace $workspace): array
    {
        $journeys = fn () => DB::table('marketing_journeys')->where('workspace_id', $workspace->id)->where('status', MarketingJourney::ACTIVE);

        return [
            'scheduled'    => $this->campaigns($workspace, MarketingCampaign::SCHEDULED),
            'sending'      => $this->campaigns($workspace, MarketingCampaign::SENDING),
            'journeys'     => $journeys()->count(),
            'on_their_way' => DB::table('marketing_journey_enrolments')->where('workspace_id', $workspace->id)->where('status', MarketingJourneyEnrolment::ACTIVE)
                ->whereIn('journey_id', $journeys()->select('id'))->distinct()->count('contact_id'),
            'links'        => DB::table('feedback_links')->join('feedback_templates', 'feedback_templates.id', '=', 'feedback_links.template_id')
                ->where('feedback_links.workspace_id', $workspace->id)->where('feedback_links.is_active', true)->where('feedback_templates.is_active', true)->count(),
        ];
    }

    /**
     * $workspace's paused campaigns and journeys, which wait to be resumed by
     * hand once Marketing is on (Doc 21 Phase J5a).
     *
     * @return array{campaigns: int, journeys: int}
     */
    public function marketingPaused(Workspace $workspace): array
    {
        return [
            'campaigns' => $this->campaigns($workspace, MarketingCampaign::PAUSED),
            'journeys'  => DB::table('marketing_journeys')->where('workspace_id', $workspace->id)->where('status', MarketingJourney::PAUSED)->count(),
        ];
    }

    private function campaigns(Workspace $workspace, string $status): int
    {
        return DB::table('marketing_campaigns')->where('workspace_id', $workspace->id)->whereNull('journey_id')->where('status', $status)->count();
    }

    /**
     * Of $query's subscriptions, those whose next invoice is made on its day,
     * as the schedule bills them (Phase J5b): active, or to be cancelled -
     * not by that day - or paused with its billing going on, or resuming by
     * that day. A pause that stops its billing - a suspension among them -
     * makes no invoice; a trial's first comes as it ends.
     */
    private function invoicedNext(Builder $query): Builder
    {
        return $query
            ->whereIn('customer_subscriptions.status', [CustomerSubscription::ACTIVE, CustomerSubscription::CANCELLATION_SCHEDULED, CustomerSubscription::PAUSED])
            ->where(fn (Builder $cancels) => $cancels->whereNull('customer_subscriptions.cancels_on')
                ->orWhereColumn('customer_subscriptions.cancels_on', '>', 'customer_subscriptions.next_invoice_date'))
            ->where(fn (Builder $paused) => $paused->where('customer_subscriptions.status', '<>', CustomerSubscription::PAUSED)
                ->orWhereExists(fn (Builder $pause) => $pause->select(DB::raw(1))->from('customer_subscription_pauses')
                    ->whereColumn('customer_subscription_pauses.customer_subscription_id', 'customer_subscriptions.id')
                    ->whereNull('customer_subscription_pauses.resumed_at')
                    ->where(fn (Builder $billed) => $billed->where('customer_subscription_pauses.billing', CustomerSubscriptionPause::CONTINUE)
                        ->orWhereColumn('customer_subscription_pauses.resumes_on', '<=', 'customer_subscriptions.next_invoice_date'))));
    }
}
