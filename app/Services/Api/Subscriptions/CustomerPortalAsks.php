<?php

namespace App\Services\Api\Subscriptions;

use App\Models\User\CustomerPlan;
use App\Models\User\CustomerPortalLink;
use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionChange as Change;
use App\Models\User\CustomerSubscriptionSetting;
use App\Models\User\Workspace;
use App\Services\Shared\BusinessCalendar;

/**
 * Doc 20 Phase H2a: what the customer portal asks a customer of each of
 * their subscriptions (section 20.28) - their answer to a new price that
 * waits for it, and their confirmation of the next term of one on Manual
 * Renewal - each as Settings → Customer Subscriptions lets them. A business
 * renews a fixed term itself: its customer is not asked. Phase H2b: their
 * cancellation - as its billing period ends, or its term - where let.
 */
class CustomerPortalAsks
{
    public function __construct(
        protected CustomerSubscriptionSchedule $schedule,
        protected CustomerSubscriptionCancellation $cancellation,
        protected BusinessCalendar $calendar,
    ) {}

    /** @return array{price: ?array{words: string, url: string}, renewal: ?array{words: string, url: string}, cancel: ?array{words: string, url: string}} */
    public function of(CustomerPortalLink $link, CustomerSubscription $subscription, CustomerSubscriptionSetting $settings): array
    {
        $workspace = $link->workspace;
        $change    = $this->price($subscription, $settings);
        $term      = $this->renewable($subscription, $settings) ? $this->schedule->term($subscription) : null;
        $ends      = $this->cancellable($workspace, $subscription, $settings);

        return [
            'price'   => $change ? [
                'words' => $this->priceWords($workspace, $subscription, $change),
                'url'   => route('portal.answer', [$link->token, $subscription->id, $change->id], false),
            ] : null,
            'renewal' => $term ? [
                'words' => 'Renew it for another '.self::termLabel($subscription)." from {$this->day($workspace, $term['renews_on'])}? Unless it is renewed, it ends on {$this->day($workspace, $term['ends_on'])}.",
                'url'   => route('portal.renew', [$link->token, $subscription->id], false),
            ] : null,
            'cancel'  => $ends ? [
                'words' => ($subscription->hasTerm() ? 'Cancel it as its term ends? It is not renewed, and' : 'Cancel it as its billing period ends? It is billed until then, and')
                    ." is cancelled on {$this->day($workspace, $ends)}.",
                'url'   => route('portal.cancel', [$link->token, $subscription->id], false),
            ] : null,
        ];
    }

    /** Its new price waiting for its customer's answer, where they may give it from their portal - none: nothing to answer there. */
    public function price(CustomerSubscription $subscription, CustomerSubscriptionSetting $settings): ?Change
    {
        $change = $subscription->waitingChange;

        return $settings->portal_price_answers && $change?->awaitsAnswer() ? $change : null;
    }

    /**
     * Whether its customer may confirm its next term from their portal: on
     * Manual Renewal, running term by term - not a draft, in its trial,
     * ended or to be cancelled - and its next term not confirmed yet.
     */
    public function renewable(CustomerSubscription $subscription, CustomerSubscriptionSetting $settings): bool
    {
        return $settings->portal_renewals
            && $subscription->renewal === CustomerPlan::RENEWAL_MANUAL
            && $subscription->hasTerm()
            && ! $subscription->isDraft()
            && ! $subscription->isTrialing()
            && ! $subscription->hasEnded()
            && ! $subscription->isCancelling()
            && ! $subscription->renews();
    }

    /** Phase H2b: the day its customer's cancellation from their portal would take effect, where they may ask for it there - none: not there. */
    public function cancellable(Workspace $workspace, CustomerSubscription $subscription, CustomerSubscriptionSetting $settings): ?string
    {
        return $settings->portal_cancellations ? $this->cancellation->customerCancelsOn($subscription, $this->calendar->today($workspace)->toDateString()) : null;
    }

    /** "12 months": one term of it. */
    public static function termLabel(CustomerSubscription $subscription): string
    {
        return lcfirst(CustomerPlan::termLabel((int) $subscription->term_periods, (int) $subscription->interval_count, (string) $subscription->interval_unit));
    }

    /** What it bills each period now and from when, as its notice said - and that, unanswered, it goes on at its present price. */
    private function priceWords(Workspace $workspace, CustomerSubscription $subscription, Change $change): string
    {
        $day  = $this->day($workspace, $change->effective_on->toDateString());
        $each = lcfirst(CustomerPlan::intervalLabel((int) $subscription->interval_count, (string) $subscription->interval_unit));

        return "Its price changes from {$day}: from {$this->money($subscription, $change->from_amount)} to {$this->money($subscription, $change->to_amount)} {$each}, before tax. "
            ."Do you accept the new price? Unless you accept it by {$day}, it goes on at its present price.";
    }

    private function money(CustomerSubscription $subscription, mixed $amount): string
    {
        return "{$subscription->currency} ".number_format((float) $amount, 2);
    }

    private function day(Workspace $workspace, string $day): string
    {
        return date($workspace->date_format ?: 'd M Y', strtotime($day));
    }
}
