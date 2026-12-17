<?php

namespace App\Services\Api\Loyalty;

use App\Enums\ItemLabel;
use App\Models\User\LoyaltyProgramme;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\CustomerGroupRepository;
use App\Repositories\User\ItemLabelRepository;
use App\Repositories\User\LocationRepository;
use App\Repositories\User\LoyaltyProgrammeRepository;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\BusinessCalendar;
use App\Services\Shared\LocationAccess;
use App\Services\Shared\WorkspaceAccess;
use App\Services\User\Apps\WorkspaceApps;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Doc 21 Phase F1a: the loyalty programmes (21.20, 21.22) - listed and seen
 * with View Loyalty, those for every location or one of the user's; added,
 * changed, made active, paused, resumed, ended, archived and deleted under
 * Manage Loyalty Programmes. A programme changes until it is ended; one
 * made active is kept - ended, then archived - and a draft never active is
 * deleted. Made active or resumed, it needs its first day, a way to earn
 * points and a sales channel whose app is on, its last day not passed. The
 * scheduler ends those whose last day passed. A member who may not use
 * every location changes only those for locations of theirs alone.
 */
class LoyaltyProgrammeService
{
    private const ENDING_PER_RUN = 200;

    /** What each field holds as saved, and how it is read from the request. */
    private const FIELDS = [
        'name' => 'text', 'points_name' => 'text', 'starts_on' => 'day', 'ends_on' => 'day', 'all_locations' => 'flag', 'all_customers' => 'flag',
        'earn_points' => 'count', 'earn_per' => 'amount', 'exclude_tax' => 'flag', 'exclude_shipping' => 'flag', 'exclude_discounts' => 'flag', 'exclude_gift_cards' => 'flag',
        'return_days' => 'count', 'expiry_months' => 'count', 'redeem_points' => 'count', 'redeem_value' => 'amount', 'redeem_minimum' => 'count', 'redeem_max_percent' => 'count',
        'notify_tier_changes' => 'flag', 'terms' => 'text',
    ];

    public function __construct(
        protected LoyaltyProgrammeRepository $programmes,
        protected LoyaltyProgrammeParts $parts,
        protected LocationRepository $locations,
        protected CustomerGroupRepository $groups,
        protected ItemLabelRepository $labels,
        protected WorkspaceAccess $access,
        protected LocationAccess $locationAccess,
        protected BusinessCalendar $calendar,
    ) {}

    /** A page of the programmes the user sees; $filters are validated (see ListLoyaltyProgrammesRequest). */
    public function list(Workspace $workspace, array $filters): LengthAwarePaginator
    {
        return $this->programmes->list($workspace, [...$filters, 'location_ids' => $this->access->locations()], (int) ($filters['page'] ?? 1));
    }

    /** What a programme is made from: the user's locations, the customer groups, the sales channels whose apps are on, and the categories and brands. */
    public function options(Workspace $workspace): array
    {
        return [
            'locations'      => $this->locations->activeFor($workspace)->filter(fn ($location) => $this->access->usesLocation($location->id))->values(),
            'every_location' => $this->access->locations() === null,
            'groups'         => $this->groups->list($workspace, null),
            'channels'       => $this->channels($workspace),
            'categories'     => $this->labels->allFor($workspace, ItemLabel::Category),
            'brands'         => $workspace->brands_enabled ? $this->labels->allFor($workspace, ItemLabel::Brand) : collect(),
        ];
    }

    /** Programme $id, if the user sees it. */
    public function find(Workspace $workspace, int $id): LoyaltyProgramme
    {
        return $this->programmes->findFor($workspace, $id, $this->access->locations()) ?? abort(404, 'Loyalty programme not found.');
    }

    /** A new programme, a draft: for every location - or the user's own - every customer and every sales channel whose app is on, unless $data says. */
    public function create(Workspace $workspace, User $user, array $data): LoyaltyProgramme
    {
        $every = $this->access->locations() === null;
        $data  = [
            'all_locations' => $every && ($data['location_ids'] ?? []) === [],
            'location_ids'  => $every ? [] : array_filter([$this->locationAccess->defaultFor($workspace)]),
            'all_customers' => ($data['group_ids'] ?? []) === [],
            'channels'      => $this->channels($workspace),
            ...$data,
        ];
        $parts = $this->parts($workspace, $data, null);

        return DB::transaction(function () use ($workspace, $user, $parts) {
            $programme = $this->programmes->create([...$parts['fields'], 'workspace_id' => $workspace->id, 'status' => LoyaltyProgramme::DRAFT, 'created_by' => $user->id, 'updated_by' => $user->id]);
            $this->save($programme, $parts);

            ActivityLogService::record('created', "Added loyalty programme {$programme->name}", $programme, ['source' => 'api']);

            return $this->find($workspace, $programme->id);
        });
    }

    /** Programme $id changed - refused once ended; active or paused, it must stay able to issue points. */
    public function update(Workspace $workspace, User $user, int $id, array $data): LoyaltyProgramme
    {
        $programme = $this->changeable($workspace, $id);

        if ($programme->isClosed()) {
            throw ValidationException::withMessages(['status' => 'It is '.LoyaltyProgramme::STATUS_NAMES[$programme->status].': it is kept as it was.']);
        }

        $parts = $this->parts($workspace, $data, $programme);

        return DB::transaction(function () use ($workspace, $user, $programme, $parts) {
            $this->programmes->update($programme, [...$parts['fields'], 'updated_by' => $user->id]);
            $this->save($programme, $parts);
            $saved = $this->find($workspace, $programme->id);

            // Active or paused, it stays able to issue points: its first day, a way to earn, a channel, its last day not passed.
            if ($saved->status !== LoyaltyProgramme::DRAFT) {
                $this->ready($workspace, $saved);
            }

            ActivityLogService::record('updated', "Changed loyalty programme {$saved->name}", $saved, ['source' => 'api']);

            return $saved;
        });
    }

    /** Programme $id deleted - only a draft never active. */
    public function delete(Workspace $workspace, int $id): void
    {
        $programme = $this->changeable($workspace, $id);

        if ($programme->activated_at !== null) {
            throw ValidationException::withMessages(['status' => 'It was active: it is kept, with its history. End it, then archive it.']);
        }

        DB::transaction(function () use ($programme) {
            $this->programmes->delete($programme);

            ActivityLogService::record('deleted', "Deleted loyalty programme {$programme->name}", $programme, ['source' => 'api']);
        });
    }

    /** Draft programme $id made active - issuing points from its first day. */
    public function activate(Workspace $workspace, User $user, int $id): LoyaltyProgramme
    {
        $programme = $this->inStatus($workspace, $id, [LoyaltyProgramme::DRAFT], 'Only a draft is made active.');
        $this->ready($workspace, $programme);

        return $this->change($workspace, $user, $programme, ['status' => LoyaltyProgramme::ACTIVE, 'activated_at' => now()], "Made loyalty programme {$programme->name} active, from ".$programme->starts_on->format('j M Y'));
    }

    /** Active programme $id paused: it issues no points until resumed. */
    public function pause(Workspace $workspace, User $user, int $id): LoyaltyProgramme
    {
        $programme = $this->inStatus($workspace, $id, [LoyaltyProgramme::ACTIVE], 'Only an active programme is paused.');

        return $this->change($workspace, $user, $programme, ['status' => LoyaltyProgramme::PAUSED, 'paused_at' => now()], "Paused loyalty programme {$programme->name}: it issues no points until it is resumed");
    }

    /** Paused programme $id active again. */
    public function resume(Workspace $workspace, User $user, int $id): LoyaltyProgramme
    {
        $programme = $this->inStatus($workspace, $id, [LoyaltyProgramme::PAUSED], 'Only a paused programme is resumed.');
        $this->ready($workspace, $programme);

        return $this->change($workspace, $user, $programme, ['status' => LoyaltyProgramme::ACTIVE, 'paused_at' => null], "Resumed loyalty programme {$programme->name}");
    }

    /** Programme $id ended: it issues no more points. */
    public function end(Workspace $workspace, User $user, int $id): LoyaltyProgramme
    {
        $programme = $this->inStatus($workspace, $id, [LoyaltyProgramme::ACTIVE, LoyaltyProgramme::PAUSED], 'Only an active or paused programme is ended.');

        return $this->change($workspace, $user, $programme, ['status' => LoyaltyProgramme::ENDED, 'ended_at' => now()], "Ended loyalty programme {$programme->name}: it issues no more points");
    }

    /** Ended programme $id archived: kept, out of the list. */
    public function archive(Workspace $workspace, User $user, int $id): LoyaltyProgramme
    {
        $programme = $this->inStatus($workspace, $id, [LoyaltyProgramme::ENDED], 'End it first: only an ended programme is archived.');

        return $this->change($workspace, $user, $programme, ['status' => LoyaltyProgramme::ARCHIVED], "Archived loyalty programme {$programme->name}");
    }

    /** The scheduler: active or paused programmes whose last day passed, in their business's own today, ended - how many. */
    public function endDue(): int
    {
        $ended = 0;

        foreach ($this->programmes->endingBefore(CarbonImmutable::now('UTC')->addDay(), self::ENDING_PER_RUN) as $programme) {
            if ($programme->ends_on->toDateString() >= $this->calendar->today($programme->workspace)->toDateString()) {
                continue;
            }

            $ended += DB::transaction(function () use ($programme) {
                $current = $this->programmes->locked($programme);

                if (! in_array($current?->status, [LoyaltyProgramme::ACTIVE, LoyaltyProgramme::PAUSED], true)) {
                    return 0;
                }

                $this->programmes->update($current, ['status' => LoyaltyProgramme::ENDED, 'ended_at' => now()]);

                ActivityLogService::record('updated', "Ended loyalty programme {$current->name}: its last day, ".$current->ends_on->format('j M Y').', had passed', $current, ['source' => 'scheduler']);

                return 1;
            });
        }

        return $ended;
    }

    /** The sales channels a programme may have now: those whose apps are on. */
    private function channels(Workspace $workspace): array
    {
        $apps = WorkspaceApps::for($workspace);

        return array_values(array_filter(array_keys(LoyaltyProgramme::CHANNELS), fn (string $channel) => $apps->has(LoyaltyProgramme::CHANNEL_APPS[$channel])));
    }

    /**
     * $data's fields and parts for $programme - none for a new one: each
     * field given, its locations, customer groups, rules and exclusions where
     * given; its channels' apps on, its last day not before its first.
     */
    private function parts(Workspace $workspace, array $data, ?LoyaltyProgramme $programme): array
    {
        $fields = [];

        foreach (self::FIELDS as $key => $type) {
            if (array_key_exists($key, $data)) {
                $fields[$key] = $this->value($type, $data[$key]);
            }
        }

        if (array_key_exists('channels', $data)) {
            $fields['channels'] = array_values(array_unique($data['channels']));
            $off                = array_diff($fields['channels'], $this->channels($workspace));

            if ($off !== [] && array_diff($off, $programme?->channels ?? []) !== []) {
                $channel = reset($off);

                throw ValidationException::withMessages(['channels' => LoyaltyProgramme::CHANNELS[$channel].' needs its app: turn it on in the Apps Center first.']);
            }
        }

        $first = array_key_exists('starts_on', $fields) ? $fields['starts_on'] : $programme?->starts_on?->toDateString();
        $last  = array_key_exists('ends_on', $fields) ? $fields['ends_on'] : $programme?->ends_on?->toDateString();

        if ($first !== null && $last !== null && $last < $first) {
            throw ValidationException::withMessages(['ends_on' => 'Choose a last day on or after its first.']);
        }

        $every = $fields['all_locations'] ?? $programme?->all_locations ?? true;
        $all   = $fields['all_customers'] ?? $programme?->all_customers ?? true;

        return [
            'fields'     => $fields,
            'locations'  => array_key_exists('all_locations', $data) || array_key_exists('location_ids', $data) ? $this->parts->locations($workspace, $every, $data['location_ids'] ?? []) : null,
            'groups'     => array_key_exists('all_customers', $data) || array_key_exists('group_ids', $data) ? $this->parts->groups($workspace, $all, $data['group_ids'] ?? []) : null,
            'rules'      => array_key_exists('rules', $data) ? $this->parts->rules($workspace, $data['rules'] ?? []) : null,
            'exclusions' => array_key_exists('exclusions', $data) ? $this->parts->exclusions($workspace, $data['exclusions'] ?? []) : null,
        ];
    }

    /** $programme's locations, groups, rules and exclusions, where $parts has them. */
    private function save(LoyaltyProgramme $programme, array $parts): void
    {
        if ($parts['locations'] !== null) {
            $this->programmes->syncLocations($programme, $parts['locations']);
        }

        if ($parts['groups'] !== null) {
            $this->programmes->syncGroups($programme, $parts['groups']);
        }

        if ($parts['rules'] !== null) {
            $this->programmes->replaceRules($programme, $parts['rules']);
        }

        if ($parts['exclusions'] !== null) {
            $this->programmes->replaceExclusions($programme, $parts['exclusions']);
        }
    }

    /** A field's value as saved: text trimmed - empty, none - a day, a flag, a whole number, an amount. */
    private function value(string $type, mixed $value): mixed
    {
        if ($value === null || $value === '') {
            return $type === 'flag' ? false : null;
        }

        return match ($type) {
            'text'   => trim((string) $value) === '' ? null : trim((string) $value),
            'flag'   => (bool) $value,
            'count'  => (int) $value,
            'amount' => round((float) $value, 2),
            default  => (string) $value,
        };
    }

    /** Refused unless $programme may issue points: its first day, a way to earn, a sales channel whose app is on, its last day not passed. */
    private function ready(Workspace $workspace, LoyaltyProgramme $programme): void
    {
        $today = $this->calendar->today($workspace)->toDateString();
        $needs = array_filter([
            'starts_on'   => $programme->starts_on === null ? 'Choose the day it starts.' : null,
            'ends_on'     => $programme->ends_on !== null && $programme->ends_on->toDateString() < $today ? 'Its last day has passed: choose a later one, or none.' : null,
            'earn_points' => ! $programme->earn_points && $programme->rules->isEmpty() ? 'Say how its points are earned: for spending, or by a rule.' : null,
            'channels'    => array_intersect($programme->channels ?? [], $this->channels($workspace)) === [] ? 'Choose a sales channel whose app is on.' : null,
        ]);

        if ($needs !== []) {
            throw ValidationException::withMessages($needs);
        }
    }

    /** $programme given $fields at once - unless its status changed meanwhile. */
    private function change(Workspace $workspace, User $user, LoyaltyProgramme $programme, array $fields, string $what): LoyaltyProgramme
    {
        return DB::transaction(function () use ($workspace, $user, $programme, $fields, $what) {
            if ($this->programmes->locked($programme)?->status !== $programme->status) {
                throw ValidationException::withMessages(['status' => 'It changed meanwhile: look at it again.']);
            }

            $this->programmes->update($programme, [...$fields, 'updated_by' => $user->id]);

            ActivityLogService::record('updated', $what, $programme, ['source' => 'api']);

            return $this->find($workspace, $programme->id);
        });
    }

    /**
     * Programme $id, refused unless the user may change it: any, for a member
     * who may use every location; else one only for locations of theirs.
     */
    private function changeable(Workspace $workspace, int $id): LoyaltyProgramme
    {
        $programme = $this->find($workspace, $id);
        $theirs    = $this->access->locations();

        if ($theirs !== null && $programme->all_locations) {
            throw ValidationException::withMessages(['status' => 'It is for every location: it is changed by those who may use every one.']);
        }

        if ($theirs !== null && $programme->locations->pluck('id')->diff($theirs)->isNotEmpty()) {
            throw ValidationException::withMessages(['status' => 'It is also for locations you do not use: it is changed by those who use them all.']);
        }

        return $programme;
    }

    /** Programme $id, refused unless the user may change it, nor once ended or archived: its tiers' (Phase F3a). */
    public function forChange(Workspace $workspace, int $id): LoyaltyProgramme
    {
        $programme = $this->changeable($workspace, $id);

        return $programme->isClosed()
            ? throw ValidationException::withMessages(['status' => 'It is '.LoyaltyProgramme::STATUS_NAMES[$programme->status].': it is kept as it was.'])
            : $programme;
    }

    /** Programme $id, refused unless the user may change it and it is in one of $statuses. */
    private function inStatus(Workspace $workspace, int $id, array $statuses, string $not): LoyaltyProgramme
    {
        $programme = $this->changeable($workspace, $id);

        return in_array($programme->status, $statuses, true) ? $programme : throw ValidationException::withMessages(['status' => $not]);
    }
}
