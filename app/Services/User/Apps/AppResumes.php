<?php

namespace App\Services\User\Apps;

use App\Models\Frontend\Application;
use App\Models\User\Workspace;
use App\Repositories\User\AppOpenItemsRepository;
use App\Repositories\User\CustomerSubscriptionSettingRepository;
use App\Services\Shared\BusinessCalendar;
use Carbon\CarbonImmutable;

/**
 * What an app turned on again resumes, said before it is (Doc 20 section
 * 20.38 - Phase J5b). Subscriptions' schedule catches up on its next run,
 * within the hour: the billing periods that fell due while it was off are
 * listed first, to review - the subscriptions, from the day each fell due -
 * and invoiced late as its Turn on dialog chooses; its trials ended and its
 * cancellations due meanwhile take effect. Nothing waiting - or the app on
 * already - nothing is said; the other apps resume nothing on their own.
 */
class AppResumes
{
    /** How many of the subscriptions with billing periods missed are listed. */
    private const LISTED = 10;

    public function __construct(
        private AppOpenItemsRepository $items,
        private CustomerSubscriptionSettingRepository $settings,
        private BusinessCalendar $calendar,
    ) {}

    /** @return array{resumes: list<string>, missed: list<array{subscription: string, customer: string, since: string}>, missed_count: int, catch_up: ?string} */
    public function for(Workspace $workspace, Application $app): array
    {
        if ($app->family_key !== 'subscriptions' || WorkspaceApps::for($workspace)->has('subscriptions')) {
            return ['resumes' => [], 'missed' => [], 'missed_count' => 0, 'catch_up' => null];
        }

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
