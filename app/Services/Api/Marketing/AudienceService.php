<?php

namespace App\Services\Api\Marketing;

use App\Enums\ItemLabel;
use App\Models\User\Audience;
use App\Models\User\Contact;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\AudienceFieldRepository;
use App\Repositories\User\AudienceRepository;
use App\Repositories\User\ContactRepository;
use App\Repositories\User\CrmOptionRepository;
use App\Repositories\User\CustomerGroupRepository;
use App\Repositories\User\CustomerPlanRepository;
use App\Repositories\User\ItemLabelRepository;
use App\Repositories\User\ItemRepository;
use App\Repositories\User\MarketingCampaignRepository;
use App\Repositories\User\MarketingConsentRepository;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\BusinessCalendar;
use App\Support\AudienceFilters;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Audiences (Doc 21 section 21.8): named lists of the business's contacts
 * that campaigns go to. Static (Phase B2a): a contact put in by hand, logged
 * on their record, one merged into another refused. Dynamic (Phase B2b): the
 * active contacts its rules choose each time it is counted or listed - its
 * type chosen when it is added. Made, renamed, filled, given rules and
 * deleted under Manage Audiences; seen, with the preview of who they would
 * reach, with View Marketing - and, read only, while Marketing is off.
 */
class AudienceService
{
    public function __construct(
        protected AudienceRepository $audiences,
        protected ContactRepository $contacts,
        protected MarketingConsentRepository $consents,
        protected CustomerGroupRepository $groups,
        protected CrmOptionRepository $options,
        protected BusinessCalendar $calendar,
        protected ItemRepository $items,
        protected ItemLabelRepository $labels,
        protected CustomerPlanRepository $plans,
        protected AudienceFieldRuleService $fieldRules,
        protected AudienceFieldRepository $audienceFields,
        protected MarketingCampaignRepository $campaigns,
    ) {}

    public function list(Workspace $workspace, array $filters): LengthAwarePaginator
    {
        return $this->audiences->list($workspace, $filters['search'] ?? null, (int) ($filters['page'] ?? 1), $this->today($workspace));
    }

    public function find(Workspace $workspace, int $id): Audience
    {
        $audience = $this->audiences->findFor($workspace, $id, $this->today($workspace)) ?? abort(404, 'Audience not found.');

        // Phase B3a: the items its rules name, for its page to show them by name.
        return $audience->setRelation('ruleItems', $this->items->namesOf($workspace, $audience->filters['bought_item_ids'] ?? []));
    }

    /** A new audience, static unless asked dynamic - one dynamic with its rules, if given; $data is validated (see SaveAudienceRequest). */
    public function create(Workspace $workspace, User $user, array $data): Audience
    {
        $fields  = $this->fields($workspace, $data);
        $type    = $data['type'] ?? Audience::STATIC;
        $filters = $type === Audience::DYNAMIC ? AudienceFilters::normalize($this->withFields($workspace, $data['filters'] ?? [])) : null;

        return DB::transaction(function () use ($workspace, $user, $fields, $type, $filters) {
            $audience = $this->audiences->create([
                ...$fields,
                'workspace_id' => $workspace->id,
                'type'         => $type,
                'filters'      => $filters,
                'created_by'   => $user->id,
            ]);
            ActivityLogService::record('created', "Added audience {$audience->name}", $audience, ['source' => 'api', 'type' => $type]);

            return $this->find($workspace, $audience->id);
        });
    }

    /** Audience $id renamed or described anew: its type stays. */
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

    /** Dynamic audience $id's rules saved - none choose every active contact; $filters are validated (see SaveAudienceFiltersRequest). */
    public function saveFilters(Workspace $workspace, int $id, array $filters): Audience
    {
        $audience = $this->find($workspace, $id);

        if (! $audience->isDynamic()) {
            throw ValidationException::withMessages(['filters' => 'A static audience has no rules: put its contacts in by hand.']);
        }

        $filters = $this->withFields($workspace, $filters);

        return DB::transaction(function () use ($workspace, $audience, $filters) {
            $before = $audience->filters ?? [];
            $this->audiences->update($audience, ['filters' => AudienceFilters::normalize($filters)]);

            ActivityLogService::record('updated', "Changed the rules of audience {$audience->name}", $audience, ['source' => 'api', 'before' => $before, 'after' => $audience->filters]);

            return $this->find($workspace, $audience->id);
        });
    }

    /** Audience $id deleted: its contacts stay as they were. */
    public function delete(Workspace $workspace, int $id): void
    {
        $audience = $this->find($workspace, $id);

        // Phase C2a: a campaign waiting to go out keeps its audience.
        $campaign = $this->campaigns->waitingWith($workspace, 'audience_id', $audience->id);

        if ($campaign !== null) {
            throw ValidationException::withMessages(['audience' => "Campaign {$campaign} is waiting to go out to this audience: take it back to a draft, or cancel it, first."]);
        }

        // Phase C3a: and one going out, or paused.
        $going = $this->campaigns->sendingWith($workspace, 'audience_id', $audience->id);

        if ($going !== null) {
            throw ValidationException::withMessages(['audience' => "Campaign {$going} is going out to this audience: let it finish, or stop it, first."]);
        }

        DB::transaction(function () use ($audience) {
            $this->audiences->delete($audience);
            $count = $audience->members_count === 1 ? '1 contact was' : "{$audience->members_count} contacts were";
            ActivityLogService::record('deleted', "Deleted audience {$audience->name} ({$count} in it)", $audience, ['source' => 'api']);
        });
    }

    public function members(Workspace $workspace, int $id, array $filters): LengthAwarePaginator
    {
        $today = $this->today($workspace);

        return $this->audiences->members($workspace, $this->find($workspace, $id), $filters['search'] ?? null, (int) ($filters['page'] ?? 1), $today);
    }

    /** Contact $contactId put in static audience $id by $user: the audience, with its count. */
    public function addMember(Workspace $workspace, User $user, int $id, int $contactId): Audience
    {
        $audience = $this->static($this->find($workspace, $id));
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
        $audience = $this->static($this->find($workspace, $id));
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
     * it and how many of them are active - a dynamic one's are all active -
     * and on each channel how the active ones stand - as the Overview counts
     * them - with how many are eligible: subscribed there, not on the
     * suppression list, with the address it needs, each address once. An
     * estimate: a campaign checks again when it is sent.
     *
     * @return array{contacts: int, active: int, channels: list<array<string, int|string>>}
     */
    public function preview(Workspace $workspace, int $id): array
    {
        $audience = $this->find($workspace, $id);
        $today    = $this->today($workspace);
        $among    = $this->audiences->memberIds($workspace, $audience, $today);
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

    /**
     * What a dynamic audience's rules pick from that is the business's own:
     * its customer groups and its CRM lead sources; from Phase B3a its item
     * categories and brands, its subscription plans past their draft, and its
     * base currency, which amounts spent are in; from Phase B3c its Audience
     * fields. Items are searched.
     *
     * @return array{customer_groups: Collection, lead_sources: Collection, categories: Collection, brands: Collection, plans: Collection, audience_fields: Collection, currency: string}
     */
    public function filterOptions(Workspace $workspace): array
    {
        return [
            'customer_groups' => $this->groups->list($workspace, null),
            'lead_sources'    => $this->options->ofKind($workspace, 'lead_source'),
            'categories'      => $this->labels->allFor($workspace, ItemLabel::Category),
            'brands'          => $this->labels->allFor($workspace, ItemLabel::Brand),
            'plans'           => $this->plans->listFor($workspace),
            'audience_fields' => $this->audienceFields->forRules($workspace),
            'currency'        => $workspace->base_currency,
        ];
    }

    /** Phase B3c: $filters with their conditions on the Audience fields checked and tidied. */
    private function withFields(Workspace $workspace, array $filters): array
    {
        if (! empty($filters['audience_fields'])) {
            $filters['audience_fields'] = $this->fieldRules->checked($workspace, $filters['audience_fields'], 'filters');
        }

        return $filters;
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

    /** $audience, when its contacts are put in by hand: a dynamic one's are its rules' to choose. */
    private function static(Audience $audience): Audience
    {
        if ($audience->isDynamic()) {
            throw ValidationException::withMessages(['contact_id' => 'This audience chooses its contacts by its rules: change them instead.']);
        }

        return $audience;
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

    /** The business's date, which consent is counted as of. */
    private function today(Workspace $workspace): string
    {
        return $this->calendar->today($workspace)->toDateString();
    }
}
