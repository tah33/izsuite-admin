<?php

namespace App\Services\Api\Reports;

use App\Models\User\Workspace;
use App\Repositories\User\MarketingOverviewRepository;
use App\Services\Shared\WorkspaceAccess;
use Illuminate\Support\Collection;

/**
 * What Marketing's reports can be narrowed to (Doc 21 section 21.35 - Phase
 * J1), at the locations the user may use, as its Overview offers them: the
 * campaigns that went out, the latest first, and the journeys with an e-mail
 * that did, by name.
 */
class MarketingReportChoiceService
{
    public function __construct(
        protected MarketingOverviewRepository $marketing,
        protected WorkspaceAccess $access,
    ) {}

    /** @return array{campaigns: Collection, journeys: Collection} */
    public function choices(Workspace $workspace): array
    {
        $locations = $this->access->locations();

        return ['campaigns' => $this->marketing->campaigns($workspace, $locations), 'journeys' => $this->marketing->journeys($workspace, $locations)];
    }
}
