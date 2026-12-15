<?php

namespace App\Services\Api\Subscriptions;

use App\Models\User\CustomerSubscription;
use App\Models\User\CustomerSubscriptionChange as Change;
use App\Models\User\Workspace;
use App\Repositories\User\CustomerSubscriptionRepository;
use App\Repositories\User\CustomerSubscriptionSettingRepository;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\Notifications\Notice;
use App\Services\Shared\Notifications\NotificationAudience;
use App\Services\Shared\Notifications\Notifier;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Doc 20 Phase H2a: a customer's answers from their portal (section 20.28)
 * - a new price accepted or declined, and the next term of a subscription
 * on Manual Renewal confirmed - recorded as theirs, with their name, as an
 * answer recorded by hand is; each in the Activity Log as the customer's
 * doing, and told to those who would record it by hand. Each is refused,
 * and said so on the portal, once it no longer waits for them or the
 * settings no longer let them give it there. Phase H2b: their cancellation,
 * as its billing period ends - or its term - told to those who schedule one.
 */
class CustomerPortalAnswers
{
    /** How an answer from the portal was given, kept with it: "Through the customer portal, by Karim Rahman". */
    private const HOW = 'Through the customer portal, by %s';

    public function __construct(
        protected CustomerPortal $portal,
        protected CustomerPortalAsks $asks,
        protected CustomerSubscriptionRepository $subscriptions,
        protected CustomerSubscriptionSettingRepository $settings,
        protected CustomerSubscriptionPriceChanges $priceChanges,
        protected CustomerSubscriptionRenewals $renewals,
        protected CustomerSubscriptionCancellation $cancellation,
        protected Notifier $notifier,
        protected NotificationAudience $audience,
    ) {}

    /**
     * $token's customer answering the new price of their subscription $id -
     * its price change $changeId - accepted or declined, by $name.
     *
     * @return array{0: bool, 1: string}|null whether it was recorded, and what to tell them - none: the link no longer works
     */
    public function answerPrice(string $token, int $id, int $changeId, string $answer, string $name): ?array
    {
        if (! $link = $this->portal->link($token)) {
            return null;
        }

        $workspace    = $link->workspace;
        $subscription = $this->subscriptions->findOfCustomer($workspace, $link->contact_id, $id);
        $change       = $subscription ? $this->asks->price($subscription, $this->settings->forWorkspace($workspace)) : null;

        if (! $subscription) {
            return [false, 'There is no such subscription of yours.'];
        }

        $nothing = [false, "There is no new price of {$subscription->number} waiting for your answer here."];

        if ($change?->id !== $changeId) {
            return $nothing;
        }

        try {
            [$subscription, $change] = $this->priceChanges->answerByCustomer($workspace, $id, $changeId, $answer, sprintf(self::HOW, $name));
        } catch (HttpResponseException) {
            // Answered, or past its day, as they sent theirs.
            return $nothing;
        }

        $customer = $link->contact->name;
        $number   = $subscription->number;
        $day      = $this->day($workspace, $change->effective_on->toDateString());
        $accepted = $change->answer === Change::ACCEPTED;

        ActivityLogService::recordCustomer($workspace, 'updated', $accepted
            ? "{$customer} accepted the new price of subscription {$number} through the customer portal (price change {$change->number}), from {$day} (as {$name})"
            : "{$customer} declined the new price of subscription {$number} through the customer portal (price change {$change->number}) (as {$name}) - it keeps its price", $subscription, [
                'source' => 'customer_portal', 'change' => $change->id,
            ]);

        $this->tell($workspace, $subscription, 'subscriptions.plans.pricing', "subscriptions.portal_price:{$change->id}",
            "{$customer} ".($accepted ? 'accepted' : 'declined')." the new price of {$number}",
            ($accepted ? "It applies from {$day}" : 'It keeps its present price').": answered through the customer portal by {$name}.");

        return [true, $accepted ? "Thank you: {$number}'s new price applies from {$day}." : "Thank you: {$number} keeps its present price."];
    }

    /**
     * $token's customer confirming the next term of their subscription $id,
     * on Manual Renewal, by $name.
     *
     * @return array{0: bool, 1: string}|null whether it was recorded, and what to tell them - none: the link no longer works
     */
    public function renew(string $token, int $id, string $name): ?array
    {
        if (! $link = $this->portal->link($token)) {
            return null;
        }

        $workspace    = $link->workspace;
        $subscription = $this->subscriptions->findOfCustomer($workspace, $link->contact_id, $id);

        if (! $subscription) {
            return [false, 'There is no such subscription of yours.'];
        }

        $nothing = [false, "{$subscription->number}'s next term is not waiting for your confirmation here."];

        if (! $this->asks->renewable($subscription, $this->settings->forWorkspace($workspace))) {
            return $nothing;
        }

        try {
            [$subscription, $term] = $this->renewals->confirmByCustomer($workspace, $id, sprintf(self::HOW, $name));
        } catch (HttpResponseException) {
            // Confirmed, or no longer running term by term, as they sent theirs.
            return $nothing;
        }

        $customer = $link->contact->name;
        $number   = $subscription->number;
        $next     = CustomerPortalAsks::termLabel($subscription).' from '.$this->day($workspace, $term['renews_on']);

        ActivityLogService::recordCustomer($workspace, 'updated', "{$customer} confirmed the renewal of subscription {$number} through the customer portal: term "
            .($subscription->term_number + 1).", {$next} (as {$name})", $subscription, ['source' => 'customer_portal']);

        $this->tell($workspace, $subscription, 'subscriptions.subscriptions.renew', "subscriptions.portal_renewal:{$subscription->id}:{$subscription->term_number}",
            "{$customer} renewed {$number}", "For another {$next}: confirmed through the customer portal by {$name}.");

        return [true, "Thank you: {$number} renews for another {$next}."];
    }

    /**
     * Phase H2b: $token's customer cancelling their subscription $id, by
     * $name - why, where they say - as its billing period ends, or its term.
     *
     * @return array{0: bool, 1: string}|null whether it was scheduled, and what to tell them - none: the link no longer works
     */
    public function cancel(string $token, int $id, string $name, ?string $reason): ?array
    {
        if (! $link = $this->portal->link($token)) {
            return null;
        }

        $workspace    = $link->workspace;
        $subscription = $this->subscriptions->findOfCustomer($workspace, $link->contact_id, $id);

        if (! $subscription) {
            return [false, 'There is no such subscription of yours.'];
        }

        $nothing = [false, "{$subscription->number} may not be cancelled here."];

        if (! $this->asks->cancellable($workspace, $subscription, $this->settings->forWorkspace($workspace))) {
            return $nothing;
        }

        $reason = trim((string) $reason);
        $how    = sprintf(self::HOW, $name);

        try {
            [$subscription, $on] = $this->cancellation->scheduleByCustomer($workspace, $id, $reason !== '' ? "{$reason} - ".lcfirst($how) : $how);
        } catch (HttpResponseException) {
            // Cancelled, or no longer active, as they sent theirs.
            return $nothing;
        }

        $customer = $link->contact->name;
        $number   = $subscription->number;
        $day      = $this->day($workspace, $on);

        ActivityLogService::recordCustomer($workspace, 'updated', "{$customer} scheduled subscription {$number}'s cancellation for {$day} through the customer portal (as {$name})"
            .($reason !== '' ? ": {$reason}" : ''), $subscription, ['source' => 'customer_portal']);

        $this->tell($workspace, $subscription, CustomerSubscriptionCancellation::SCHEDULE, "subscriptions.portal_cancel:{$subscription->id}:{$on}",
            "{$customer} cancelled {$number}", "It is cancelled on {$day}: through the customer portal, by {$name}.".($reason !== '' ? " Why: {$reason}" : ''));

        return [true, "Done: {$number} is cancelled on {$day}, and not billed after it."];
    }

    /** Told to those at its location who would record it by hand - by e-mail too, as the business chose. */
    private function tell(Workspace $workspace, CustomerSubscription $subscription, string $permission, string $key, string $title, string $body): void
    {
        $this->notifier->send($workspace, $this->audience->withPermission($workspace, $permission, $subscription->location_id), new Notice(
            trigger: 'subscriptions.portal_answer',
            key: $key,
            title: $title,
            body: $body,
            link: "/subscriptions/{$subscription->id}",
            subject: $subscription,
            email: true,
        ));
    }

    private function day(Workspace $workspace, string $day): string
    {
        return date($workspace->date_format ?: 'd M Y', strtotime($day));
    }
}
