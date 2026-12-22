<?php

namespace App\Services\Api\Marketing;

use App\Models\User\FeedbackAnswer;
use App\Models\User\FeedbackRequest;
use App\Models\User\FeedbackTemplate;
use App\Repositories\User\FeedbackAnswerRepository;
use App\Repositories\User\FeedbackRequestRepository;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\BusinessCalendar;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Doc 21 Phase I1a: the page a request's link opens, without signing in
 * (21.29): what it is about and the template's questions, answered once,
 * while its days last - Marketing on or off, as an unsubscribe link works
 * either way. Where the template allows it, they may leave their name out:
 * their answer then keeps neither them, nor the request, nor their sale -
 * and the business sees that they answered, not which answer is theirs.
 */
class FeedbackPages
{
    public function __construct(
        protected FeedbackRequestRepository $requests,
        protected FeedbackAnswerRepository $answers,
        protected FeedbackNotices $notices,
        protected MarketingSettingService $settings,
        protected BusinessCalendar $calendar,
    ) {}

    /** What link $token's page shows: its questions, or that it was answered - null for one that no longer works. */
    public function page(string $token): ?array
    {
        $request = $this->requests->findByToken($token);

        return $request && ($request->takesAnswer() || $request->status === FeedbackRequest::ANSWERED) ? $this->shown($request, $token, $request->status === FeedbackRequest::ANSWERED) : null;
    }

    /**
     * Link $token answered with $data, validated (see AnswerFeedbackRequest):
     * its answer kept, and told to the business if it is a bad one. Its page,
     * thanking them - or saying it was answered before - or null for a link
     * that no longer works.
     */
    public function answer(string $token, array $data): ?array
    {
        $found = $this->requests->findByToken($token);

        if (! $found) {
            return null;
        }

        return DB::transaction(function () use ($found, $token, $data) {
            // One at a time: its button clicked twice answers it once.
            $request = $this->requests->locked($found);

            if ($request->status === FeedbackRequest::ANSWERED) {
                return $this->shown($request, $token, true);
            }

            if (! $request->takesAnswer()) {
                return null;
            }

            $answer = $this->keep($request, $this->given($request->template, $token, $data), $request->template->allow_anonymous && ($data['anonymous'] ?? false));
            $this->requests->markAnswered($request, $answer->is_anonymous);

            if ($answer->mood === FeedbackAnswer::NEGATIVE) {
                $this->notices->negative($request->workspace, $answer);
            }

            return $this->shown($request, $token, false);
        });
    }

    /** Of $data, what $template asks - at least one of its questions answered. */
    private function given(FeedbackTemplate $template, string $token, array $data): array
    {
        $given = [];

        foreach (FeedbackTemplate::ANSWERS as $question) {
            $value            = $template->asks($question) ? ($data[$question] ?? null) : null;
            $given[$question] = match (true) {
                $value === null || $value === ''      => null,
                $question === FeedbackTemplate::COMMENT => trim((string) $value) ?: null,
                default                               => (int) $value,
            };
        }

        if (array_filter($given, fn ($value) => $value !== null) === []) {
            throw ValidationException::withMessages(['answers' => 'Answer at least one question.'])->redirectTo(route('feedback.show', $token));
        }

        return [...$given, 'may_contact' => $template->asks(FeedbackTemplate::FOLLOW_UP) && isset($data['may_contact']) ? (bool) $data['may_contact'] : null];
    }

    /** $given kept as $request's answer, with its mood; without a name, only what it is about, an item, the location and the day. */
    private function keep(FeedbackRequest $request, array $given, bool $anonymous): FeedbackAnswer
    {
        $workspace = $request->workspace;
        $shown     = ! $anonymous || $request->subject_type === 'item';
        $data      = [
            ...$given,
            'workspace_id'  => $workspace->id,
            'template_id'   => $request->template_id,
            'request_id'    => $anonymous ? null : $request->id,
            'contact_id'    => $anonymous ? null : $request->contact_id,
            'is_anonymous'  => $anonymous,
            'about'         => $request->about,
            'subject_type'  => $shown ? $request->subject_type : null,
            'subject_id'    => $shown ? $request->subject_id : null,
            'subject_label' => $shown ? $request->subject_label : null,
            'location_id'   => $request->location_id,
            'mood'          => FeedbackAnswer::moodOf($given),
            'answered_on'   => $this->calendar->today($workspace)->toDateString(),
        ];

        // Not logged either: the Activity Log keeps the time, and the address it came from.
        if ($anonymous) {
            return $this->answers->createAnonymous([...$data, 'may_contact' => null]);
        }

        $answer = $this->answers->create($data);
        $scores = $answer->scoresInWords();
        ActivityLogService::recordCustomer($workspace, 'created', ($request->contact?->name ?? $request->address)." gave feedback on {$request->subjectInWords()}".($scores ? ": {$scores}" : ''), $answer);

        return $answer;
    }

    /** The page's words: $already when it was answered before. */
    private function shown(FeedbackRequest $request, string $token, bool $already): array
    {
        $template = $request->template;

        return [
            'token'     => $token,
            'sender'    => $this->settings->senderOf($request->workspace)['name'],
            'about'     => $request->subject_label,
            'questions' => $template->questions,
            'anonymous' => $template->allow_anonymous,
            // What an answer without a name leaves out too: which sale, delivery or subscription - an item is kept.
            'which'     => in_array($request->subject_type, [null, 'item'], true) ? null : mb_strtolower(FeedbackRequest::ABOUT[$request->about]),
            'answered'  => $request->status === FeedbackRequest::ANSWERED,
            'already'   => $already,
            'thanks'    => $template->thanks ?: FeedbackTemplate::THANKS,
        ];
    }
}
