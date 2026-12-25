<?php

namespace App\Services\Shared;

use App\Models\User\Location;
use App\Models\User\Workspace;
use App\Repositories\User\LocationRepository;
use App\Repositories\User\RecordLocationRepository;
use App\Repositories\User\WorkspaceMemberRepository;
use App\Support\RouteRecords;
use Illuminate\Http\Request;

/**
 * Step 4 of Doc 12's access order (section 2): a member reaches a record
 * only at a location they may use (section 20), whatever their role. A
 * payment account for the whole business is anyone's, and one of several
 * locations theirs who may use one of them; an old advance or transfer at
 * no location is anyone's too. Any other record at no location is for those
 * who may use every location. And where a new transaction starts: the user's
 * default location.
 */
class LocationAccess
{
    public const REFUSED = 'This record is at a location you do not have access to.';

    public function __construct(
        protected WorkspaceAccess $access,
        protected RecordLocationRepository $records,
        protected LocationRepository $locations,
        protected WorkspaceMemberRepository $members,
    ) {}

    /**
     * Where the signed-in user's new transaction starts (Doc 12 section 20):
     * at the first of $suggested - where its accounts are, say - that is
     * active and theirs to use; else at their default location; else at the
     * Primary; else at the first they may use - none while there is none.
     */
    public function defaultFor(Workspace $workspace, ?int ...$suggested): ?int
    {
        $user   = app(Request::class)->user();
        $usable = $this->locations->getFor($workspace)->filter(fn (Location $location) => $location->is_active && $this->access->usesLocation($location->id))->keyBy('id');
        $first  = [...$suggested, $user ? $this->members->findForUser($workspace, $user)?->default_location_id : null];

        foreach (array_filter($first) as $id) {
            if ($usable->has($id)) {
                return $id;
            }
        }

        return $usable->firstWhere('is_primary', true)?->id ?? $usable->first()?->id;
    }

    /** Refuses the request's record (RouteRecords) when it is at a location the user may not use. */
    public function authorizeRoute(Request $request, Workspace $workspace): void
    {
        $record = RouteRecords::for($request);

        if ($record !== null) {
            abort_unless($this->reaches($workspace, ...$record), 403, self::REFUSED);
        }
    }

    /**
     * Whether the signed-in user may reach record $id of $kind - true for one
     * the business does not have, which its own route then cannot find.
     */
    public function reaches(Workspace $workspace, string $kind, int $id): bool
    {
        $locations = $this->access->locations();

        if ($locations === null) {
            return true;
        }

        $places = $this->records->locationsOf($workspace, $kind, $id);
        // At no location, these are anyone's: an account of the whole business, and an advance or a transfer made before each had one.
        $shared = in_array($kind, [RouteRecords::PAYMENT_ACCOUNT, RouteRecords::ACCOUNT_TRANSFER, RouteRecords::CUSTOMER_ADVANCE], true);

        return $places === null || collect($places)->every(fn (array $place) => $place === [] ? $shared : array_intersect($place, $locations) !== []);
    }
}
