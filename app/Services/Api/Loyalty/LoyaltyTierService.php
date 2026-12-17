<?php

namespace App\Services\Api\Loyalty;

use App\Models\User\LoyaltyProgramme;
use App\Models\User\LoyaltyTier;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\LoyaltyTierRepository;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\BusinessCalendar;
use App\Services\Shared\WorkspaceAccess;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Doc 21 Phase F3a: a loyalty programme's tiers (21.25) - listed with the
 * programme by whoever sees it; added, changed and deleted by whoever may
 * change the programme, until it ends. Ten at most, each at a level and of a
 * name of its own. A tier a member holds, or held, is made inactive rather
 * than deleted. Once its tiers change, its members are reviewed again within
 * the hour.
 */
class LoyaltyTierService
{
    public function __construct(
        protected LoyaltyTierRepository $tiers,
        protected LoyaltyProgrammeService $programmes,
        protected WorkspaceAccess $access,
        protected BusinessCalendar $calendar,
    ) {}

    /** Programme $id's tiers, the first level first. */
    public function list(Workspace $workspace, int $programmeId): Collection
    {
        return $this->tiers->ofProgramme($this->programmes->find($workspace, $programmeId));
    }

    public function create(Workspace $workspace, User $user, int $programmeId, array $data): LoyaltyTier
    {
        $programme = $this->programmes->forChange($workspace, $programmeId);

        if ($this->tiers->count($programme) >= LoyaltyTier::MAX_LEVEL) {
            throw ValidationException::withMessages(['level' => 'A programme has '.LoyaltyTier::MAX_LEVEL.' tiers at most.']);
        }

        $fields = $this->fields($programme, $data, null);

        return DB::transaction(function () use ($workspace, $user, $programme, $fields) {
            $tier = $this->tiers->create([...$fields, 'workspace_id' => $workspace->id, 'programme_id' => $programme->id, 'created_by' => $user->id, 'updated_by' => $user->id]);
            $this->tiers->reviewAgain($programme, $this->yesterday($workspace));

            ActivityLogService::record('created', "Added tier {$tier->name} to loyalty programme {$programme->name}", $programme, ['source' => 'api']);

            return $this->withMembers($programme, $tier);
        });
    }

    public function update(Workspace $workspace, User $user, int $id, array $data): LoyaltyTier
    {
        $tier      = $this->find($workspace, $id);
        $programme = $this->programmes->forChange($workspace, $tier->programme_id);
        $fields    = $this->fields($programme, $data, $tier);

        return DB::transaction(function () use ($workspace, $user, $programme, $tier, $fields) {
            $this->tiers->update($tier, [...$fields, 'updated_by' => $user->id]);
            $this->tiers->reviewAgain($programme, $this->yesterday($workspace));

            ActivityLogService::record('updated', "Changed tier {$tier->name} of loyalty programme {$programme->name}", $programme, ['source' => 'api']);

            return $this->withMembers($programme, $tier);
        });
    }

    /** Tier $id deleted - only one no member holds or ever held. */
    public function delete(Workspace $workspace, int $id): void
    {
        $tier      = $this->find($workspace, $id);
        $programme = $this->programmes->forChange($workspace, $tier->programme_id);

        if ($this->tiers->everHeld($tier)) {
            throw ValidationException::withMessages(['tier' => "Members hold {$tier->name}, or did: make it inactive instead, and its history is kept."]);
        }

        DB::transaction(function () use ($workspace, $programme, $tier) {
            $this->tiers->delete($tier);
            $this->tiers->reviewAgain($programme, $this->yesterday($workspace));

            ActivityLogService::record('deleted', "Deleted tier {$tier->name} of loyalty programme {$programme->name}", $programme, ['source' => 'api']);
        });
    }

    private function find(Workspace $workspace, int $id): LoyaltyTier
    {
        return $this->tiers->findFor($workspace, $id, $this->access->locations()) ?? abort(404, 'Loyalty tier not found.');
    }

    /**
     * $data's fields for a tier of $programme - $tier, or a new one: a level
     * and a name of its own; a count for purchases and subscriptions, at
     * least one subscription; no threshold or period for a user's approval,
     * and no period for subscriptions, which count those running now.
     */
    private function fields(LoyaltyProgramme $programme, array $data, ?LoyaltyTier $tier): array
    {
        $name  = trim($data['name']);
        $basis = $data['basis'];

        if ($other = $this->tiers->taken($programme, 'level', (int) $data['level'], $tier?->id)) {
            throw ValidationException::withMessages(['level' => "Level {$data['level']} is {$other->name}'s: choose another."]);
        }

        if ($this->tiers->taken($programme, 'name', $name, $tier?->id)) {
            throw ValidationException::withMessages(['name' => 'This programme has a tier of that name already.']);
        }

        $threshold = $basis === LoyaltyTier::CUSTOM ? 0 : round((float) ($data['threshold'] ?? 0), 2);

        if (in_array($basis, [LoyaltyTier::PURCHASES, LoyaltyTier::SUBSCRIPTION, LoyaltyTier::POINTS], true) && floor($threshold) != $threshold) {
            throw ValidationException::withMessages(['threshold' => 'Use a whole number.']);
        }

        if ($basis === LoyaltyTier::SUBSCRIPTION && $threshold < 1) {
            throw ValidationException::withMessages(['threshold' => 'Say how many subscriptions they keep running - one at least.']);
        }

        $measured = ! in_array($basis, [LoyaltyTier::CUSTOM, LoyaltyTier::SUBSCRIPTION], true);

        return [
            'level'         => (int) $data['level'],
            'name'          => $name,
            'basis'         => $basis,
            'threshold'     => $threshold,
            'period_months' => $measured && ! empty($data['period_months']) ? (int) $data['period_months'] : null,
            'multiplier'    => round((float) $data['multiplier'], 2),
            'upgrade'       => $data['upgrade'],
            'downgrade'     => $data['downgrade'],
            'grace_days'    => (int) ($data['grace_days'] ?? 0),
            'benefits'      => filled($data['benefits'] ?? null) ? trim($data['benefits']) : null,
            'status'        => $data['status'],
        ];
    }

    private function yesterday(Workspace $workspace): string
    {
        return $this->calendar->today($workspace)->subDay()->toDateString();
    }

    /** $tier as $programme's tiers are listed: with how many members hold it. */
    private function withMembers(LoyaltyProgramme $programme, LoyaltyTier $tier): LoyaltyTier
    {
        return $this->tiers->ofProgramme($programme)->firstWhere('id', $tier->id);
    }
}
