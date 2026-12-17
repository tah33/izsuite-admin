<?php

namespace App\Services\Api\Loyalty;

use App\Models\User\Contact;
use App\Models\User\LoyaltyEarningRule;
use App\Models\User\LoyaltyMembership;
use App\Models\User\LoyaltyPointEntry;
use App\Models\User\LoyaltyProgramme;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\ContactRepository;
use App\Repositories\User\CustomerGroupRepository;
use App\Repositories\User\LoyaltyMembershipRepository;
use App\Repositories\User\LoyaltyPointRepository;
use App\Repositories\User\LoyaltyProgrammeRepository;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\BusinessCalendar;
use App\Services\Shared\WorkspaceAccess;
use App\Services\User\Workspaces\WorkspaceSequence;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Doc 21 Phase F2a: loyalty members (21.21) - listed and seen with View
 * Loyalty, those of the programmes the user sees; added, suspended,
 * reactivated and closed under Manage Loyalty Members. A customer joins an
 * active or paused programme - one for some customer groups, from one of
 * them - once at a time, with its joining points while it issues points.
 * Suspended, a membership earns nothing; closed, its points lapse and it
 * changes no more - the customer may join again, as a new member. On
 * joining, they reach at once a tier they qualify for (Phase F3a).
 */
class LoyaltyMemberService
{
    public function __construct(
        protected LoyaltyMembershipRepository $memberships,
        protected LoyaltyProgrammeRepository $programmes,
        protected LoyaltyPointRepository $points,
        protected ContactRepository $contacts,
        protected CustomerGroupRepository $groups,
        protected LoyaltyLedger $ledger,
        protected WorkspaceSequence $sequence,
        protected WorkspaceAccess $access,
        protected BusinessCalendar $calendar,
        protected LoyaltyTierReview $tierReview,
    ) {}

    /** A page of the memberships the user sees; $filters are validated (see ListLoyaltyMembersRequest). */
    public function list(Workspace $workspace, array $filters): LengthAwarePaginator
    {
        return $this->memberships->list($workspace, [...$filters, 'location_ids' => $this->access->locations()], (int) ($filters['page'] ?? 1));
    }

    /**
     * The programmes the user sees that are or were active, with their status
     * (Phase F2b): the members' list is filtered by any of them, and members
     * join those active or paused.
     */
    public function options(Workspace $workspace): Collection
    {
        return $this->programmes->withMembers($workspace, $this->access->locations());
    }

    /** Membership $id, if the user sees its programme. */
    public function find(Workspace $workspace, int $id): LoyaltyMembership
    {
        return $this->memberships->findFor($workspace, $id, $this->access->locations()) ?? abort(404, 'Loyalty member not found.');
    }

    /**
     * Membership $id as its page shows it, if the user sees its programme,
     * with the soonest of its points to expire and when - none while none do.
     *
     * @return array{membership: LoyaltyMembership, next_expiry: ?array{points: int, on: string}}
     */
    public function details(Workspace $workspace, int $id): array
    {
        $membership = $this->find($workspace, $id);

        return ['membership' => $membership, 'next_expiry' => $this->points->nextExpiry($membership)];
    }

    /** A page of membership $id's ledger, the latest first. */
    public function entries(Workspace $workspace, int $id, int $page): LengthAwarePaginator
    {
        return $this->points->entries($this->find($workspace, $id), $page);
    }

    /** Customer $data['contact_id'] made a member of programme $data['programme_id'], with its joining points while it issues points. */
    public function add(Workspace $workspace, User $user, array $data): array
    {
        $programme = $this->programmes->findFor($workspace, (int) $data['programme_id'], $this->access->locations())
            ?? throw ValidationException::withMessages(['programme_id' => 'Choose one of the programmes listed.']);
        $contact = $this->customer($workspace, $programme, (int) $data['contact_id']);

        $membership = DB::transaction(function () use ($workspace, $user, $programme, $contact) {
            // Held: one membership of it at a time that is not closed.
            $current = $this->programmes->locked($programme);

            if (! in_array($current?->status, [LoyaltyProgramme::ACTIVE, LoyaltyProgramme::PAUSED], true)) {
                throw ValidationException::withMessages(['programme_id' => "Members join an active or paused programme: {$programme->name} is ".LoyaltyProgramme::STATUS_NAMES[$current?->status ?? $programme->status].'.']);
            }

            if ($existing = $this->memberships->openFor($programme, $contact)) {
                throw ValidationException::withMessages(['contact_id' => "{$contact->name} is a member already, as {$existing->number}."]);
            }

            $today      = $this->calendar->today($workspace)->toDateString();
            $membership = $this->memberships->create([
                'workspace_id' => $workspace->id,
                'programme_id' => $programme->id,
                'contact_id'   => $contact->id,
                'number'       => LoyaltyMembership::NUMBER_PREFIX.sprintf('%05d', $this->sequence->next($workspace->id, LoyaltyMembership::NUMBER_SEQUENCE)),
                'joined_on'    => $today,
                'created_by'   => $user->id,
                'updated_by'   => $user->id,
            ]);

            // As it is now, held: paused meanwhile, it gives none.
            $joining = $current->ruleOf(LoyaltyEarningRule::JOINING);

            if ($joining && $current->issuesOn($today)) {
                $this->ledger->post($membership, $today, [
                    'type'       => LoyaltyPointEntry::EARNED,
                    'rule'       => LoyaltyEarningRule::JOINING,
                    'points'     => $joining->points,
                    'expires_on' => $this->ledger->expiryFrom($today, $current->expiry_months),
                    'user_id'    => $user->id,
                    'source'     => LoyaltyPointEntry::SOURCE_API,
                ]);
            }

            $earned = $membership->available_points > 0 ? ", with {$membership->available_points} {$programme->points_name} for joining" : '';

            ActivityLogService::record('created', "Added {$contact->name} to loyalty programme {$programme->name}, as member {$membership->number}{$earned}", $membership, ['source' => 'api']);

            $this->tierReview->upgradeNow($workspace, $membership, $today);

            return $membership;
        });

        return $this->details($workspace, $membership->id);
    }

    /** Membership $id suspended: it earns nothing until it is reactivated. */
    public function suspend(Workspace $workspace, User $user, int $id, ?string $reason): array
    {
        return $this->change($workspace, $user, $id, [LoyaltyMembership::ACTIVE], 'Only an active membership is suspended.', function (LoyaltyMembership $membership) use ($user, $reason) {
            $this->memberships->update($membership, ['status' => LoyaltyMembership::SUSPENDED, 'status_reason' => $this->reason($reason), 'suspended_at' => now(), 'updated_by' => $user->id]);

            return "Suspended loyalty member {$membership->number}".$this->said($reason);
        });
    }

    /** Membership $id, suspended, active again. */
    public function reactivate(Workspace $workspace, User $user, int $id): array
    {
        return $this->change($workspace, $user, $id, [LoyaltyMembership::SUSPENDED], 'Only a suspended membership is reactivated.', function (LoyaltyMembership $membership) use ($user) {
            $this->memberships->update($membership, ['status' => LoyaltyMembership::ACTIVE, 'status_reason' => null, 'suspended_at' => null, 'updated_by' => $user->id]);

            return "Reactivated loyalty member {$membership->number}";
        });
    }

    /** Membership $id closed: its points - available and pending - lapse, and it changes no more. */
    public function close(Workspace $workspace, User $user, int $id, ?string $reason): array
    {
        return $this->change($workspace, $user, $id, [LoyaltyMembership::ACTIVE, LoyaltyMembership::SUSPENDED], 'It is closed already.', function (LoyaltyMembership $membership) use ($workspace, $user, $reason) {
            $lapsed = $membership->available_points + $membership->pending_points;

            if ($lapsed > 0) {
                $this->ledger->post($membership, $this->calendar->today($workspace)->toDateString(), [
                    'type'    => LoyaltyPointEntry::EXPIRED,
                    'points'  => -$membership->available_points,
                    'pending' => -$membership->pending_points,
                    'reason'  => 'The membership was closed'.$this->said($reason),
                    'user_id' => $user->id,
                    'source'  => LoyaltyPointEntry::SOURCE_API,
                ]);
            }

            $this->memberships->update($membership, ['status' => LoyaltyMembership::CLOSED, 'status_reason' => $this->reason($reason), 'closed_at' => now(), 'updated_by' => $user->id]);

            return "Closed loyalty member {$membership->number}".$this->said($reason).($lapsed > 0 ? "; its {$lapsed} {$membership->programme->points_name} lapsed" : '');
        });
    }

    /** Customer $id of $workspace, if one who may join $programme: active, a customer, in one of its groups where it has some. */
    private function customer(Workspace $workspace, LoyaltyProgramme $programme, int $id): Contact
    {
        $contact = $this->contacts->findFor($workspace, $id) ?? throw ValidationException::withMessages(['contact_id' => "Choose one of the business's customers."]);

        $refusal = match (true) {
            $contact->role === Contact::ROLE_SUPPLIER                  => "{$contact->name} is a supplier: choose a customer.",
            ! $contact->is_active || $contact->merged_into_id !== null => "{$contact->name} is deactivated: choose an active customer.",
            default                                                    => null,
        };

        if ($refusal === null && ! $programme->all_customers) {
            $theirs = $this->groups->ofContact($workspace, $contact->id)->pluck('id')->all();

            if (! array_intersect($theirs, $programme->groups->pluck('id')->all())) {
                $refusal = "{$programme->name} is for ".$programme->groups->sortBy('name')->pluck('name')->join(', ', ' and ')." - add {$contact->name} to one of them first.";
            }
        }

        return $refusal ? throw ValidationException::withMessages(['contact_id' => $refusal]) : $contact;
    }

    /** Membership $id, locked and in one of $from, changed by $apply - which says what it did, for the activity log. */
    private function change(Workspace $workspace, User $user, int $id, array $from, string $refusal, callable $apply): array
    {
        $membership = $this->find($workspace, $id);

        DB::transaction(function () use ($membership, $from, $refusal, $apply) {
            $current = $this->memberships->locked($membership);

            if (! in_array($current?->status, $from, true)) {
                throw ValidationException::withMessages(['status' => $refusal]);
            }

            ActivityLogService::record('updated', $apply($current), $current, ['source' => 'api']);
        });

        return $this->details($workspace, $id);
    }

    private function reason(?string $reason): ?string
    {
        return filled($reason) ? trim($reason) : null;
    }

    /** ": $reason", when one was given. */
    private function said(?string $reason): string
    {
        return filled($reason) ? ': '.trim($reason) : '';
    }
}
