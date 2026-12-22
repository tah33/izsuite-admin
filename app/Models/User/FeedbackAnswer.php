<?php

namespace App\Models\User;

use App\Models\Concerns\AtLocation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Doc 21 Phase I1a: feedback a customer gave (21.29) - a rating of 1 to 5
 * stars, how satisfied they were (CSAT, 1 to 5), how likely they are to
 * recommend the business (NPS, 0 to 10), a comment, and whether they may be
 * contacted about it - with its mood, and what was done about it. It is the
 * business's own: never a product review. One given without a name is marked
 * anonymous and keeps no contact, request or sale - what it is about, the
 * item if it is one, the location and the day only.
 *
 * Phase I2a: given through a template's own link (source link), by whoever
 * opened it: it keeps the link, and the name and the e-mail or phone they
 * chose to give - as they typed them, no contact of the business's.
 */
class FeedbackAnswer extends Model
{
    use AtLocation;

    public const NEGATIVE = 'negative';

    public const NEUTRAL = 'neutral';

    public const POSITIVE = 'positive';

    public const MOODS = [self::NEGATIVE, self::NEUTRAL, self::POSITIVE];

    /** The highest each score goes. */
    public const TOP = ['rating' => 5, 'csat' => 5, 'nps' => 10];

    /** Up to this, a score is a bad one: a rating or satisfaction of 1 or 2, a likelihood of 0 to 6. */
    public const BAD = ['rating' => 2, 'csat' => 2, 'nps' => 6];

    /** From this, a good one: 4 or 5, or 9 or 10. */
    public const GOOD = ['rating' => 4, 'csat' => 4, 'nps' => 9];

    /** Each satisfaction score's words. */
    public const SATISFACTION = [1 => 'Very Unsatisfied', 2 => 'Unsatisfied', 3 => 'Neither', 4 => 'Satisfied', 5 => 'Very Satisfied'];

    /** Phase I2a: what it came through - a request to a customer, or a template's own link. */
    public const REQUEST = 'request';

    public const LINK = 'link';

    public const SOURCES = [self::REQUEST, self::LINK];

    public const MAX_COMMENT = 2000;

    public const MAX_NOTE = 1000;

    protected $fillable = [
        'workspace_id',
        'template_id',
        'request_id',
        'link_id',
        'source',
        'contact_id',
        'is_anonymous',
        'given_name',
        'given_contact',
        'about',
        'subject_type',
        'subject_id',
        'subject_label',
        'location_id',
        'rating',
        'csat',
        'nps',
        'comment',
        'may_contact',
        'mood',
        'answered_on',
        'followed_up_at',
        'followed_up_by',
        'follow_up_note',
    ];

    protected $casts = [
        'workspace_id'   => 'integer',
        'template_id'    => 'integer',
        'request_id'     => 'integer',
        'link_id'        => 'integer',
        'contact_id'     => 'integer',
        'is_anonymous'   => 'boolean',
        'subject_id'     => 'integer',
        'location_id'    => 'integer',
        'rating'         => 'integer',
        'csat'           => 'integer',
        'nps'            => 'integer',
        'may_contact'    => 'boolean',
        'answered_on'    => 'date',
        'followed_up_at' => 'datetime',
        'followed_up_by' => 'integer',
    ];

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(FeedbackTemplate::class, 'template_id');
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function link(): BelongsTo
    {
        return $this->belongsTo(FeedbackLink::class, 'link_id');
    }

    public function follower(): BelongsTo
    {
        return $this->belongsTo(User::class, 'followed_up_by');
    }

    /**
     * The mood of an answer whose scores - rating, csat, nps, those given -
     * are $scores: negative with a bad one among them, positive with every
     * one good, else neutral; none for a comment alone.
     */
    public static function moodOf(array $scores): ?string
    {
        $given = array_filter(array_intersect_key($scores, self::TOP), fn ($score) => $score !== null);

        if ($given === []) {
            return null;
        }

        $bad  = array_filter($given, fn (int $score, string $key) => $score <= self::BAD[$key], ARRAY_FILTER_USE_BOTH);
        $good = array_filter($given, fn (int $score, string $key) => $score >= self::GOOD[$key], ARRAY_FILTER_USE_BOTH);

        return match (true) {
            $bad !== []                    => self::NEGATIVE,
            count($good) === count($given) => self::POSITIVE,
            default                        => self::NEUTRAL,
        };
    }

    /** Whether someone should get back to its customer: they said they may be contacted, or it is negative and they did not say no - not once followed up, nor when there is no one to reach. */
    public function wantsFollowUp(): bool
    {
        return ($this->contact_id !== null || $this->given_contact !== null) && $this->followed_up_at === null
            && ($this->may_contact === true || ($this->mood === self::NEGATIVE && $this->may_contact === null));
    }

    /** Its scores in words: "2 of 5 stars, Unsatisfied, 4 of 10 to recommend" - null for none given. */
    public function scoresInWords(): ?string
    {
        $words = array_filter([
            $this->rating !== null ? "{$this->rating} of 5 stars" : null,
            $this->csat !== null ? self::SATISFACTION[$this->csat] : null,
            $this->nps !== null ? "{$this->nps} of 10 to recommend" : null,
        ]);

        return $words === [] ? null : implode(', ', $words);
    }
}
