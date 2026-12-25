<?php

namespace App\Services\User\Apps;

use App\Models\Frontend\Application;
use App\Models\User\Workspace;
use App\Repositories\User\AppOpenItemsRepository;
use App\Repositories\User\CustomerSubscriptionSettingRepository;
use App\Repositories\User\LoyaltyCouponRepository;
use App\Repositories\User\LoyaltyPointRepository;
use App\Repositories\User\LoyaltyProgrammeRepository;
use App\Repositories\User\PosHeldOrderRepository;
use App\Services\Shared\BusinessCalendar;
use Carbon\CarbonImmutable;

/**
 * What an app turned on again resumes, said before it is (Doc 20 section
 * 20.38 - Phase J5b). Subscriptions' schedule catches up on its next run,
 * within the hour: the billing periods that fell due while it was off are
 * listed first, to review - the subscriptions, from the day each fell due -
 * and invoiced late as its Turn on dialog chooses; its trials ended and its
 * cancellations due meanwhile take effect. Loyalty gives points again and
 * its coupons work again, while the points whose day passed meanwhile
 * expire; Marketing's campaigns and journeys stay paused, waiting to be
 * resumed by hand (Doc 21 section 21.37 - Phase J5a). Live storefronts open
 * again at once, held sales past their time expire, and CRM's reminders and
 * scores go on (Doc 13 section 8). Nothing waiting - or the app on already -
 * nothing is said; the other apps resume nothing on their own.
 */
class AppResumes
{
    /** How many of the subscriptions with billing periods missed are listed. */
    private const LISTED = 10;

    public function __construct(
        private AppOpenItemsRepository $items,
        private CustomerSubscriptionSettingRepository $settings,
        private BusinessCalendar $calendar,
        private LoyaltyProgrammeRepository $loyaltyProgrammes,
        private LoyaltyCouponRepository $loyaltyCoupons,
        private LoyaltyPointRepository $loyaltyPoints,
        private PosHeldOrderRepository $heldSales,
    ) {}

    /** @return array{resumes: list<string>, waits: list<string>, missed: list<array{subscription: string, customer: string, since: string}>, missed_count: int, catch_up: ?string} */
    public function for(Workspace $workspace, Application $app): array
    {
        $nothing = ['resumes' => [], 'waits' => [], 'missed' => [], 'missed_count' => 0, 'catch_up' => null];

        if (WorkspaceApps::for($workspace)->has($app->family_key)) {
            return $nothing;
        }

        return [...$nothing, ...match ($app->family_key) {
            'subscriptions' => $this->subscriptions($workspace),
            'marketing'     => ['waits' => $this->marketing($workspace)],
            'loyalty'       => ['resumes' => $this->loyalty($workspace)],
            'pos'           => ['resumes' => $this->pos($workspace)],
            'ecommerce'     => ['resumes' => $this->ecommerce($workspace)],
            'crm'           => ['resumes' => $this->crm($workspace)],
            default         => [],
        }];
    }

    /** @return list<string> */
    private function pos(Workspace $workspace): array
    {
        $past = $this->heldSales->pastTheirTimeIn($workspace);

        return $past > 0 ? ["Held sales whose time passed meanwhile: {$past}. Within the hour they expire."] : [];
    }

    /** @return list<string> */
    private function ecommerce(Workspace $workspace): array
    {
        $work = $this->items->ecommerceAtWork($workspace);

        return array_values(array_filter([
            $work['live'] > 0 ? "Live storefronts: {$work['live']}. They open to visitors again at once." : null,
            $work['carts'] > 0 ? "Carts in use: {$work['carts']}. Those not touched for long enough are marked abandoned within the hour." : null,
        ]));
    }

    /** @return list<string> */
    private function crm(Workspace $workspace): array
    {
        $work = $this->items->crmAtWork($workspace);

        return array_values(array_filter([
            $work['reminders'] > 0 ? "Reminders of planned activities: {$work['reminders']}. They are sent as their time comes." : null,
            $work['rules'] ? 'Lead scores: they are worked out again within the hour.' : null,
        ]));
    }

    /** @return list<string> */
    private function marketing(Workspace $workspace): array
    {
        $paused = $this->items->marketingPaused($workspace);

        return array_values(array_filter([
            $paused['campaigns'] > 0 ? "Paused campaigns: {$paused['campaigns']}. Each stays paused until you resume or cancel it, on its page; one resumed after its time goes out at once." : null,
            $paused['journeys'] > 0 ? "Paused journeys: {$paused['journeys']}. Each stays paused until you resume it, on its page; the customers on their way go on from where they were." : null,
        ]));
    }

    /** @return list<string> */
    private function loyalty(Workspace $workspace): array
    {
        $today      = $this->calendar->today($workspace)->toDateString();
        $programmes = $this->loyaltyProgrammes->activeCount($workspace);
        $coupons    = $this->loyaltyCoupons->standingCount($workspace, $today);
        $past       = $this->loyaltyPoints->pastTheirDay($workspace->id, $today);

        return array_values(array_filter([
            $programmes > 0 ? "Active programmes: {$programmes}. Sales give points again from then on; those made while it was off give none." : null,
            $coupons > 0 ? "Active and scheduled coupons: {$coupons}. They work again." : null,
            $past['points'] > 0 ? 'Points whose last day passed meanwhile: '.number_format($past['points']).', of '.$this->some($past['members'], 'member').'. Within the hour they expire.' : null,
        ]));
    }

    /** @return array{resumes: list<string>, missed: list<array{subscription: string, customer: string, since: string}>, missed_count: int, catch_up: ?string} */
    private function subscriptions(Workspace $workspace): array
    {
        $due = $this->items->subscriptionsFallenDue($workspace, $this->calendar->today($workspace)->toDateString(), self::LISTED);

        return [
            'resumes' => array_values(array_filter([
                $due['missed'] > 0
                    ? 'Billing periods missed while it was off: '.$this->some($due['missed'], 'subscription').', from '.CarbonImmutable::parse($due['since'])->format('j M Y').'. '
                        .'Within the hour they are invoiced late; the Missed and Failed Invoicing report lists them.'
                    : null,
                $due['trials'] > 0 ? "Trials ended meanwhile: {$due['trials']}. Within the hour each becomes a paid subscription, or ends." : null,
                $due['cancellations'] > 0 ? "Cancellations due meanwhile: {$due['cancellations']}. Within the hour they take effect." : null,
            ])),
            'missed'       => $due['listed'],
            'missed_count' => $due['missed'],
            'catch_up'     => $due['missed'] > 0 ? $this->settings->forWorkspace($workspace)->missed_invoices : null,
        ];
    }

    private function some(int $count, string $noun): string
    {
        return $count.' '.$noun.($count === 1 ? '' : 's');
    }
}
