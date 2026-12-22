<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The unsubscribe link in one marketing e-mail (Doc 21 Phase A2b): the
 * address it went to, the contact if known, the name it came under and what
 * sent it. Followed, the address goes on the suppression list as
 * Unsubscribed (MarketingUnsubscribeLinks). Its token is kept only hashed.
 */
class MarketingUnsubscribeLink extends Model
{
    /** What sends e-mails with the link, as its page and the list's note name it. */
    public const SOURCES = ['cart_recovery' => 'the cart recovery e-mail', 'campaign' => 'a campaign e-mail', 'feedback' => 'an e-mail asking for feedback'];

    protected $fillable = [
        'workspace_id',
        'channel',
        'address',
        'contact_id',
        // Phase D1: the campaign e-mail it came in, if any.
        'message_id',
        'sender',
        'source',
        'token_hash',
        'used_at',
    ];

    protected $casts = [
        'workspace_id' => 'integer',
        'contact_id'   => 'integer',
        'message_id'   => 'integer',
        'used_at'      => 'datetime',
    ];

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }
}
