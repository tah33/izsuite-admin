<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One version of an e-mail template's language (Doc 21 Phase C1a): its
 * subject, its message - rich text, as App\Support\RichText::email() keeps
 * it, with variables such as {{first_name}} - and the text each variable
 * falls back on. Never changed once saved: a change is the next version, so a
 * campaign keeps the version it sent.
 *
 * @property int $id
 * @property int $template_id
 * @property string $language
 * @property int $version
 * @property string $subject
 * @property string $content
 * @property ?array $fallbacks
 * @property ?int $created_by
 */
class MarketingTemplateVersion extends Model
{
    public const UPDATED_AT = null;

    public const MAX_SUBJECT = 200;

    public const MAX_CONTENT = 100000;

    public const MAX_FALLBACK = 100;

    protected $fillable = [
        'template_id',
        'language',
        'version',
        'subject',
        'content',
        'fallbacks',
        'created_by',
    ];

    protected $casts = [
        'version'   => 'integer',
        'fallbacks' => 'array',
    ];

    public function template(): BelongsTo
    {
        return $this->belongsTo(MarketingTemplate::class, 'template_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
