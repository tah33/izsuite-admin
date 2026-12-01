<?php

namespace App\Services\Api\Reports;

use App\Models\User\Workspace;
use App\Repositories\User\StorefrontRepository;
use App\Services\Shared\WorkspaceAccess;
use Illuminate\Support\Collection;

/**
 * What eCommerce's reports can be narrowed to (Doc 19 section 19.41 - Phase
 * J3), at the locations the user may use: the storefronts, by name.
 */
class EcommerceReportChoiceService
{
    public function __construct(
        protected StorefrontRepository $storefronts,
        protected WorkspaceAccess $access,
    ) {}

    /** @return array{storefronts: Collection} */
    public function choices(Workspace $workspace): array
    {
        return ['storefronts' => $this->storefronts->getFor($workspace, $this->access->locations())];
    }
}
