<?php

namespace App\Listeners;

use App\Events\AppDeactivated;
use App\Services\Api\Marketing\MarketingCampaignSending;
use App\Services\Api\Marketing\MarketingJourneyService;
use App\Services\User\Apps\WorkspaceApps;

/**
 * Doc 21 Phase C3a (21.37): Marketing turned off pauses the business's
 * scheduled campaigns and those going out - since Phase E1, its active
 * journeys too. They are resumed by hand once it
 * is on again; its Lite edition keeps campaigns, so moving to it pauses none.
 */
class PauseMarketingCampaigns
{
    public function __construct(
        private MarketingCampaignSending $sending,
        private MarketingJourneyService $journeys,
    ) {}

    public function handle(AppDeactivated $event): void
    {
        if ($event->app->family_key !== 'marketing' || WorkspaceApps::for($event->workspace)->has('marketing')) {
            return;
        }

        $this->sending->pauseAll($event->workspace);
        // Doc 21 Phase E1: its active journeys, resumed by hand too.
        $this->journeys->pauseAll($event->workspace);
    }
}
