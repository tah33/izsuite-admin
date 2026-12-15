<?php

namespace App\Services\Api\Reports;

use App\Models\User\Workspace;
use App\Repositories\User\SubscriptionReportRepository;
use Illuminate\Support\Collection;

/** What Subscriptions' reports can be narrowed to (Doc 20 section 20.35 - Phase J1): the business's plans, by name. */
class SubscriptionReportChoiceService
{
    public function __construct(
        protected SubscriptionReportRepository $reports,
    ) {}

    /** @return array{plans: Collection} */
    public function choices(Workspace $workspace): array
    {
        return ['plans' => $this->reports->plans($workspace)];
    }
}
