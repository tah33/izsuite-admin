<?php

namespace App\Repositories\User;

use App\Enums\DocumentType;
use App\Enums\ExpenseStatus;
use App\Enums\PurchaseStatus;
use App\Enums\SalesDocumentStatus;
use App\Models\User\CatalogProduct;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionPause;
use App\Models\User\CustomerSubscriptionPaymentReport;
use App\Models\User\CustomerUsageRecord;
use App\Models\User\MarketingCampaign;
use App\Models\User\MarketingJourney;
use App\Models\User\MarketingJourneyEnrolment;
use App\Models\User\Workspace;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What is still open in an app's records (Doc 13 section 8): drafts not yet
 * issued or recorded, and documents not yet paid - which turning the app off
 * would leave without their pages until it is on again - and, for
 * Subscriptions and Marketing, what they do on their own, which stops
 * meanwhile.
 */
class AppOpenItemsRepository
{
    /** @return list<array{label: string, count: int}> the kinds with any, for $family's records */
    public function for(Workspace $workspace, string $family): array
    {
        $counts = match ($family) {
            'sales'     => [
                'Drafts not yet issued' => $workspace->salesDocuments()->where('status', SalesDocumentStatus::Draft)->count(),
                'Unpaid invoices'       => $workspace->salesDocuments()->where('type', DocumentType::Invoice)->where('status', SalesDocumentStatus::Issued)->where('balance_due', '>', 0)->count(),
            ],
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
            default     => [],
        };

        return array_values(array_map(
            fn (string $label) => ['label' => $label, 'count' => $counts[$label]],
            array_keys(array_filter($counts)),
        ));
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
            'online'   => DB::table('catalog_products')->where('workspace_id', $workspace->id)->where('sales_method', CatalogProduct::SUBSCRIPTION)
                ->where('status', CatalogProduct::PUBLISHED)->count(),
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
