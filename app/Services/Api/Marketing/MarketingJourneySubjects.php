<?php

namespace App\Services\Api\Marketing;

use App\Models\User\CustomerSubscription;
use App\Models\User\EcommerceCart;
use App\Models\User\MarketingJourney;
use App\Models\User\MarketingJourneyEnrolment;
use App\Models\User\Workspace;
use App\Repositories\User\MarketingJourneyEnrolmentRepository;
use App\Services\Api\Ecommerce\EcommerceCartRecovery;
use App\Services\Documents\DocumentFormat;
use Illuminate\Support\Collection;

/**
 * Doc 21 Phase E3a: what a journey's event was about, for a trigger of
 * another app's - an abandoned cart, or a subscription. Each of its e-mails
 * shows it after the message, as the footer is shown: the cart's products,
 * total and a link back to it; the subscription's plan, its trial's end or
 * renewal, and its amount. Once it is gone - the cart ordered or expired,
 * the subscription ended or its cancellation scheduled - the contact leaves.
 */
class MarketingJourneySubjects
{
    public function __construct(
        protected MarketingJourneyEnrolmentRepository $enrolments,
        protected EcommerceCartRecovery $recovery,
    ) {}

    /** Why $enrolment's contact leaves $journey, what it was about being gone - if they do. */
    public function leaving(MarketingJourney $journey, MarketingJourneyEnrolment $enrolment): ?string
    {
        if ($enrolment->subject_id === null) {
            return null;
        }

        if ($journey->trigger === MarketingJourney::ABANDONED_CART) {
            $cart = $this->enrolments->cart($journey->workspace_id, $enrolment->subject_id);

            return match (true) {
                $cart?->status === EcommerceCart::CONVERTED => MarketingJourneyEnrolment::CART_ORDERED,
                ! $this->open($cart)                        => MarketingJourneyEnrolment::CART_EXPIRED,
                default                                     => null,
            };
        }

        $subscription = $this->enrolments->subscription($journey->workspace_id, $enrolment->subject_id);

        return $subscription === null || $subscription->hasEnded() || $subscription->isCancelling() ? MarketingJourneyEnrolment::SUBSCRIPTION_ENDED : null;
    }

    /** What $enrolment's e-mail shows after its message, as HTML: its cart or its subscription - nothing for other triggers, or once it is gone. */
    public function block(Workspace $workspace, MarketingJourney $journey, MarketingJourneyEnrolment $enrolment): string
    {
        if ($enrolment->subject_id === null) {
            return '';
        }

        $format = new DocumentFormat($workspace->date_format ?? 'd M Y', $workspace->number_format ?? 'comma_dot');

        if ($journey->trigger === MarketingJourney::ABANDONED_CART) {
            $cart = $this->enrolments->cart($journey->workspace_id, $enrolment->subject_id, true);

            return $this->open($cart) ? view('emails.marketing-journey-subject', [
                'cart'         => [...$this->recovery->summary($cart, $format), 'link' => EcommerceCartRecovery::journeyLink($cart)],
                'subscription' => null,
            ])->render() : '';
        }

        $subscription = $this->enrolments->subscription($journey->workspace_id, $enrolment->subject_id);

        return $subscription ? view('emails.marketing-journey-subject', ['cart' => null, 'subscription' => $this->shown($subscription, $format)])->render() : '';
    }

    /** $journey's $enrolments, each given what its event was about as its contacts are listed with it: none for other triggers. */
    public function describe(MarketingJourney $journey, Collection $enrolments): void
    {
        $ids   = $enrolments->pluck('subject_id')->filter()->unique()->values()->all();
        $carts = $journey->trigger === MarketingJourney::ABANDONED_CART;
        // Only other apps' triggers keep what their events were about: a cart, else a subscription.
        $found = match (true) {
            $ids === [] => collect(),
            $carts      => $this->enrolments->cartsListed($journey->workspace_id, $ids),
            default     => $this->enrolments->subscriptionsListed($journey->workspace_id, $ids),
        };
        $format = new DocumentFormat($journey->workspace->date_format ?? 'd M Y', $journey->workspace->number_format ?? 'comma_dot');

        foreach ($enrolments as $enrolment) {
            $subject = $enrolment->subject_id === null ? null : $found->get($enrolment->subject_id);

            $enrolment->setRelation('subject', match (true) {
                $subject === null => null,
                $carts            => ['type' => 'cart', 'id' => $subject->id, 'label' => 'Cart of '.$format->money((string) $subject->grand_total, $subject->currency)],
                default           => ['type' => 'subscription', 'id' => $subject->id, 'label' => $subject->number],
            });
        }
    }

    /** Whether $cart is one its customer can still come back to: active or abandoned, its days not over. */
    private function open(?EcommerceCart $cart): bool
    {
        return $cart !== null && in_array($cart->status, EcommerceCart::OPEN, true) && ! $cart->expires_at?->isPast();
    }

    /** What an e-mail shows of $subscription, by label: its number and plan, its trial's end or its term's, and what each period comes to. */
    private function shown(CustomerSubscription $subscription, DocumentFormat $format): array
    {
        $count = (int) $subscription->interval_count;
        $every = $count === 1 ? "each {$subscription->interval_unit}" : "every {$count} {$subscription->interval_unit}s";
        $term  = $subscription->hasTerm() && $subscription->renews_on !== null && in_array($subscription->status, [CustomerSubscription::ACTIVE, CustomerSubscription::PAUSED], true);

        return array_filter([
            'Subscription' => $subscription->number,
            'Plan'         => $subscription->plan?->name,
            'Trial ends'   => $subscription->status === CustomerSubscription::TRIALING ? $format->date($subscription->trial_end_date?->toDateString()) : null,
            'Renews on'    => $term && $subscription->renews() ? $format->date($subscription->renews_on->toDateString()) : null,
            'Term ends'    => $term && ! $subscription->renews() ? $format->date($subscription->renews_on->toDateString()) : null,
            'Amount'       => $format->money((string) $subscription->amount, $subscription->currency)." {$every}, before tax",
        ], 'filled');
    }
}
