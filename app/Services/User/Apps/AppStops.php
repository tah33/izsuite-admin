<?php

namespace App\Services\User\Apps;

use App\Enums\Edition;
use App\Models\User\CustomerSubscriptionSetting;
use App\Models\User\Workspace;
use App\Repositories\User\AppOpenItemsRepository;
use App\Repositories\User\CustomerSubscriptionSettingRepository;
use App\Repositories\User\LoyaltyCouponRepository;
use App\Repositories\User\LoyaltyGiftCardRepository;
use App\Repositories\User\LoyaltyMembershipRepository;
use App\Repositories\User\LoyaltyProgrammeRepository;
use App\Repositories\User\LoyaltyReferralProgrammeRepository;
use App\Services\Shared\BusinessCalendar;

/**
 * What turning an app off stops doing until it is on again, said in full
 * beside what leaves the sidebar and the Reports page and what is still
 * open in it. Subscriptions acts on its own, and says so as Doc 20 section
 * 20.38 lists it (Phases J4a and J5a): its active subscriptions, upcoming
 * invoices, trials, Past Due customers and service-access automations - with
 * its paused subscriptions, the customer portal and the plans sold online.
 * It has no automatic payment schedules to stop: they wait for a payment
 * gateway (20.24). Its issued invoices stay payable, through their payment
 * links too. Loyalty says what it keeps, as Doc 21 section 21.37 asks
 * (Phase F2a): its active programmes issue no points, and its members keep
 * their balances, to be seen, with no point earned, adjusted or expired
 * until it is on again - and (Phase J5a) its coupons and gift cards, none
 * used meanwhile. Marketing's scheduled campaigns and active journeys are
 * paused, to be resumed by hand, and its feedback links take no answers
 * (Phase J5a). 21.37 lists its provider connections too: a business has none
 * of its own - izSuite's mail service sends its e-mails - so none is said
 * until Integrations bring them. Point of Sale, eCommerce, CRM and the full
 * Sales app say what is open to others or done on its own (Doc 13 section
 * 8): registers, storefronts and their carts, reminders and lead scores, and
 * the quotations customers answer by their links. Purchases and Expenses do
 * nothing unasked.
 *
 * Turned on again, Subscriptions' schedule catches up: the billing periods
 * that fell due meanwhile are invoiced late, by the catch-up rule Settings
 * set. AppResumes says what each does then.
 */
class AppStops
{
    /** How far ahead its upcoming invoices are counted. */
    private const UPCOMING_DAYS = 30;

    public function __construct(
        private AppOpenItemsRepository $items,
        private CustomerSubscriptionSettingRepository $settings,
        private BusinessCalendar $calendar,
        private LoyaltyProgrammeRepository $loyaltyProgrammes,
        private LoyaltyMembershipRepository $loyaltyMembers,
        private LoyaltyReferralProgrammeRepository $referralProgrammes,
        private LoyaltyCouponRepository $loyaltyCoupons,
        private LoyaltyGiftCardRepository $giftCards,
    ) {}

    /**
     * What $workspace's $family, on at $edition, stops as it goes off - or
     * back to $remaining: only what that one does not do.
     *
     * @return list<string>
     */
    public function for(Workspace $workspace, string $family, Edition $edition, ?Edition $remaining = null): array
    {
        return match ($family) {
            'subscriptions' => $this->subscriptions($workspace),
            'loyalty'       => $this->loyalty($workspace),
            'marketing'     => $this->marketing($workspace),
            'pos'           => $this->pos($workspace),
            'ecommerce'     => $this->ecommerce($workspace),
            'crm'           => $this->crm($workspace),
            'sales'         => $edition === Edition::Full ? $this->fullSales($workspace) : [],
            default         => [],
        };
    }

    /** @return list<string> */
    private function pos(Workspace $workspace): array
    {
        $registers = $this->items->registersInUse($workspace);

        return $registers > 0 ? ["Registers in use: {$registers}. None can be opened, and nothing sold at them, until it is on again."] : [];
    }

    /** @return list<string> */
    private function ecommerce(Workspace $workspace): array
    {
        $at = $this->items->ecommerceAtWork($workspace);

        return array_values(array_filter([
            $at['live'] > 0 ? "Live storefronts: {$at['live']}. Visitors find them closed until it is on again: no order is placed, and customers cannot open their accounts and orders there." : null,
            $at['carts'] > 0 ? "Carts in use: {$at['carts']}. They are kept until their days are over; none is marked abandoned until it is on again." : null,
        ]));
    }

    /** @return list<string> */
    private function crm(Workspace $workspace): array
    {
        $at = $this->items->crmAtWork($workspace);

        return array_values(array_filter([
            $at['reminders'] > 0 ? "Reminders of planned activities: {$at['reminders']}. None is sent until it is on again, and one whose time passes meanwhile is not sent later." : null,
            $at['rules'] > 0 ? 'Lead scores: they stay as they are until it is on again.' : null,
        ]));
    }

    /** @return list<string> */
    private function fullSales(Workspace $workspace): array
    {
        $quotations = $this->items->quotationsAwaitingAnswer($workspace, $this->calendar->today($workspace)->toDateString());

        return $quotations > 0
            ? ["Quotations waiting for an answer: {$quotations}. Customers can still read them by their links; accepting or rejecting them there stops until it is on again."]
            : [];
    }

    /** @return list<string> */
    private function marketing(Workspace $workspace): array
    {
        $at = $this->items->marketingAtWork($workspace);

        return array_values(array_filter([
            $at['scheduled'] > 0 ? "Scheduled campaigns: {$at['scheduled']}. They are paused: once it is on again, resume or cancel each yourself." : null,
            $at['sending'] > 0 ? "Campaigns going out: {$at['sending']}. They are paused too, and the contacts not reached yet wait." : null,
            $at['journeys'] > 0
                ? "Active journeys: {$at['journeys']}".($at['on_their_way'] > 0 ? ', with '.$this->some($at['on_their_way'], 'customer').' on their way' : '').'. They are paused: once it is on again, resume each yourself. What happens meanwhile starts none.'
                : null,
            $at['links'] > 0 ? "Feedback links: {$at['links']}. They take no answers until it is on again; the requests already sent still do." : null,
        ]));
    }

    /** @return list<string> */
    private function loyalty(Workspace $workspace): array
    {
        $today      = $this->calendar->today($workspace)->toDateString();
        $programmes = $this->loyaltyProgrammes->activeCount($workspace);
        // Doc 21 Phase H3a: its active referral programmes.
        $referrals  = $this->referralProgrammes->activeCount($workspace);
        $standing   = $this->loyaltyMembers->standing($workspace);
        // Doc 21 Phase J5a: its coupons - with the codes given to one customer each - and its gift cards.
        $coupons    = $this->loyaltyCoupons->standingCount($workspace, $today);
        $codes      = $this->loyaltyCoupons->givenCount($workspace, $today);
        $cards      = $this->giftCards->spendableCount($workspace, $today);

        return array_values(array_filter([
            $programmes > 0 ? "Active programmes: {$programmes}. They issue no points - for sales, joining or birthdays - until it is on again." : null,
            $referrals > 0 ? "Active referral programmes: {$referrals}. They take no referrals until it is on again; those taken wait." : null,
            $coupons > 0 ? "Active and scheduled coupons: {$coupons}. None can be used until it is on again." : null,
            $codes > 0 ? "Codes given to one customer each, not used yet: {$codes}. None can be used until it is on again; their last days stay as they are." : null,
            $cards > 0 ? "Gift cards with a balance: {$cards}. None can be sold or spent until it is on again; their balances are kept." : null,
            $standing['members'] > 0
                ? 'Members: '.$standing['members'].', holding '.number_format($standing['available']).' points available and '.number_format($standing['pending']).' pending. Their balances are kept, and can still be seen; no points are earned, adjusted or redeemed, and none expire, until it is on again. Crediting or voiding a sale still takes back the points it gave, and gives back those spent on it.'
                : null,
        ]));
    }

    /** @return list<string> */
    private function subscriptions(Workspace $workspace): array
    {
        $today    = $this->calendar->today($workspace);
        $at       = $this->items->subscriptionsAtWork($workspace, $today->toDateString(), $today->addDays(self::UPCOMING_DAYS + 1)->toDateString());
        $settings = $this->settings->forWorkspace($workspace);
        $late     = $settings->missed_invoices === CustomerSubscriptionSetting::MISSED_DRAFT ? 'as drafts to review' : "as each subscription's invoices are sent";
        $upcoming = $at['upcoming'] > 0 ? "{$at['upcoming']} in the next ".self::UPCOMING_DAYS.' days, not made while it is off.' : 'none in the next '.self::UPCOMING_DAYS.' days.';

        return array_values(array_filter([
            $at['active'] > 0 ? "Active subscriptions: {$at['active']}. Their renewals, plan changes and cancellations falling due wait until it is on again." : null,
            $at['active'] + $at['paused'] > 0
                ? "Upcoming invoices: {$upcoming} Turned on again, the periods that fell due meanwhile are invoiced late, {$late}, as Settings → Customer Subscriptions says."
                : null,
            $at['trials'] > 0 ? "Trials: {$at['trials']}. One that ends meanwhile turns into a paid subscription, or ends, once it is on again." : null,
            $at['paused'] > 0 ? "Paused subscriptions: {$at['paused']}. None resumes on its day until it is on again." : null,
            $at['past_due'] > 0 ? "Past-due customers: {$at['past_due']}. Until it is on again no payment reminder is sent and no subscription is marked Past Due; paying meanwhile still clears it." : null,
            $at['active'] + $at['paused'] + $at['past_due'] > 0 ? $this->access($settings) : null,
            $at['portal'] > 0 ? 'Customer portal: '.$this->some($at['portal'], 'customer').' with a link. It is closed until it is on again.' : null,
            $at['online'] > 0 ? "Plans sold online: {$at['online']}. None can be bought until it is on again, and an order for one is confirmed once it is." : null,
        ]));
    }

    /** Its service-access automations (20.27): a Past Due subscription suspended, then cancelled, after the days Settings give - none set, or no subscription for them to act on, none said. */
    private function access(CustomerSubscriptionSetting $settings): ?string
    {
        $suspend = $settings->suspend_after_days;
        $cancel  = $settings->cancel_after_days;

        return match (true) {
            $suspend !== null && $cancel !== null => 'Service-access automations: suspending a Past Due subscription after '.$this->some($suspend, 'day')." unpaid and cancelling it after {$cancel} stop until it is on again; paying still lifts a suspension.",
            $suspend !== null                     => 'Service-access automations: suspending a Past Due subscription after '.$this->some($suspend, 'day').' unpaid stops until it is on again; paying still lifts a suspension.',
            $cancel !== null                      => 'Service-access automations: cancelling a Past Due subscription after '.$this->some($cancel, 'day').' unpaid stops until it is on again.',
            default                               => null,
        };
    }

    private function some(int $count, string $noun): string
    {
        return $count.' '.$noun.($count === 1 ? '' : 's');
    }
}
