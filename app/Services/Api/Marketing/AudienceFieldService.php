<?php

namespace App\Services\Api\Marketing;

use App\Models\User\AudienceField;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\AudienceFieldRepository;
use App\Repositories\User\AudienceRepository;
use App\Services\Api\Sales\RefusesConflicts;
use App\Services\Shared\ActivityLogService;
use App\Support\SettingChanges;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Settings' Audience fields (Doc 21 section 21.31, Phase B3b): the business's
 * own fields on its contacts for marketing - text, a number, a date, a choice
 * or yes or no - added, changed, switched off, deleted and put in order under
 * the Marketing settings. A sensitive one notes the lawful basis for using
 * it; a dynamic audience's rule may use it only with one (Phase B3c). Once
 * contacts have values in a field its type stays, and it is switched off, not
 * deleted. One a dynamic audience's rules use (Phase B3c) keeps its type, the
 * options they name and its lawful basis, and is not deleted.
 */
class AudienceFieldService
{
    use RefusesConflicts;

    public function __construct(
        protected AudienceFieldRepository $fields,
        protected AudienceRepository $audiences,
    ) {}

    public function index(Workspace $workspace): Collection
    {
        return $this->fields->getFor($workspace);
    }

    /** A new field, last in the order; $data is validated (see SaveAudienceFieldRequest). */
    public function create(Workspace $workspace, User $user, array $data): AudienceField
    {
        if ($this->fields->count($workspace) >= AudienceField::MAX_FIELDS) {
            throw ValidationException::withMessages(['name' => 'A business has up to '.AudienceField::MAX_FIELDS.' audience fields: delete one no contact has a value in first.']);
        }

        $fields = $this->checked($workspace, $data);

        return DB::transaction(function () use ($workspace, $user, $fields) {
            $field = $this->fields->create($workspace, [...$fields, 'position' => $this->fields->nextPosition($workspace), 'created_by' => $user->id]);
            ActivityLogService::record('created', "Added the audience field \"{$field->name}\"", $field, ['source' => 'api']);

            return $field;
        });
    }

    /** Field $id changed: its type only while no contact has a value in it. */
    public function update(Workspace $workspace, int $id, array $data): AudienceField
    {
        $field  = $this->find($workspace, $id);
        $fields = $this->checked($workspace, $data, $field->id);

        if ($fields['type'] !== $field->type && $this->fields->hasValues($field)) {
            throw ValidationException::withMessages(['type' => 'Contacts have values in it, so its type stays.']);
        }

        $this->keepsRules($workspace, $field, $fields);

        return DB::transaction(function () use ($field, $fields) {
            $this->fields->update($field, $fields);
            ActivityLogService::record('updated', "Updated the audience field \"{$field->name}\"", $field, ['source' => 'api', 'changes' => SettingChanges::of($field)]);

            return $field;
        });
    }

    /** Field $id deleted - refused once a contact has a value in it, as it is switched off instead, or while a dynamic audience's rules use it (Phase B3c). */
    public function delete(Workspace $workspace, int $id): void
    {
        $field = $this->find($workspace, $id);

        if ($this->fields->hasValues($field)) {
            $this->refuse('Contacts have values in it, so it stays. Switch it off instead.');
        }

        if (($uses = $this->audiences->usingField($workspace, $field->id))->isNotEmpty()) {
            $this->refuse("Audience {$uses->first()['name']} uses it in its rules, so it stays.");
        }

        DB::transaction(function () use ($field) {
            $this->fields->delete($field);
            ActivityLogService::record('deleted', "Deleted the audience field \"{$field->name}\"", $field, ['source' => 'api']);
        });
    }

    /** The fields put in the order of $ids - every one of the business's, once each. */
    public function reorder(Workspace $workspace, array $ids): Collection
    {
        $ids = array_map('intval', $ids);
        $own = $this->fields->idsFor($workspace);

        if (count($ids) !== count($own) || array_diff($own, $ids) !== []) {
            throw ValidationException::withMessages(['ids' => 'Put every field in the order, once each.']);
        }

        return DB::transaction(function () use ($workspace, $ids) {
            $this->fields->reorder($workspace, $ids);
            ActivityLogService::record('updated', 'Changed the order of the audience fields', $workspace, ['source' => 'api']);

            return $this->fields->getFor($workspace);
        });
    }

    /**
     * Phase B3c: $fields refused where they would break the rules of a
     * dynamic audience that uses $field - its type changed, an option a rule
     * names taken away, or a sensitive one left without its lawful basis.
     */
    private function keepsRules(Workspace $workspace, AudienceField $field, array $fields): void
    {
        $uses = $this->audiences->usingField($workspace, $field->id);

        if ($uses->isEmpty()) {
            return;
        }

        $first = $uses->first()['name'];

        if ($fields['type'] !== $field->type) {
            throw ValidationException::withMessages(['type' => "Audience {$first} uses it in its rules, so its type stays."]);
        }

        if ($fields['is_sensitive'] && $fields['lawful_basis'] === null) {
            throw ValidationException::withMessages(['lawful_basis' => "Audience {$first} uses it in its rules: give the lawful basis for using it."]);
        }

        foreach ($uses as $use) {
            $gone = array_values(array_diff($use['condition']['values'] ?? [], $fields['options'] ?? []));

            if ($field->type === 'choice' && $gone !== []) {
                throw ValidationException::withMessages(['options' => "Audience {$use['name']} uses ".implode(', ', $gone).' in its rules: keep '.(count($gone) === 1 ? 'it' : 'them').', or change those rules first.']);
            }
        }
    }

    private function find(Workspace $workspace, int $id): AudienceField
    {
        return $this->fields->findFor($workspace, $id) ?? abort(404, 'There is no such audience field.');
    }

    /** $data as a field keeps it: its name the business's own whatever its case, a choice's options and no other's, a lawful basis only for a sensitive one. */
    private function checked(Workspace $workspace, array $data, ?int $exceptId = null): array
    {
        $name = trim($data['name']);

        if ($this->fields->nameTaken($workspace, $name, $exceptId)) {
            throw ValidationException::withMessages(['name' => 'Another audience field has this name.']);
        }

        $sensitive = (bool) ($data['is_sensitive'] ?? false);
        $basis     = $sensitive ? trim((string) ($data['lawful_basis'] ?? '')) : '';

        return [
            'name'         => $name,
            'type'         => $data['type'],
            'options'      => $data['type'] === 'choice' ? array_values(array_map('trim', $data['options'])) : null,
            'is_sensitive' => $sensitive,
            'lawful_basis' => $basis !== '' ? $basis : null,
            'is_active'    => (bool) ($data['is_active'] ?? true),
        ];
    }
}
