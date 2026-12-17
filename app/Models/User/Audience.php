<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * An audience (Doc 21 section 21.8): a named list of the business's
 * contacts that campaigns go to. Static (Phase B2a): its contacts put in by
 * hand, kept in audience_contacts with who put each in and when. Dynamic
 * (Phase B2b): its active contacts chosen by its rules - filters, see
 * App\Support\AudienceFilters - each time it is counted or listed.
 *
 * @property int $id
 * @property int $workspace_id
 * @property string $name
 * @property ?string $description
 * @property string $type
 * @property ?array $filters
 * @property ?int $created_by
 * @property ?int $members_count
 */
class Audience extends Model
{
    public const MAX_NAME = 100;

    public const MAX_DESCRIPTION = 500;

    public const STATIC = 'static';

    public const DYNAMIC = 'dynamic';

    public const TYPES = [self::STATIC, self::DYNAMIC];

    protected $fillable = [
        'workspace_id',
        'name',
        'description',
        'type',
        'filters',
        'created_by',
    ];

    protected $casts = [
        'filters' => 'array',
    ];

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function contacts(): BelongsToMany
    {
        return $this->belongsToMany(Contact::class, 'audience_contacts')->withPivot(['added_by', 'added_at']);
    }

    public function isDynamic(): bool
    {
        return $this->type === self::DYNAMIC;
    }
}
