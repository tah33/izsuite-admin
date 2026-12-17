<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Settings → Marketing, Loyalty and Engagement (Doc 21 section 21.31), one
 * row per business: who its marketing messages come from - the sender's
 * name and the reply-to address, the business's own where left empty - and
 * the language they are written in by default (Phase A1); from Phase A2c
 * the Marketing Contact rules: whether consent given online waits for the
 * customer to confirm it by e-mail; from Phase C2a whether campaigns wait for
 * someone who may approve them. The rest comes with the phases that use it.
 */
class MarketingSetting extends Model
{
    protected $fillable = [
        'workspace_id',
        'sender_name',
        'reply_to',
        'default_language',
        'confirm_opt_in',
        'campaign_approval',
    ];

    protected $casts = ['confirm_opt_in' => 'boolean', 'campaign_approval' => 'boolean'];

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }
}
