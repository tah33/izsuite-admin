<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Doc 21 Phase I1a: a feedback template (21.31), under Settings -> Marketing,
 * Loyalty and Engagement - the e-mail asking for feedback, the questions its
 * page asks, whether they may be answered without a name, the consent purpose
 * it keeps to, whether only those who agreed to it are asked, how many days
 * its links work, and what the page says once it is answered. One that was
 * used is turned off, not deleted.
 */
class FeedbackTemplate extends Model
{
    public const RATING = 'rating';

    public const CSAT = 'csat';

    public const NPS = 'nps';

    public const COMMENT = 'comment';

    /** "May we contact you about it?" - never a question on its own. */
    public const FOLLOW_UP = 'follow_up';

    /** Every question, in the order the page asks them, with its name. */
    public const QUESTIONS = [
        self::RATING    => 'Rating',
        self::CSAT      => 'Satisfaction',
        self::NPS       => 'Likely to Recommend',
        self::COMMENT   => 'Comment',
        self::FOLLOW_UP => 'May We Contact You',
    ];

    /** Those that are feedback by themselves: a template asks at least one of them. */
    public const ANSWERS = [self::RATING, self::CSAT, self::NPS, self::COMMENT];

    /** What its subject and message may name, with how each reads. */
    public const VARIABLES = [
        'first_name'    => 'First Name',
        'name'          => 'Name',
        'business_name' => 'Business Name',
        'about'         => 'What It Is About',
    ];

    public const MAX_TEMPLATES = 30;

    public const MAX_NAME = 100;

    public const MAX_SUBJECT = 150;

    public const MAX_MESSAGE = 2000;

    public const MAX_THANKS = 500;

    public const MAX_DAYS = 365;

    public const THANKS = 'Your feedback helps us do better.';

    protected $fillable = [
        'workspace_id',
        'name',
        'subject',
        'message',
        'questions',
        'allow_anonymous',
        'purpose_id',
        'agreed_only',
        'valid_days',
        'thanks',
        'is_active',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'workspace_id'    => 'integer',
        'questions'       => 'array',
        'allow_anonymous' => 'boolean',
        'purpose_id'      => 'integer',
        'agreed_only'     => 'boolean',
        'valid_days'      => 'integer',
        'is_active'       => 'boolean',
        'created_by'      => 'integer',
        'updated_by'      => 'integer',
    ];

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function purpose(): BelongsTo
    {
        return $this->belongsTo(CrmOption::class, 'purpose_id');
    }

    public function requests(): HasMany
    {
        return $this->hasMany(FeedbackRequest::class, 'template_id');
    }

    public function answers(): HasMany
    {
        return $this->hasMany(FeedbackAnswer::class, 'template_id');
    }

    public function asks(string $question): bool
    {
        return in_array($question, $this->questions ?? [], true);
    }
}
