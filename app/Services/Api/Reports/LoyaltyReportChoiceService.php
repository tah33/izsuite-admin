<?php

namespace App\Services\Api\Reports;

use App\Models\User\Workspace;
use App\Repositories\User\LoyaltyProgrammeRepository;
use App\Services\Shared\WorkspaceAccess;
use Illuminate\Support\Collection;

/**
 * What Loyalty's reports can be narrowed to (Doc 21 section 21.35 - Phase
 * J3a): the programmes that are or were active, seen at the locations the
 * user may use, by name - as its Overview offers them.
 */
class LoyaltyReportChoiceService
{
    public function __construct(
        protected LoyaltyProgrammeRepository $programmes,
        protected WorkspaceAccess $access,
    ) {}

    /** @return array{programmes: Collection} */
    public function choices(Workspace $workspace): array
    {
        return ['programmes' => $this->programmes->withMembers($workspace, $this->access->locations())];
    }
}
