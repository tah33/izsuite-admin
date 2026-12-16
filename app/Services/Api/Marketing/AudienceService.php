<?php

namespace App\Services\Api\Marketing;

use App\Models\User\Audience;
use App\Models\User\Contact;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\AudienceRepository;
use App\Repositories\User\ContactRepository;
use App\Repositories\User\MarketingConsentRepository;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\BusinessCalendar;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Audiences (Doc 21 section 21.8 - Phase B2a): named lists of the
 * business's contacts that campaigns go to. Static: a contact put in by
 * hand, logged on their record, one merged into another refused. Made,
 * renamed, filled and deleted under Manage Audiences; seen, with the
 * preview of who they would reach, with View Marketing - and, read only,
 * while Marketing is off. Phase B2b brings dynamic audiences.
 */
class AudienceService
{
    public function __construct(
        protected AudienceRepository $audiences,
        protected ContactRepository $contacts,
        protected MarketingConsentRepository $consents,
        protected BusinessCalendar $calendar,
    ) {}

    public function list(Workspace $workspace, array $filters): LengthAwarePaginator
    {
        return $this->audiences->list($workspace, $filters['search'] ?? null, (int) ($filters['page'] ?? 1));
    }

    public function find(Workspace $workspace, int $id): Audience
    {
        return $this->audiences->findFor($workspace, $id) ?? abort(404, 'Audience not found.');
    }

    /** A new static audience; $data is validated (see SaveAudienceRequest). */
    public function create(Workspace $workspace, User $user, array $data): Audience
    {
        $fields = $this->fields($workspace, $data);

        return DB::transaction(function () use ($workspace, $user, $fields) {
            $audience = $this->audiences->create([...$fields, 'workspace_id' => $workspace->id, 'type' => Audience::STATIC, 'created_by' => $user->id]);
            ActivityLogService::record('created', "Added audience {$audience->name}", $audience, ['source' => 'api']);

            return $this->find($workspace, $audience->id);
        });
    }

    /** Audience $id renamed or described anew. */
    public function update(Workspace $workspace, int $id, array $data): Audience
    {
        $audience = $this->find($workspace, $id);
        $before   = $audience->name;
        $fields   = $this->fields($workspace, $data, $audience->id);

        return DB::transaction(function () use ($workspace, $audience, $before, $fields) {
            $this->audiences->update($audience, $fields);

            // Logged saved unchanged too, with no fields - as a contact is.
            $what = $audience->wasChanged('name') ? "Renamed audience {$before} to {$audience->name}" : "Updated audience {$audience->name}";
            ActivityLogService::record('updated', $what, $audience, ['source' => 'api', 'fields' => array_keys(array_diff_key($audience->getChanges(), ['updated_at' => true]))]);

            return $this->find($workspace, $audience->id);
        });
    }

    /** Audience $id deleted: its contacts stay as they were. */
    public function delete(Workspace $workspace, int $id): void
    {
        $audience = $this->find($workspace, $id);

        DB::transaction(function () use ($audience) {
            $this->audiences->delete($audience);
            $count = $audience->members_count === 1 ? '1 contact was' : "{$audience->members_count} contacts were";
            ActivityLogService::record('deleted', "Deleted audience {$audience->name} ({$count} in it)", $audience, ['source' => 'api']);
        });
    }

    public function members(Workspace $workspace, int $id, array $filters): LengthAwarePaginator
    {
        return $this->audiences->members($this->find($workspace, $id), $filters['search'] ?? null, (int) ($filters['page'] ?? 1));
    }

    /** Contact $contactId put in static audience $id by $user: the audience, with its count. */
    public function addMember(Workspace $workspace, User $user, int $id, int $contactId): Audience
    {
        $audience = $this->find($workspace, $id);
        $contact  = $this->contact($workspace, $contactId, 'contact_id');

        if ($contact->isMerged()) {
            throw ValidationException::withMessages(['contact_id' => "{$contact->name} was merged into another contact: add that one."]);
        }

        return DB::transaction(function () use ($workspace, $user, $audience, $contact) {
            if (! $this->audiences->addMember($audience, $contact->id, $user->id)) {
                throw ValidationException::withMessages(['contact_id' => "{$contact->name} is in this audience already."]);
            }

            ActivityLogService::record('updated', "Added {$contact->name} to audience {$audience->name}", $contact, ['source' => 'api']);

            return $this->find($workspace, $audience->id);
        });
    }

    /** Contact $contactId taken out of static audience $id. */
    public function removeMember(Workspace $workspace, int $id, int $contactId): Audience
    {
        $audience = $this->find($workspace, $id);
        $contact  = $this->contact($workspace, $contactId);

        return DB::transaction(function () use ($workspace, $audience, $contact) {
            if (! $this->audiences->removeMember($audience, $contact->id)) {
                abort(404, 'Not in this audience.');
            }

            ActivityLogService::record('updated', "Removed {$contact->name} from audience {$audience->name}", $contact, ['source' => 'api']);

            return $this->find($workspace, $audience->id);
        });
    }

    /**
     * Who audience $id would reach (21.8's preview): how many contacts are in
     * it and how many of them are active, and on each channel how the active
     * ones stand - as the Overview counts them - with how many are eligible:
     * subscribed there, not on the suppression list, with the address it
     * needs, each address once. An estimate: a campaign checks again when it
     * is sent.
     *
     * @return array{contacts: int, active: int, channels: list<array<string, int|string>>}
     */
    public function preview(Workspace $workspace, int $id): array
    {
        $audience = $this->find($workspace, $id);
        $today    = $this->calendar->today($workspace)->toDateString();
        $among    = $this->audiences->memberIds($audience);
        $statuses = $this->consents->channelStatuses($workspace, $today, $among);
        $eligible = $this->consents->eligible($workspace, $today, $among);

        return [
            'contacts' => (int) $audience->members_count,
            'active'   => $statuses['contacts'],
            'channels' => collect($statuses['channels'])->map(fn (array $counts, string $channel) => [
                'channel'  => $channel,
                'eligible' => $eligible[$channel],
                ...$counts,
                'not_set'  => max(0, $statuses['contacts'] - array_sum($counts)),
            ])->values()->all(),
        ];
    }

    /** The name and description to save: the name trimmed, not another audience's. */
    private function fields(Workspace $workspace, array $data, ?int $except = null): array
    {
        $name = trim($data['name']);

        if ($this->audiences->nameTaken($workspace, $name, $except)) {
            throw ValidationException::withMessages(['name' => "An audience named {$name} exists already."]);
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
