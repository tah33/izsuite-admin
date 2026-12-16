<?php

namespace App\Services\User\Apps;

use App\Models\User\CustomerSubscriptionSetting;
use App\Models\User\Workspace;
use App\Repositories\User\AppOpenItemsRepository;
use App\Repositories\User\CustomerSubscriptionSettingRepository;

/**
 * What turning an app off stops doing until it is on again (Doc 20 section
 * 20.38 - Phase J4a), said in full beside what leaves the sidebar and the
 * Reports page and what is still open in it. Subscriptions acts on its own -
 * its schedule, the customer portal, plans sold online, the payment links
 * of its invoices - and says so; the other apps do nothing unasked.
 *
 * Turned on again, its schedule catches up: the billing periods that fell
 * due meanwhile are invoiced late, as missed ones are (the default: billed,
 * not skipped - for the user to confirm).
 */
class AppStops
{
    public function __construct(
        private AppOpenItemsRepository $items,
        private CustomerSubscriptionSettingRepository $settings,
    ) {}

    /** @return list<string> */
    public function for(Workspace $workspace, string $family): array
    {
        return $family === 'subscriptions' ? $this->subscriptions($workspace) : [];
    }

    /** @return list<string> */
    private function subscriptions(Workspace $workspace): array
    {
        $at     = $this->items->subscriptionsAtWork($workspace, WorkspaceApps::for($workspace)->row('subscriptions')?->app_id);
        $drafts = $this->settings->forWorkspace($workspace)->missed_invoices === CustomerSubscriptionSetting::MISSED_DRAFT;

        return array_values(array_filter([
            $at['running'] > 0
                ? 'The schedule, for '.$this->some($at['running'], 'running subscription').': invoices on their days, payment reminders and Past Due steps, and the trials, pauses, changes, renewals and cancellations falling due. '
                    .'Turned on again, it catches up: the periods that fell due meanwhile are invoiced late, '.($drafts ? 'as drafts to review' : "as each subscription's invoices are sent").', as Settings → Customer Subscriptions says.'
                : null,
            $at['portal'] > 0 ? 'The customer portal, for '.$this->some($at['portal'], 'customer').' with a link.' : null,
            $at['online'] > 0 ? 'Selling '.$this->some($at['online'], 'plan').' online: an order for one is confirmed once it is on again.' : null,
            $at['unpaid'] > 0 ? 'Payments reported through the payment links of '.$this->some($at['unpaid'], 'unpaid invoice').'.' : null,
        ]));
    }

    private function some(int $count, string $noun): string
    {
        return $count.' '.$noun.($count === 1 ? '' : 's');
    }
}
