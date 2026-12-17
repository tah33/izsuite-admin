<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One of the business's own fields on its contacts for marketing (Doc 21
 * Phase B3b, Settings' Audience fields): its name, type - a choice with its
 * options - whether it is a sensitive personal characteristic and the lawful
 * basis for using it, and whether it is still asked. Each contact's value is
 * a ContactAudienceValue.
 */
class AudienceField extends Model
{
    public const TYPES = ['text', 'number', 'date', 'choice', 'yes_no'];

    public const MAX_NAME = 100;

    public const MAX_FIELDS = 30;

    public const MAX_OPTIONS = 50;

    public const MAX_LAWFUL_BASIS = 500;

    /** The longest text a contact's value may be. */
    public const TEXT_LENGTH = 255;

    protected $fillable = [
        'workspace_id',
        'name',
        'type',
        'options',
        'is_sensitive',
        'lawful_basis',
        'is_active',
        'position',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'options'      => 'array',
            'is_sensitive' => 'boolean',
            'is_active'    => 'boolean',
            'position'     => 'integer',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function values(): HasMany
    {
        return $this->hasMany(ContactAudienceValue::class);
    }
}
