<?php

namespace App\Services\Api\Marketing;

use App\Models\User\Contact;
use App\Models\User\CustomerGroup;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\ContactRepository;
use App\Repositories\User\CustomerGroupRepository;
use App\Services\Api\Sales\RefusesConflicts;
use App\Services\Shared\ActivityLogService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Customer groups (Doc 21 Phase B1), which audiences filter by (21.8):
 * named groups of the business's contacts - Wholesale, VIP - a contact in
 * any number of them. Made, renamed and deleted under Manage Audiences, a
 * contact put in or taken out from the group's page or their own; each
 * change logged, a contact's on their own record. Kept, read only, while
 * Marketing is off.
 */
class CustomerGroupService
{
    use RefusesConflicts;

    public function __construct(
        protected CustomerGroupRepository $groups,
        protected ContactRepository $contacts,
    ) {}

    public function list(Workspace $workspace, ?string $search): Collection
    {
        return $this->groups->list($workspace, $search);
    }

    public function find(Workspace $workspace, int $id): CustomerGroup
    {
        return $this->groups->findFor($workspace, $id) ?? abort(404, 'Customer group not found.');
    }

    /**
     * Doc 21 Phase K1: how many price lists, loyalty programmes, coupons,
     * audiences and journeys choose their customers by group $id. Deleted, it
     * leaves them: one that chose no other group is then for no one, never
     * for everyone.
     *
     * @return array{price_lists: int, programmes: int, coupons: int, audiences: int, journeys: int}
     */
    public function uses(Workspace $workspace, int $id): array
    {
        return $this->groups->uses($this->find($workspace, $id));
    }

    /** A new group; $data is validated (see SaveCustomerGroupRequest). */
    public function create(Workspace $workspace, User $user, array $data): CustomerGroup
    {
        $fields = $this->fields($workspace, $data);

        return DB::transaction(function () use ($workspace, $user, $fields) {
            $group = $this->groups->create([...$fields, 'workspace_id' => $workspace->id, 'created_by' => $user->id]);
            ActivityLogService::record('created', "Added customer group {$group->name}", $group, ['source' => 'api']);

            return $this->find($workspace, $group->id);
        });
    }

    /** Group $id renamed or described anew. */
    public function update(Workspace $workspace, int $id, array $data): CustomerGroup
    {
        $group  = $this->find($workspace, $id);
        $before = $group->name;
        $fields = $this->fields($workspace, $data, $group->id);

        return DB::transaction(function () use ($workspace, $group, $before, $fields) {
            $this->groups->update($group, $fields);

            // Logged saved unchanged too, with no fields - as a contact is.
            $what = $group->wasChanged('name') ? "Renamed customer group {$before} to {$group->name}" : "Updated customer group {$group->name}";
            ActivityLogService::record('updated', $what, $group, ['source' => 'api', 'fields' => array_keys(array_diff_key($group->getChanges(), ['updated_at' => true]))]);

            return $this->find($workspace, $group->id);
        });
    }

    /** Group $id deleted: its contacts stay, out of it. */
    public function delete(Workspace $workspace, int $id): void
    {
        $group = $this->find($workspace, $id);

        DB::transaction(function () use ($group) {
            $this->groups->delete($group);
            $count = $group->members_count === 1 ? '1 contact was' : "{$group->members_count} contacts were";
            ActivityLogService::record('deleted', "Deleted customer group {$group->name} ({$count} in it)", $group, ['source' => 'api']);
        });
    }

    public function members(Workspace $workspace, int $id, array $filters): LengthAwarePaginator
    {
        return $this->groups->members($this->find($workspace, $id), $filters['search'] ?? null, (int) ($filters['page'] ?? 1));
    }

    /** Contact $contactId put in group $id by $user: the group, with its count. */
    public function addMember(Workspace $workspace, User $user, int $id, int $contactId): CustomerGroup
    {
        $group   = $this->find($workspace, $id);
        $contact = $this->contact($workspace, $contactId, 'contact_id');

        if ($contact->isMerged()) {
            throw ValidationException::withMessages(['contact_id' => "{$contact->name} was merged into another contact: add that one."]);
        }

        return DB::transaction(function () use ($workspace, $user, $group, $contact) {
            if (! $this->groups->addMember($group, $contact->id, $user->id)) {
                throw ValidationException::withMessages(['contact_id' => "{$contact->name} is in this group already."]);
            }

            ActivityLogService::record('updated', "Added {$contact->name} to customer group {$group->name}", $contact, ['source' => 'api']);

            return $this->find($workspace, $group->id);
        });
    }

    /** Contact $contactId taken out of group $id. */
    public function removeMember(Workspace $workspace, int $id, int $contactId): CustomerGroup
    {
        $group   = $this->find($workspace, $id);
        $contact = $this->contact($workspace, $contactId);

        return DB::transaction(function () use ($workspace, $group, $contact) {
            if (! $this->groups->removeMember($group, $contact->id)) {
                abort(404, 'Not in this customer group.');
            }

            ActivityLogService::record('updated', "Removed {$contact->name} from customer group {$group->name}", $contact, ['source' => 'api']);

            return $this->find($workspace, $group->id);
        });
    }

    /** The groups contact $contactId is in. */
    public function ofContact(Workspace $workspace, int $contactId): Collection
    {
        return $this->groups->ofContact($workspace, $this->contact($workspace, $contactId)->id);
    }

    /**
     * Contact $contactId's groups made $groupIds - each of the business's
     * (see SaveContactGroupsRequest) - by $user: put in those it was not in,
     * taken out of the others, each logged. Its groups after.
     */
    public function setForContact(Workspace $workspace, User $user, int $contactId, array $groupIds): Collection
    {
        $contact = $this->contact($workspace, $contactId);

        if ($contact->isMerged()) {
            $this->refuse('This contact was merged into another: change that one\'s groups.');
        }

        // Each group is logged by name - none, when they are its groups already.
        ActivityLogService::skipForThisRequest();

        return DB::transaction(function () use ($workspace, $user, $contact, $groupIds) {
            $now    = $this->groups->ofContact($workspace, $contact->id);
            $wanted = $this->groups->among($workspace, $groupIds);

            foreach ($wanted->whereNotIn('id', $now->modelKeys()) as $group) {
                if ($this->groups->addMember($group, $contact->id, $user->id)) {
                    ActivityLogService::record('updated', "Added {$contact->name} to customer group {$group->name}", $contact, ['source' => 'api']);
                }
            }

            foreach ($now->whereNotIn('id', $wanted->modelKeys()) as $group) {
                if ($this->groups->removeMember($group, $contact->id)) {
                    ActivityLogService::record('updated', "Removed {$contact->name} from customer group {$group->name}", $contact, ['source' => 'api']);
                }
            }

            return $this->groups->ofContact($workspace, $contact->id);
        });
    }

    /** A group's fields, tidy, its name unique among the business's whatever its case. */
    private function fields(Workspace $workspace, array $data, ?int $except = null): array
    {
        $name = trim($data['name']);

        if ($this->groups->nameTaken($workspace, $name, $except)) {
            throw ValidationException::withMessages(['name' => "A customer group named {$name} exists already."]);
        }

        return ['name' => $name, 'description' => filled($data['description'] ?? null) ? trim($data['description']) : null];
    }

    /** Contact $id of the business - a 404, or an error on $field when it is a form's. */
    private function contact(Workspace $workspace, int $id, ?string $field = null): Contact
    {
        $contact = $this->contacts->findFor($workspace, $id);

        if ($contact === null && $field !== null) {
            throw ValidationException::withMessages([$field => 'Choose one of your contacts.']);
        }

        return $contact ?? abort(404, 'Contact not found.');
    }
}
