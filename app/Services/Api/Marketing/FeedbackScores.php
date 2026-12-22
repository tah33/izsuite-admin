<?php

namespace App\Services\Api\Marketing;

use App\Models\User\FeedbackAnswer;
use App\Models\User\Workspace;
use App\Repositories\User\FeedbackAnswerRepository;
use App\Repositories\User\FeedbackRequestRepository;
use App\Services\Shared\BusinessCalendar;
use Carbon\CarbonImmutable;

/**
 * Doc 21 Phase I1a: what a business's feedback comes to (21.29) - the average
 * rating, the Customer Satisfaction Score (the share answering 4 or 5) and
 * the Net Promoter Score (the share at 9 or 10 less the share at 0 to 6,
 * from -100 to 100), each with how many gave it, and none until someone did;
 * the answers' moods, those to get back to, and the response rate: of the
 * requests that went, how many were answered.
 */
class FeedbackScores
{
    public function __construct(
        protected FeedbackAnswerRepository $answers,
        protected FeedbackRequestRepository $requests,
        protected BusinessCalendar $calendar,
    ) {}

    /** $workspace's, as $filters narrow it: location_ids, and from, to, template_id, about, contact_id, group_id, location_id and source - a template's own links ask no one, so they have no response rate. */
    public function of(Workspace $workspace, array $filters): array
    {
        $figures = $this->answers->figures($workspace, $filters);
        $rates   = ($filters['source'] ?? null) === FeedbackAnswer::LINK ? ['sent' => 0, 'answered' => 0] : $this->requests->rates($workspace, $filters, $this->moment($workspace, $filters['from'] ?? null), $this->moment($workspace, $filters['to'] ?? null, 1));
        $passive = $figures['nps_count'] - $figures['promoters'] - $figures['detractors'];

        return [
            'answers'       => $figures['answers'],
            'anonymous'     => $figures['anonymous'],
            'moods'         => ['positive' => $figures['positive'], 'neutral' => $figures['neutral'], 'negative' => $figures['negative']],
            'to_follow_up'  => $figures['to_follow_up'],
            'sent'          => $rates['sent'],
            'answered'      => $rates['answered'],
            'response_rate' => self::share($rates['answered'], $rates['sent']),
            'rating'        => [
                'average' => self::average($figures['rating_sum'], $figures['rated']),
                'count'   => $figures['rated'],
                // Each star's own count, from one to five.
                'stars' => array_map(fn (int $stars) => $figures["stars_{$stars}"], range(1, FeedbackAnswer::TOP['rating'])),
            ],
            'csat' => ['score' => self::share($figures['satisfied'], $figures['csat_count']), 'count' => $figures['csat_count']],
            'nps'  => [
                'score'      => self::netPromoter($figures['promoters'], $figures['detractors'], $figures['nps_count']),
                'count'      => $figures['nps_count'],
                'promoters'  => $figures['promoters'],
                'passives'   => $passive,
                'detractors' => $figures['detractors'],
            ],
        ];
    }

    /** The average of $count ratings that add up to $sum, to a tenth of a star - null of none. Phase J4's reports work it out the same. */
    public static function average(int $sum, int $count): ?string
    {
        return $count === 0 ? null : number_format($sum / $count, 1, '.', '');
    }

    /** The Net Promoter Score of $count answers: the share of $promoters less that of $detractors - null of none. */
    public static function netPromoter(int $promoters, int $detractors, int $count): ?int
    {
        return $count === 0 ? null : (int) round(($promoters - $detractors) * 100 / $count);
    }

    /** $part of $whole, in whole percent - null of nothing. */
    private static function share(int $part, int $whole): ?int
    {
        return $whole === 0 ? null : (int) round($part * 100 / $whole);
    }

    /** When $day, $later days on, starts in the business's time zone, as the database keeps times. */
    private function moment(Workspace $workspace, ?string $day, int $later = 0): ?string
    {
        return $day === null ? null : CarbonImmutable::parse($day, $this->calendar->timezone($workspace))->startOfDay()->addDays($later)->utc()->toDateTimeString();
    }
}
