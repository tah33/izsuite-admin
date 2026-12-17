<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Doc 21 Phase C3a: a campaign's message to one recipient (21.15) - its
 * contact and address, the language and template version it went in, the
 * subject it went with, its status, when it was sent, the mail service's
 * reference and why it failed or was skipped. Taken, Queued, when sending
 * starts: each address once a campaign.
 */
class MarketingCampaignMessage extends Model
{
    public const QUEUED = 'queued';

    /** Handed to the mail service: delivery reports - Delivered, Bounced, Complained - come with Integrations. */
    public const SENT = 'sent';

    public const FAILED = 'failed';

    /** Left out: a variable without a value or fallback, or no longer to be sent marketing by e-mail. */
    public const SKIPPED = 'skipped';

    /** Not sent: the campaign was cancelled first. */
    public const CANCELLED = 'cancelled';

    public const STATUSES = [self::QUEUED, self::SENT, self::FAILED, self::SKIPPED, self::CANCELLED];

    public const STATUS_NAMES = [
        self::QUEUED    => 'Queued',
        self::SENT      => 'Sent',
        self::FAILED    => 'Failed',
        self::SKIPPED   => 'Skipped',
        self::CANCELLED => 'Cancelled',
    ];

    /** How many go in one run of the queue's job (21.18: "sent in controlled batches"). */
    public const BATCH = 50;

    public const MAX_REASON = 500;

    protected $fillable = [
        'workspace_id',
        'campaign_id',
        'contact_id',
        'channel',
        'address',
        // Doc 21 Phase E1: a journey's, the time through it - its enrolment - this was for; 0 for a campaign's.
        'journey_enrolment_id',
        'language',
        'template_version_id',
        'subject',
        'status',
        'sent_at',
        'provider_reference',
        'failure_reason',
        // Phase C4a: how many times the mail service was asked, and when it is asked again.
        'attempts',
        'retry_at',
        // Phase D1: the hash of its tracking token, and the links it carried - which its clicks go through.
        'token_hash',
        'links',
        // Doc 21 Phase D3a: what its recipient's response made in CRM - the lead it went to, or the activity planned.
        'crm_lead_id',
        'crm_activity_id',
    ];

    protected $casts = [
        'campaign_id'         => 'integer',
        'contact_id'          => 'integer',
        'journey_enrolment_id' => 'integer',
        'template_version_id' => 'integer',
        'sent_at'             => 'datetime',
        'attempts'            => 'integer',
        'retry_at'            => 'datetime',
        'links'               => 'array',
        'crm_lead_id'         => 'integer',
        'crm_activity_id'     => 'integer',
    ];

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(MarketingCampaign::class, 'campaign_id');
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(MarketingTemplateVersion::class, 'template_version_id');
    }
}
