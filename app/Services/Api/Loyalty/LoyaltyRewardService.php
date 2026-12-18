<?php

namespace App\Services\Api\Loyalty;

use App\Models\User\LoyaltyCoupon;
use App\Models\User\LoyaltyProgramme;
use App\Models\User\LoyaltyReward;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\LoyaltyRewardRepository;
use App\Services\Shared\ActivityLogService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Doc 21 Phase G4a: a loyalty programme's rewards (21.24) - listed with the
 * programme by whoever sees it; added, changed and deleted by whoever may
 * change the programme, until it ends. Fifty at most, each of a name of its
 * own. A code is taken where the programme redeems points among Sales, the
 * Point of Sale and the Online Store - free shipping at the Online Store
 * alone; a benefit anywhere. One a member redeemed is made inactive rather
 * than deleted.
 */
class LoyaltyRewardService
{
    public function __construct(
        protected LoyaltyRewardRepository $rewards,
        protected LoyaltyProgrammeService $programmes,
        protected LoyaltyProgrammeParts $parts,
    ) {}

    /** Programme $id's rewards, the fewest points first. */
    public function list(Workspace $workspace, int $programmeId): Collection
    {
        return $this->rewards->ofProgramme($this->programmes->find($workspace, $programmeId));
    }

    public function create(Workspace $workspace, User $user, int $programmeId, array $data): LoyaltyReward
    {
        $programme = $this->programmes->forChange($workspace, $programmeId);

        if ($this->rewards->count($programme) >= LoyaltyReward::MAX_REWARDS) {
            throw ValidationException::withMessages(['name' => 'A programme offers '.LoyaltyReward::MAX_REWARDS.' rewards at most.']);
        }

        $fields = $this->fields($workspace, $programme, $data, null);

        return DB::transaction(function () use ($workspace, $user, $programme, $fields) {
            $reward = $this->rewards->create([...$fields, 'workspace_id' => $workspace->id, 'programme_id' => $programme->id, 'created_by' => $user->id, 'updated_by' => $user->id]);

            ActivityLogService::record('created', "Added reward {$reward->name} to loyalty programme {$programme->name}", $programme, ['source' => 'api']);

            return $this->rewards->fresh($reward);
        });
    }

    public function update(Workspace $workspace, User $user, int $id, array $data): LoyaltyReward
    {
        $reward    = $this->find($workspace, $id);
        $programme = $this->programmes->forChange($workspace, $reward->programme_id);
        $fields    = $this->fields($workspace, $programme, $data, $reward);

        return DB::transaction(function () use ($user, $programme, $reward, $fields) {
            $this->rewards->update($reward, [...$fields, 'updated_by' => $user->id]);

            ActivityLogService::record('updated', "Changed reward {$reward->name} of loyalty programme {$programme->name}", $programme, ['source' => 'api']);

            return $this->rewards->fresh($reward);
        });
    }

    /** Reward $id deleted - only one no member redeemed. */
    public function delete(Workspace $workspace, int $id): void
    {
        $reward    = $this->find($workspace, $id);
        $programme = $this->programmes->forChange($workspace, $reward->programme_id);

        if ($this->rewards->everRedeemed($reward)) {
            throw ValidationException::withMessages(['reward' => "Members redeemed {$reward->name}: make it inactive instead, and its history is kept."]);
        }

        DB::transaction(function () use ($programme, $reward) {
            $this->rewards->delete($reward);

            ActivityLogService::record('deleted', "Deleted reward {$reward->name} of loyalty programme {$programme->name}", $programme, ['source' => 'api']);
        });
    }

    /** Where $programme's codes are taken: those of its channels that take coupons. */
    public static function codeChannels(LoyaltyProgramme $programme): array
    {
        return array_values(array_intersect($programme->channels ?? [], array_keys(LoyaltyCoupon::CHANNELS)));
    }

    private function find(Workspace $workspace, int $id): LoyaltyReward
    {
        return $this->rewards->findFor($workspace, $id) ?? abort(404, 'Loyalty reward not found.');
    }

    /** $data's fields for a reward of $programme - $reward, or a new one. */
    private function fields(Workspace $workspace, LoyaltyProgramme $programme, array $data, ?LoyaltyReward $reward): array
    {
        $name = trim($data['name']);
        $kind = $data['kind'];

        if ($this->rewards->nameTaken($programme, $name, $reward?->id)) {
            throw ValidationException::withMessages(['name' => 'This programme offers a reward of that name already.']);
        }

        $channels = self::codeChannels($programme);

        if ($kind !== LoyaltyReward::BENEFIT && $channels === []) {
            throw ValidationException::withMessages(['kind' => 'Its code is taken in Sales, at the Point of Sale or at the Online Store: the programme redeems points at none of them. Give a benefit instead.']);
        }

        if ($kind === LoyaltyReward::FREE_SHIPPING && ! in_array('store', $channels, true)) {
            throw ValidationException::withMessages(['kind' => 'Free shipping is taken at the Online Store: the programme redeems points there first.']);
        }

        $coded = $kind !== LoyaltyReward::BENEFIT;

        return [
            'name'         => $name,
            'description'  => filled($data['description'] ?? null) ? trim($data['description']) : null,
            'points'       => (int) $data['points'],
            'kind'         => $kind,
            'value'        => in_array($kind, [LoyaltyReward::PERCENTAGE, LoyaltyReward::AMOUNT], true) ? $data['value'] : null,
            'max_discount' => $kind === LoyaltyReward::PERCENTAGE ? ($data['max_discount'] ?? null) : null,
            'item_id'      => $kind === LoyaltyReward::FREE_ITEM ? $this->item($workspace, (int) $data['item_id']) : null,
            'minimum'      => $coded ? ($data['minimum'] ?? null) : null,
            'valid_days'   => $coded ? ($data['valid_days'] ?? null) : null,
            'status'       => $data['status'],
        ];
    }

    /** $id, one of the business's items. */
    private function item(Workspace $workspace, int $id): int
    {
        try {
            return $this->parts->subjects($workspace, [['item_id' => $id]], 'item_id')[0]['item_id'];
        } catch (ValidationException) {
            throw ValidationException::withMessages(['item_id' => 'Choose one of your items.']);
        }
    }
}
