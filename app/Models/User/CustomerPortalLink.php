<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A customer's secure link to their portal (Doc 20 Phase H1, section 20.28):
 * whoever has it sees, without signing in, that customer's subscriptions
 * with the business - what each bills and when - and their invoices, each
 * opening its own secure link to see and pay it. Nothing else: never the
 * business's notes, nor another customer's.
 *
 * One works at a time for a customer, until it is revoked; sending it again
 * sends the same one. Each opening is counted.
 */
class CustomerPortalLink extends Model
{
    protected $fillable = [
        'workspace_id',
        'contact_id',
        'token',
        'created_by',
        'last_sent_at',
        'last_sent_by',
        'revoked_at',
        'revoked_by',
        'views',
        'last_viewed_at',
    ];

    protected $attributes = [
        'views' => 0,
    ];

    protected $casts = [
        'workspace_id'   => 'integer',
        'contact_id'     => 'integer',
        'last_sent_at'   => 'datetime',
        'revoked_at'     => 'datetime',
        'views'          => 'integer',
        'last_viewed_at' => 'datetime',
    ];

    // ── Relationships ──

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /** The customer whose portal it opens. */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    /** Who e-mailed it last. */
    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'last_sent_by');
    }
}
