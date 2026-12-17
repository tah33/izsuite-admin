<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An e-mail template (Doc 21 section 21.14, Phase C1a): what a campaign
 * sends. Its name, status, language first written in and sender - the name
 * and reply-to address, empty for Marketing's own - are the template's; each
 * of its languages has its subject, message and the fallbacks for its
 * variables, every change saved as a new version (MarketingTemplateVersion).
 * A campaign takes an active one; a draft is being written, an inactive one
 * is kept but not offered. SMS, messaging and push templates - with their
 * provider's approval - come with those channels.
 *
 * @property int $id
 * @property int $workspace_id
 * @property string $name
 * @property string $channel
 * @property string $status
 * @property string $default_language
 * @property ?string $sender_name
 * @property ?string $reply_to
 * @property ?int $created_by
 * @property ?int $updated_by
 */
class MarketingTemplate extends Model
{
    public const MAX_NAME = 100;

    public const MAX_SENDER = 100;

    public const EMAIL = 'email';

    public const CHANNELS = [self::EMAIL];

    public const DRAFT = 'draft';

    public const ACTIVE = 'active';

    public const INACTIVE = 'inactive';

    public const STATUSES = [self::DRAFT, self::ACTIVE, self::INACTIVE];

    public const STATUS_NAMES = [self::DRAFT => 'Draft', self::ACTIVE => 'Active', self::INACTIVE => 'Inactive'];

    protected $fillable = [
        'workspace_id',
        'name',
        'channel',
        'status',
        'default_language',
        'sender_name',
        'reply_to',
        'created_by',
        'updated_by',
    ];

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function versions(): HasMany
    {
        return $this->hasMany(MarketingTemplateVersion::class, 'template_id');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
