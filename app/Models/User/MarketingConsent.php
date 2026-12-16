<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One answer a contact or lead gave about marketing (Doc 17 section 17.25 -
 * Phase I3): consent given or refused for one purpose (a Settings → CRM
 * list's entry) on one channel, where it came from, when (recorded_at), who
 * recorded it, when a consent given lapses, and its evidence or reference. A
 * consent given can be withdrawn: withdrawn_at, by whom and how, and its
 * status is then withdrawn. Nothing is deleted, so it is the history too:
 * for a purpose and channel, the latest answer is the one that stands.
 *
 * From Doc 21 Phase A2c, consent given online can wait - pending - until
 * the customer confirms it by e-mail: confirm_sent_at when they were asked,
 * confirmed_at once they did, and it is given then.
 *
 * It is apart from sales follow-up: CRM's activities and e-mails to the same
 * person go on whatever it says.
 */
class MarketingConsent extends Model
{
    public const GIVEN = 'given';

    public const REFUSED = 'refused';

    public const WITHDRAWN = 'withdrawn';

    /** Doc 21 Phase A2c: agreed to online, waiting for the customer to confirm it by e-mail - section 21.5's Pending Confirmation. */
    public const PENDING = 'pending';

    /** What an answer is when recorded; a consent given can be withdrawn later. */
    public const ANSWERS = [self::GIVEN, self::REFUSED];

    /** How the business may reach them. */
    public const CHANNELS = ['email', 'sms', 'messaging', 'push', 'phone'];

    /** Each channel's name, as the app shows it. */
    public const CHANNEL_NAMES = ['email' => 'E-mail', 'sms' => 'SMS', 'messaging' => 'Messaging Apps', 'push' => 'Push Notifications', 'phone' => 'Phone Calls'];

    /** Where the answer came from. */
    public const SOURCES = ['web_form', 'in_person', 'phone', 'email', 'paper', 'event', 'import', 'other'];

    protected $fillable = [
        'contact_id',
        'lead_id',
        'purpose_id',
        'channel',
        'status',
        'source',
        'statement',
        'region',
        'recorded_at',
        'recorded_by',
        'expires_on',
        'evidence',
        'withdrawn_at',
        'withdrawn_by',
        'withdrawal_note',
        'confirm_token_hash',
        'confirm_sent_at',
        'confirmed_at',
    ];

    /** Doc 21 Phase A2c: its link's token, kept only as a hash, is never shown. */
    protected $hidden = ['confirm_token_hash'];

    protected $casts = [
        'contact_id'      => 'integer',
        'lead_id'         => 'integer',
        'purpose_id'      => 'integer',
        'recorded_at'     => 'datetime',
        'recorded_by'     => 'integer',
        'expires_on'      => 'date:Y-m-d',
        'withdrawn_at'    => 'datetime',
        'withdrawn_by'    => 'integer',
        'confirm_sent_at' => 'datetime',
        'confirmed_at'    => 'datetime',
    ];

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(CrmLead::class, 'lead_id');
    }

    /** One of Settings → CRM's consent purposes. */
    public function purpose(): BelongsTo
    {
        return $this->belongsTo(CrmOption::class, 'purpose_id');
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function withdrawer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'withdrawn_by');
    }
}
