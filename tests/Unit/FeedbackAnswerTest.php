<?php

namespace Tests\Unit;

use App\Models\User\FeedbackAnswer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Doc 21 Phase I1a: how feedback is read - its mood, its words, and whether someone should get back to its customer. */
class FeedbackAnswerTest extends TestCase
{
    public static function moods(): array
    {
        return [
            'nothing given'            => [[], null],
            'none of them given'       => [['rating' => null, 'csat' => null, 'nps' => null], null],
            'every one good'           => [['rating' => 4, 'csat' => 5, 'nps' => 9], 'positive'],
            'a good one alone'         => [['rating' => null, 'nps' => 10], 'positive'],
            'one in the middle'        => [['rating' => 5, 'csat' => 3], 'neutral'],
            'a likelihood of 7'        => [['nps' => 7], 'neutral'],
            'a likelihood of 8, 5 stars' => [['rating' => 5, 'nps' => 8], 'neutral'],
            'one bad among good ones'  => [['rating' => 5, 'csat' => 5, 'nps' => 6], 'negative'],
            'not at all likely'        => [['nps' => 0], 'negative'],
            'two stars'                => [['rating' => 2], 'negative'],
            'three stars'              => [['rating' => 3], 'neutral'],
            'a comment is no score'    => [['comment' => 'Bad', 'rating' => 4], 'positive'],
        ];
    }

    #[DataProvider('moods')]
    public function test_its_mood_is_its_worst_score_s(array $scores, ?string $mood): void
    {
        $this->assertSame($mood, FeedbackAnswer::moodOf($scores));
    }

    public function test_someone_gets_back_to_those_who_may_be_contacted_or_were_let_down(): void
    {
        $answer = fn (array $fields) => new FeedbackAnswer(['contact_id' => 5, ...$fields]);

        $this->assertTrue($answer(['may_contact' => true, 'mood' => 'positive'])->wantsFollowUp());
        $this->assertTrue($answer(['may_contact' => null, 'mood' => 'negative'])->wantsFollowUp());
        $this->assertFalse($answer(['may_contact' => false, 'mood' => 'negative'])->wantsFollowUp());
        $this->assertFalse($answer(['may_contact' => null, 'mood' => 'neutral'])->wantsFollowUp());
        $this->assertFalse($answer(['may_contact' => true, 'contact_id' => null])->wantsFollowUp());
        // Read as the database gives it, for no connection to ask how it writes a time.
        $this->assertFalse((new FeedbackAnswer)->setDateFormat('Y-m-d H:i:s')->setRawAttributes(['contact_id' => 5, 'may_contact' => true, 'followed_up_at' => '2026-12-22 10:00:00'])->wantsFollowUp());
    }

    public function test_its_scores_in_words(): void
    {
        $this->assertSame('1 of 5 stars, Neither, 0 of 10 to recommend', (new FeedbackAnswer(['rating' => 1, 'csat' => 3, 'nps' => 0]))->scoresInWords());
        $this->assertNull((new FeedbackAnswer(['comment' => 'Fine']))->scoresInWords());
    }
}
