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
        // Phase C4a: the sending controls (21.18).
        'daily_limit',
        'campaign_limit',
        'frequency_cap',
        'frequency_days',
        'quiet_from',
        'quiet_until',
        'excluded_countries',
        'retries',
        // Phase D1: tracking (21.16) and the attribution period (21.17).
        'track_opens',
        'track_clicks',
        'attribution_days',
    ];

    protected $casts = [
        'confirm_opt_in'     => 'boolean',
        'campaign_approval'  => 'boolean',
        'daily_limit'        => 'integer',
        'campaign_limit'     => 'integer',
        'frequency_cap'      => 'integer',
        'frequency_days'     => 'integer',
        'excluded_countries' => 'array',
        'retries'            => 'integer',
        'track_opens'        => 'boolean',
        'track_clicks'       => 'boolean',
        'attribution_days'   => 'integer',
    ];

    /** Unsaved, a refused e-mail is still tried twice more; opens and clicks are tracked; a sale is attributed within 7 days. */
    protected $attributes = ['retries' => 2, 'track_opens' => true, 'track_clicks' => true, 'attribution_days' => 7];

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }
}
