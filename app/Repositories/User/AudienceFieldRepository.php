<?php

namespace App\Repositories\User;

use App\Models\User\AudienceField;
use App\Models\User\ContactAudienceValue;
use App\Models\User\Workspace;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Doc 21 Phase B3b: the business's Audience fields, in their order, and its
 * contacts' values in them.
 */
class AudienceFieldRepository
{
    /** Every field of the business, in its order, with how many contacts have a value in each. */
    public function getFor(Workspace $workspace): Collection
    {
        return AudienceField::query()->where('workspace_id', $workspace->id)->withCount('values')->orderBy('position')->orderBy('id')->get();
    }

    /** The fields still asked, in their order. */
    public function active(Workspace $workspace): Collection
    {
        return AudienceField::query()->where('workspace_id', $workspace->id)->where('is_active', true)->orderBy('position')->orderBy('id')->get();
    }

    /** Doc 21 Phase B3c: the business's fields among $ids. */
    public function ofIds(Workspace $workspace, array $ids): Collection
    {
        return AudienceField::query()->where('workspace_id', $workspace->id)->whereIn('id', array_values(array_unique($ids)))->get();
    }

    /** Doc 21 Phase B3c: every field of the business, in its order, as a dynamic audience's rules pick from them - one switched off too. */
    public function forRules(Workspace $workspace): Collection
    {
        return AudienceField::query()->where('workspace_id', $workspace->id)->orderBy('position')->orderBy('id')->get(['id', 'name', 'type', 'options', 'is_sensitive', 'lawful_basis', 'is_active']);
    }

    public function findFor(Workspace $workspace, int $id): ?AudienceField
    {
        return AudienceField::query()->where('workspace_id', $workspace->id)->withCount('values')->find($id);
    }

    public function count(Workspace $workspace): int
    {
        return AudienceField::query()->where('workspace_id', $workspace->id)->count();
    }

    /** Whether another of the business's fields is named $name, whatever its case. */
    public function nameTaken(Workspace $workspace, string $name, ?int $exceptId = null): bool
    {
        return AudienceField::query()
            ->where('workspace_id', $workspace->id)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->when($exceptId !== null, fn ($query) => $query->whereKeyNot($exceptId))
            ->exists();
    }

    public function create(Workspace $workspace, array $fields): AudienceField
    {
        return AudienceField::query()->create([...$fields, 'workspace_id' => $workspace->id])->loadCount('values');
    }

    public function update(AudienceField $field, array $fields): AudienceField
    {
        $field->update($fields);

        return $field->loadCount('values');
    }

    public function delete(AudienceField $field): void
    {
        $field->delete();
    }

    public function nextPosition(Workspace $workspace): int
    {
        return (int) AudienceField::query()->where('workspace_id', $workspace->id)->max('position') + 1;
    }

    /** @return list<int> */
    public function idsFor(Workspace $workspace): array
    {
        return AudienceField::query()->where('workspace_id', $workspace->id)->pluck('id')->all();
    }

    /** The business's fields put in the order of $ids, each one's place its index. */
    public function reorder(Workspace $workspace, array $ids): void
    {
        foreach (array_values($ids) as $position => $id) {
            AudienceField::query()->where('workspace_id', $workspace->id)->whereKey($id)->update(['position' => $position + 1]);
        }
    }

    public function hasValues(AudienceField $field): bool
    {
        return $field->values()->exists();
    }

    /** Contact $contactId's values in the business's fields, by field id. */
    public function valuesOf(Workspace $workspace, int $contactId): Collection
    {
        return ContactAudienceValue::query()
            ->where('contact_id', $contactId)
            ->whereIn('audience_field_id', AudienceField::query()->where('workspace_id', $workspace->id)->select('id'))
            ->get()
            ->keyBy('audience_field_id');
    }

    /** Contact $contactId's value in field $fieldId made $columns - one of value_text, value_number, value_date - by $userId. */
    public function saveValue(int $contactId, int $fieldId, array $columns, ?int $userId): void
    {
        ContactAudienceValue::query()->updateOrCreate(
            ['contact_id' => $contactId, 'audience_field_id' => $fieldId],
            ['value_text' => null, 'value_number' => null, 'value_date' => null, ...$columns, 'updated_by' => $userId],
        );
    }

    public function clearValue(int $contactId, int $fieldId): void
    {
        DB::table('contact_audience_values')->where('contact_id', $contactId)->where('audience_field_id', $fieldId)->delete();
    }
}
