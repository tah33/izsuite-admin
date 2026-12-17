<?php

namespace App\Repositories\User;

use App\Models\User\Audience;
use App\Models\User\Contact;
use App\Models\User\CrmLead;
use App\Models\User\Workspace;
use App\Support\AudienceFilters;
use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Audiences (Doc 21 section 21.8): the contacts put in static ones (Phase
 * B2a), and those dynamic ones' rules choose (Phase B2b) - counted as of
 * $today, the business's date, which consent depends on.
 */
class AudienceRepository
{
    private const MEMBERS = 'audience_contacts';

    public function __construct(private MarketingConsentRepository $consents, private AudienceActivityRepository $activity) {}

    /** A page of the business's audiences by name, each with how many contacts are in it - those matching $search only. */
    public function list(Workspace $workspace, ?string $search, int $page, string $today): LengthAwarePaginator
    {
        $audiences = Audience::query()
            ->where('workspace_id', $workspace->id)
            ->when(filled($search), fn ($query) => $query->where('name', 'like', '%'.addcslashes(trim($search), '%_\\').'%'))
            ->withCount('contacts as members_count')
            ->orderBy('name')
            ->orderBy('id')
            ->paginate(25, ['*'], 'page', $page);

        foreach ($audiences->items() as $audience) {
            $this->countMatching($workspace, $audience, $today);
        }

        return $audiences;
    }

    /** Audience $id of the business, with how many contacts are in it. */
    public function findFor(Workspace $workspace, int $id, string $today): ?Audience
    {
        $audience = Audience::query()->where('workspace_id', $workspace->id)->withCount('contacts as members_count')->find($id);

        return $audience === null ? null : $this->countMatching($workspace, $audience, $today);
    }

    /** Doc 21 Phase C2a: the business's audiences a campaign goes to, to choose from - by name. */
    public function choices(Workspace $workspace): Collection
    {
        return Audience::query()->where('workspace_id', $workspace->id)->orderBy('name')->orderBy('id')->get(['id', 'name', 'type']);
    }

    /** Whether another of the business's audiences has $name, whatever its case. */
    public function nameTaken(Workspace $workspace, string $name, ?int $except = null): bool
    {
        return Audience::query()
            ->where('workspace_id', $workspace->id)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except))
            ->exists();
    }

    public function create(array $data): Audience
    {
        return Audience::query()->create($data);
    }

    public function update(Audience $audience, array $data): Audience
    {
        $audience->update($data);

        return $audience;
    }

    /** The audience gone, with its list: its contacts stay as they are. */
    public function delete(Audience $audience): void
    {
        DB::table(self::MEMBERS)->where('audience_id', $audience->id)->delete();
        $audience->delete();
    }

    /**
     * A page of the audience's contacts by name - those whose name, e-mail or
     * phone has $search. A static one's: archived ones too, each with when it
     * was put in. A dynamic one's: the active contacts its rules choose now.
     */
    public function members(Workspace $workspace, Audience $audience, ?string $search, int $page, string $today): LengthAwarePaginator
    {
        $search  = filled($search) ? '%'.addcslashes(trim($search), '%_\\').'%' : null;
        $columns = ['contacts.id', 'contacts.name', 'contacts.email', 'contacts.phone', 'contacts.contact_type', 'contacts.is_active'];

        $query = $audience->isDynamic()
            ? $this->matching(Contact::query(), $workspace, $audience->filters ?? [], $today)->select([...$columns, DB::raw('NULL AS added_at')])
            : Contact::query()
                ->join(self::MEMBERS, self::MEMBERS.'.contact_id', '=', 'contacts.id')
                ->where(self::MEMBERS.'.audience_id', $audience->id)
                ->select([...$columns, self::MEMBERS.'.added_at']);

        return $query
            ->when($search, fn ($query) => $query->where(fn ($match) => $match
                ->where('contacts.name', 'like', $search)
                ->orWhere('contacts.email', 'like', $search)
                ->orWhere('contacts.phone', 'like', $search)))
            ->orderBy('contacts.name')
            ->orderBy('contacts.id')
            ->paginate(25, ['*'], 'page', $page);
    }

    /** Contact $contactId put in the audience by user $userId - false when it was in it already. */
    public function addMember(Audience $audience, int $contactId, ?int $userId): bool
    {
        return DB::table(self::MEMBERS)->insertOrIgnore([
            'audience_id' => $audience->id,
            'contact_id'  => $contactId,
            'added_by'    => $userId,
            'added_at'    => now(),
        ]) === 1;
    }

    /** Contact $contactId taken out of the audience - false when it was not in it. */
    public function removeMember(Audience $audience, int $contactId): bool
    {
        return DB::table(self::MEMBERS)->where('audience_id', $audience->id)->where('contact_id', $contactId)->delete() === 1;
    }

    /**
     * The ids of the audience's contacts, as a subquery for whereIn() - what
     * its preview counts among (MarketingConsentRepository::channelStatuses()):
     * a static one's list; a dynamic one's active contacts its rules choose.
     */
    public function memberIds(Workspace $workspace, Audience $audience, string $today): Closure|Builder
    {
        if ($audience->isDynamic()) {
            return $this->matching(DB::table('contacts'), $workspace, $audience->filters ?? [], $today)->select('contacts.id');
        }

        return fn (Builder $query) => $query->select('contact_id')->from(self::MEMBERS)->where('audience_id', $audience->id);
    }

    /** A dynamic audience's count: the contacts its rules choose now. A static one's is its list's. */
    private function countMatching(Workspace $workspace, Audience $audience, string $today): Audience
    {
        if ($audience->isDynamic()) {
            $audience->members_count = $this->matching(DB::table('contacts'), $workspace, $audience->filters ?? [], $today)->count();
            // Read, as withCount()'s is: saving the audience must not write it.
            $audience->syncOriginalAttribute('members_count');
        }

        return $audience;
    }

    /**
     * $query, of contacts, narrowed to $workspace's active contacts that
     * $filters - a dynamic audience's rules, see AudienceFilters - choose:
     * every rule set, and any of each rule's values - its tags any or all.
     * A customer group or lead source deleted since chooses no one.
     *
     * @template TQuery of Builder|EloquentBuilder
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    private function matching(Builder|EloquentBuilder $query, Workspace $workspace, array $filters, string $today): Builder|EloquentBuilder
    {
        $query->where('contacts.workspace_id', $workspace->id)->where('contacts.is_active', true)->whereNull('contacts.merged_into_id');

        if ($types = $filters['contact_types'] ?? []) {
            $query->whereIn('contacts.contact_type', $types);
        }
        // A customer is a customer, or both; a supplier likewise.
        if ($roles = $filters['roles'] ?? []) {
            $query->whereIn('contacts.role', [...$roles, Contact::ROLE_BOTH]);
        }
        if ($countries = $filters['countries'] ?? []) {
            $query->whereIn('contacts.billing_country', $countries);
        }
        if ($cities = $filters['cities'] ?? []) {
            $query->whereIn(DB::raw('LOWER(TRIM(contacts.billing_city))'), array_map(fn (string $city) => mb_strtolower(trim($city)), $cities));
        }
        if ($languages = $filters['languages'] ?? []) {
            $query->whereIn('contacts.preferred_language', $languages);
        }
        if ($tags = $filters['tags'] ?? []) {
            $boolean = ($filters['tags_match'] ?? 'any') === 'all' ? 'and' : 'or';
            $query->where(function ($match) use ($tags, $boolean) {
                foreach ($tags as $tag) {
                    $match->whereRaw($this->hasTag(), [mb_strtolower($tag)], $boolean);
                }
            });
        }
        if ($groups = $filters['customer_group_ids'] ?? []) {
            $query->whereIn('contacts.id', DB::table('customer_group_contacts')->whereIn('customer_group_id', $groups)->select('contact_id'));
        }
        // The CRM leads converted into the contact, by their source.
        if ($sources = $filters['lead_source_ids'] ?? []) {
            $query->whereIn('contacts.id', DB::table('crm_leads')
                ->where('workspace_id', $workspace->id)
                ->where('status', CrmLead::CONVERTED)
                ->whereIn('source_id', $sources)
                ->whereNotNull('contact_id')
                ->select('contact_id'));
        }
        // Not Set is every contact without one of the other statuses on the channel.
        if ($consent = $filters['consent'] ?? null) {
            if (in_array(AudienceFilters::NOT_SET, $consent['statuses'], true)) {
                $query->whereNotIn('contacts.id', $this->consents->withStatus($workspace, $today, $consent['channel'], array_values(array_diff(AudienceFilters::STATUSES, $consent['statuses']))));
            } else {
                $query->whereIn('contacts.id', $this->consents->withStatus($workspace, $today, $consent['channel'], $consent['statuses']));
            }
        }
        if ($months = $filters['birthday_months'] ?? []) {
            $query->whereIn('contacts.birthday_month', $months);
        }
        // Phase B3a: what they bought, and their subscriptions.
        $this->activity->apply($query, $workspace, $filters, $today);
        // Phase B3c: their values in the Audience fields, each condition met.
        foreach ($filters['audience_fields'] ?? [] as $condition) {
            $query->whereExists(fn (Builder $values) => $this->fieldValue($values, $condition));
        }

        return $query;
    }

    /**
     * Doc 21 Phase B3c: the contact's value in the condition's Audience field,
     * as it asks (see AudienceFieldRuleService) - text and a choice's option
     * whatever their case, a number compared as one, a date as a day.
     */
    private function fieldValue(Builder $values, array $condition): void
    {
        $values->selectRaw('1')->from('contact_audience_values as v')->whereColumn('v.contact_id', 'contacts.id')->where('v.audience_field_id', $condition['field_id']);

        if (isset($condition['value'])) {
            $values->where('v.value_text', $condition['value']);
        }
        if (isset($condition['values'])) {
            $values->whereIn(DB::raw('LOWER(v.value_text)'), array_map('mb_strtolower', $condition['values']));
        }
        // The bound number cast, as SQLite would compare it as text.
        if (isset($condition['min'])) {
            $values->whereRaw('v.value_number >= CAST(? AS DECIMAL(17,4))', [$condition['min']]);
        }
        if (isset($condition['max'])) {
            $values->whereRaw('v.value_number <= CAST(? AS DECIMAL(17,4))', [$condition['max']]);
        }
        if (isset($condition['from'])) {
            $values->whereDate('v.value_date', '>=', $condition['from']);
        }
        if (isset($condition['to'])) {
            $values->whereDate('v.value_date', '<=', $condition['to']);
        }
    }

    /**
     * Doc 21 Phase B3c: the business's dynamic audiences whose rules use
     * Audience field $fieldId, each one's name with its condition on it.
     *
     * @return Collection<int, array{name: string, condition: array<string, mixed>}>
     */
    public function usingField(Workspace $workspace, int $fieldId): Collection
    {
        return Audience::query()->where('workspace_id', $workspace->id)->where('type', Audience::DYNAMIC)->whereNotNull('filters')->orderBy('name')->get(['id', 'name', 'filters'])
            ->map(fn (Audience $audience) => ['name' => $audience->name, 'condition' => collect($audience->filters['audience_fields'] ?? [])->firstWhere('field_id', $fieldId)])
            ->filter(fn (array $use) => $use['condition'] !== null)
            ->values();
    }

    /** SQL true when contacts.tags has the tag bound - lower-cased - whatever its case. */
    private function hasTag(): string
    {
        return DB::connection()->getDriverName() === 'sqlite'
            ? 'EXISTS (SELECT 1 FROM json_each(contacts.tags) WHERE LOWER(json_each.value) = ?)'
            : 'JSON_CONTAINS(LOWER(contacts.tags), JSON_QUOTE(?))';
    }
}
