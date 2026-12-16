<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * An audience (Doc 21 section 21.8 - Phase B2a): a named list of the
 * business's contacts that campaigns go to. Static: its contacts put in by
 * hand, kept in audience_contacts with who put each in and when. Phase B2b
 * brings dynamic ones, chosen by filters.
 *
 * @property int $id
 * @property int $workspace_id
 * @property string $name
 * @property ?string $description
 * @property string $type
 * @property ?int $created_by
 * @property ?int $members_count
 */
class Audience extends Model
{
    public const MAX_NAME = 100;

    public const MAX_DESCRIPTION = 500;

    public const STATIC = 'static';

    protected $fillable = [
        'workspace_id',
        'name',
        'description',
        'type',
        'created_by',
    ];

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function contacts(): BelongsToMany
    {
        return $this->belongsToMany(Contact::class, 'audience_contacts')->withPivot(['added_by', 'added_at']);
    }
}
