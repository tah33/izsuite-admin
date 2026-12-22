<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Doc 21 Phase E1: one step of a journey (21.19): an e-mail - a template,
 * sent under a consent purpose - a wait, or a simple condition, which those
 * who meet it go on from and the rest leave the journey at.
 *
 * Doc 21 Phase G4c: a coupon or reward given - a code of the contact's own
 * on the terms of one of the business's coupons, lasting so many days, or
 * bonus points in a loyalty programme - while Loyalty is on.
 *
 * Doc 21 Phase I2a: feedback asked for, with one of the business's feedback
 * templates, about what entered the contact - or, in a journey a request for
 * feedback enters them into, that request sent again; and the condition that
 * they answered it.
 */
class MarketingJourneyStep extends Model
{
    public const EMAIL = 'email';

    public const WAIT = 'wait';

    public const CONDITION = 'condition';

    public const REWARD = 'reward';

    public const FEEDBACK = 'feedback';

    public const KINDS = [
        self::EMAIL     => 'Send an E-mail',
        self::WAIT      => 'Wait',
        self::CONDITION => 'Check a Condition',
        self::REWARD    => 'Give a Coupon or Reward',
        self::FEEDBACK  => 'Ask for Feedback',
    ];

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

    /** Phase I2a: with a name or without one. */
    public const ANSWERED = 'answered';

    public const CONDITIONS = [
        self::OPENED    => 'Opened the e-mail before it',
        self::CLICKED   => 'Clicked a link in the e-mail before it',
        self::PURCHASED => 'Made a purchase since entering',
        self::IN_GROUP  => 'Is in a customer group',
        self::HAS_TAG   => 'Has a tag',
        self::ANSWERED  => 'Answered the request for feedback',
    ];

    public const MAX_TAG = 30;

    public const OFFER_COUPON = 'coupon';

    public const OFFER_POINTS = 'points';

    public const OFFERS = [self::OFFER_COUPON => 'A Code of Their Own', self::OFFER_POINTS => 'Bonus Points'];

    /** How long a code a journey gives lasts at most: ten years. */
    public const MAX_VALID_DAYS = 3650;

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
        'offer',
        'coupon_id',
        'valid_days',
        'programme_id',
        'points',
        'feedback_template_id',
    ];

    protected $casts = [
        'journey_id'           => 'integer',
        'position'             => 'integer',
        'template_id'          => 'integer',
        'consent_purpose_id'   => 'integer',
        'campaign_id'          => 'integer',
        'wait_amount'          => 'integer',
        'customer_group_id'    => 'integer',
        'coupon_id'            => 'integer',
        'valid_days'           => 'integer',
        'programme_id'         => 'integer',
        'points'               => 'integer',
        'feedback_template_id' => 'integer',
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

    /** Doc 21 Phase G4c: the coupon whose terms its codes take. */
    public function coupon(): BelongsTo
    {
        return $this->belongsTo(LoyaltyCoupon::class, 'coupon_id');
    }

    /** Doc 21 Phase G4c: the programme its bonus points are given in. */
    public function programme(): BelongsTo
    {
        return $this->belongsTo(LoyaltyProgramme::class, 'programme_id');
    }

    /** Doc 21 Phase I2a: what it asks for feedback with. */
    public function feedbackTemplate(): BelongsTo
    {
        return $this->belongsTo(FeedbackTemplate::class, 'feedback_template_id');
    }

    /** How long a wait step waits, in hours. */
    public function waitHours(): int
    {
        return (int) $this->wait_amount * ($this->wait_unit === self::DAYS ? 24 : 1);
    }
}
