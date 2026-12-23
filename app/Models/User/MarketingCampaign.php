<?php

namespace App\Models\User;

use App\Models\Concerns\AtLocation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A campaign (Doc 21 sections 21.10 to 21.12, Phase C2a): an e-mail sent to
 * an audience's contacts who agreed to its consent purpose, with one of the
 * business's templates, from the template's sender. Its scope is a location
 * of the business - none for the whole business, which then only members who
 * may use every location reach (Doc 12). A draft is written; scheduling it
 * gives it its time - waiting first for approval where Settings ask for it -
 * and it is then kept, whatever becomes of it. Sending, from Scheduled to
 * Completed, comes with Phase C3. Since Phase E3c a campaign may be
 * recurring: scheduled with a repeat, it makes at each of its times a
 * campaign of its own - "Spring Sale #2" - that goes out as a scheduled one
 * does, and is Completed once it has no time left. Event-triggered campaigns
 * are journeys of one e-mail (Phase E).
 *
 * @property int $id
 * @property int $workspace_id
 * @property string $name
 * @property string $channel
 * @property ?int $location_id
 * @property ?int $audience_id
 * @property ?int $consent_purpose_id
 * @property ?int $template_id
 * @property ?string $objective
 * @property ?array $tags
 * @property ?string $notes
 * @property ?string $send_method
 * @property ?\Illuminate\Support\Carbon $scheduled_for
 * @property string $status
 * @property ?int $requested_by
 * @property ?\Illuminate\Support\Carbon $requested_at
 * @property ?int $approved_by
 * @property ?\Illuminate\Support\Carbon $approved_at
 * @property ?int $returned_by
 * @property ?\Illuminate\Support\Carbon $returned_at
 * @property ?string $return_reason
 * @property ?int $scheduled_by
 * @property ?int $cancelled_by
 * @property ?\Illuminate\Support\Carbon $cancelled_at
 * @property ?int $created_by
 * @property ?int $updated_by
 */
class MarketingCampaign extends Model
{
    use AtLocation;

    public const MAX_NAME = 100;

    public const MAX_NOTES = 2000;

    public const MAX_TAGS = 10;

    public const MAX_TAG = 30;

    public const MAX_REASON = 500;

    /** Why one is paused while izSuite has campaigns off for the business (Doc 15 section 15.12). */
    public const HELD_BACK = 'Campaigns are not available for your business right now. Resume it once they are.';

    /** How far ahead a campaign is scheduled, at the least - time to look it over, and to stop it. */
    public const LEAD_MINUTES = 5;

    public const EMAIL = 'email';

    public const CHANNELS = [self::EMAIL];

    public const DRAFT = 'draft';

    public const AWAITING_APPROVAL = 'awaiting_approval';

    public const SCHEDULED = 'scheduled';

    public const SENDING = 'sending';

    public const PAUSED = 'paused';

    public const SENT = 'sent';

    public const COMPLETED = 'completed';

    public const CANCELLED = 'cancelled';

    public const FAILED = 'failed';

    public const STATUSES = [self::DRAFT, self::AWAITING_APPROVAL, self::SCHEDULED, self::SENDING, self::PAUSED, self::SENT, self::COMPLETED, self::CANCELLED, self::FAILED];

    public const STATUS_NAMES = [
        self::DRAFT             => 'Draft',
        self::AWAITING_APPROVAL => 'Awaiting Approval',
        self::SCHEDULED         => 'Scheduled',
        self::SENDING           => 'Sending',
        self::PAUSED            => 'Paused',
        self::SENT              => 'Sent',
        self::COMPLETED         => 'Completed',
        self::CANCELLED         => 'Cancelled',
        self::FAILED            => 'Failed',
    ];

    /** Waiting to go out: what it sends no longer changes, and what it uses stays. */
    public const WAITING = [self::AWAITING_APPROVAL, self::SCHEDULED];

    /** These may be deleted - a cancelled one only if it sent no e-mail; a failed one sent none (Phase C3a). */
    public const DELETABLE = [self::DRAFT, self::CANCELLED, self::FAILED];

    /** Phase C3a: started and not finished - paused, resumed or stopped under Send Campaigns. */
    public const IN_PROGRESS = [self::SENDING, self::PAUSED];

    /** Phase C3a: sent now, rather than at its time - a draft, or a scheduled one. */
    public const SENDABLE = [self::DRAFT, self::SCHEDULED];

    /** Phase C4a: what a campaign going out waits for (21.18). */
    public const QUIET_HOURS = 'quiet_hours';

    public const DAILY_LIMIT = 'daily_limit';

    public const RETRY = 'retry';

    public const NOW = 'now';

    public const SCHEDULE = 'schedule';

    /** Phase E3c: a recurring campaign's - and each campaign it makes. */
    public const RECURRING = 'recurring';

    public const SEND_METHODS = [self::NOW, self::SCHEDULE, self::RECURRING];

    public const SEND_METHOD_NAMES = [self::NOW => 'Send Now', self::SCHEDULE => 'Schedule', self::RECURRING => 'Recurring'];

    /** Phase E3c: how often a recurring campaign goes out - every 1 to MAX_EVERY days, weeks or months. */
    public const DAY = 'day';

    public const WEEK = 'week';

    public const MONTH = 'month';

    public const REPEAT_UNITS = [self::DAY, self::WEEK, self::MONTH];

    public const MAX_EVERY = 12;

    /** How many campaigns a recurring one makes, when it is given a number. */
    public const MIN_TIMES = 2;

    public const MAX_TIMES = 365;

    /** What a recipient's response makes in CRM (Doc 21 Phase D3a): a lead, or a follow-up activity for its contact. */
    public const FOLLOW_UP_LEAD = 'lead';

    public const FOLLOW_UP_ACTIVITY = 'activity';

    public const FOLLOW_UPS = [self::FOLLOW_UP_LEAD, self::FOLLOW_UP_ACTIVITY];

    public const OBJECTIVES = [
        'sales'      => 'Sales and Offers',
        'news'       => 'News and Announcements',
        'engagement' => 'Engagement',
        'retention'  => 'Retention and Loyalty',
        'win_back'   => 'Win-Back',
        'other'      => 'Other',
    ];

    /** What it sends, to whom and where it belongs: changed only while it is a draft. Its name, objective, tags and notes change at any time. */
    public const SENDING_FIELDS = ['location_id', 'audience_id', 'consent_purpose_id', 'template_id'];

    protected $fillable = [
        'workspace_id',
        // Doc 21 Phase E1: a journey's e-mail step's own - kept off the Campaigns list.
        'journey_id',
        // Phase E3c: the recurring campaign it was made by, and its number among those it made.
        'recurring_id',
        'occurrence',
        'name',
        'channel',
        'location_id',
        'audience_id',
        'consent_purpose_id',
        'template_id',
        'objective',
        'tags',
        'notes',
        // Phase D3a: what its responses make in CRM, and for whom.
        'crm_follow_up',
        'crm_follow_up_user_id',
        'send_method',
        'scheduled_for',
        // Phase E3c: a recurring campaign's repeat - its next time is scheduled_for.
        'repeat_every',
        'repeat_unit',
        'repeat_from',
        'repeat_until',
        'repeat_times',
        'repeat_made',
        'status',
        'requested_by',
        'requested_at',
        'approved_by',
        'approved_at',
        'returned_by',
        'returned_at',
        'return_reason',
        'scheduled_by',
        'cancelled_by',
        'cancelled_at',
        'started_at',
        'finished_at',
        'sent_by',
        'paused_by',
        'paused_at',
        'failure_reason',
        // Phase C4a: going out, it waits - for the quiet hours' end, the next day, a retry - until then.
        'waiting_until',
        'waiting_for',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'journey_id'         => 'integer',
        'recurring_id'       => 'integer',
        'occurrence'         => 'integer',
        'repeat_every'       => 'integer',
        'repeat_from'        => 'datetime',
        'repeat_until'       => 'date',
        'repeat_times'       => 'integer',
        'repeat_made'        => 'integer',
        'location_id'        => 'integer',
        'audience_id'        => 'integer',
        'consent_purpose_id' => 'integer',
        'template_id'        => 'integer',
        'crm_follow_up_user_id' => 'integer',
        'tags'          => 'array',
        'scheduled_for' => 'datetime',
        'requested_at'  => 'datetime',
        'approved_at'   => 'datetime',
        'returned_at'   => 'datetime',
        'cancelled_at'  => 'datetime',
        'started_at'    => 'datetime',
        'finished_at'   => 'datetime',
        'paused_at'     => 'datetime',
        'waiting_until' => 'datetime',
    ];

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /** The journey whose e-mail step it is, if any (Doc 21 Phase E1). */
    public function journey(): BelongsTo
    {
        return $this->belongsTo(MarketingJourney::class, 'journey_id');
    }

    /** Phase E3c: the recurring campaign that made it, if one did. */
    public function recurring(): BelongsTo
    {
        return $this->belongsTo(self::class, 'recurring_id');
    }

    /** Phase E3c: the campaigns a recurring one made, one at each of its times. */
    public function occurrences(): HasMany
    {
        return $this->hasMany(self::class, 'recurring_id');
    }

    /** Whom its responses' leads or activities are for (Phase D3a). */
    public function followUpUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'crm_follow_up_user_id');
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function audience(): BelongsTo
    {
        return $this->belongsTo(Audience::class);
    }

    public function purpose(): BelongsTo
    {
        return $this->belongsTo(CrmOption::class, 'consent_purpose_id');
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(MarketingTemplate::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function returner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'returned_by');
    }

    public function scheduler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'scheduled_by');
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /** Who sent it now - none when it went at its time (Phase C3a). */
    public function sentBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }

    public function pauser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'paused_by');
    }

    /** Each recipient's message (Phase C3a). */
    public function messages(): HasMany
    {
        return $this->hasMany(MarketingCampaignMessage::class, 'campaign_id');
    }

    public function isDraft(): bool
    {
        return $this->status === self::DRAFT;
    }

    public function isWaiting(): bool
    {
        return in_array($this->status, self::WAITING, true);
    }

    /** Phase C3a: failed at its time, before it began - what stopped it may be put right, back in a draft. */
    public function failedBeforeStart(): bool
    {
        return $this->status === self::FAILED && $this->started_at === null;
    }

    public function isInProgress(): bool
    {
        return in_array($this->status, self::IN_PROGRESS, true);
    }

    /** Phase E3c: scheduled with a repeat - it never goes out itself, the campaigns it makes do. */
    public function isRecurring(): bool
    {
        return $this->repeat_unit !== null;
    }

    /** Phase E3c: how often it goes out - "every week", "every 2 months". */
    public function every(): string
    {
        $every = (int) $this->repeat_every;

        return $every === 1 ? "every {$this->repeat_unit}" : "every {$every} {$this->repeat_unit}s";
    }
}
