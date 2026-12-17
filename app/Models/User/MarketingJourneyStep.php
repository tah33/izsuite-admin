<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Doc 21 Phase E1: one step of a journey (21.19): an e-mail - a template,
 * sent under a consent purpose - a wait, or a simple condition, which those
 * who meet it go on from and the rest leave the journey at. Coupons and
 * rewards come with Loyalty (Phases F and G).
 */
class MarketingJourneyStep extends Model
{
    public const EMAIL = 'email';

    public const WAIT = 'wait';

    public const CONDITION = 'condition';

    public const KINDS = [self::EMAIL => 'Send an E-mail', self::WAIT => 'Wait', self::CONDITION => 'Check a Condition'];

    public const HOURS = 'hours';

    public const DAYS = 'days';

    public const WAIT_UNITS = [self::HOURS => 'Hours', self::DAYS => 'Days'];

    /** The longest wait: a year. */
    public const MAX_WAIT_DAYS = 365;

    public const OPENED = 'opened';

    public const CLICKED = 'clicked';

    public const PURCHASED = 'purchased';

    public const IN_GROUP = 'in_group';

    public const HAS_TAG = 'has_tag';

    public const CONDITIONS = [
        self::OPENED    => 'Opened the e-mail before it',
        self::CLICKED   => 'Clicked a link in the e-mail before it',
        self::PURCHASED => 'Made a purchase since entering',
        self::IN_GROUP  => 'Is in a customer group',
        self::HAS_TAG   => 'Has a tag',
    ];

    public const MAX_TAG = 30;

    protected $fillable = [
        'journey_id',
        'position',
        'kind',
        'template_id',
        'consent_purpose_id',
        'campaign_id',
        'wait_amount',
        'wait_unit',
        'condition',
        'customer_group_id',
        'tag',
    ];

    protected $casts = [
        'journey_id'         => 'integer',
        'position'           => 'integer',
        'template_id'        => 'integer',
        'consent_purpose_id' => 'integer',
        'campaign_id'        => 'integer',
        'wait_amount'        => 'integer',
        'customer_group_id'  => 'integer',
    ];

    public function journey(): BelongsTo
    {
        return $this->belongsTo(MarketingJourney::class, 'journey_id');
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(MarketingTemplate::class, 'template_id');
    }

    public function purpose(): BelongsTo
    {
        return $this->belongsTo(CrmOption::class, 'consent_purpose_id');
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(MarketingCampaign::class, 'campaign_id');
    }

    public function customerGroup(): BelongsTo
    {
        return $this->belongsTo(CustomerGroup::class, 'customer_group_id');
    }

    /** How long a wait step waits, in hours. */
    public function waitHours(): int
    {
        return (int) $this->wait_amount * ($this->wait_unit === self::DAYS ? 24 : 1);
    }
}
