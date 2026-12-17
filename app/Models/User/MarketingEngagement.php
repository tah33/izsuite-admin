<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Doc 21 Phase D1: what a recipient did with a campaign e-mail (21.16) -
 * opened it (an estimate: mail programs load or block its image on their
 * own), clicked one of its links, or unsubscribed through it. Never part of
 * a financial total.
 */
class MarketingEngagement extends Model
{
    public const OPEN = 'open';

    public const CLICK = 'click';

    public const UNSUBSCRIBE = 'unsubscribe';

    /** Phase D2a: a click on to the business's own storefront - a storefront visit. */
    public const VISIT = 'visit';

    public const TYPES = [self::OPEN, self::CLICK, self::VISIT, self::UNSUBSCRIBE];

    protected $fillable = [
        'workspace_id',
        'campaign_id',
        'message_id',
        'contact_id',
        'type',
        'url',
        'occurred_at',
    ];

    protected $casts = [
        'campaign_id' => 'integer',
        'message_id'  => 'integer',
        'contact_id'  => 'integer',
        'occurred_at' => 'datetime',
    ];

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(MarketingCampaign::class, 'campaign_id');
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(MarketingCampaignMessage::class, 'message_id');
    }
}
