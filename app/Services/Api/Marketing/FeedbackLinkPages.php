<?php

namespace App\Services\Api\Marketing;

use App\Models\User\FeedbackAnswer;
use App\Models\User\FeedbackLink;
use App\Models\User\FeedbackRequest;
use App\Models\User\FeedbackTemplate;
use App\Models\User\Workspace;
use App\Repositories\User\FeedbackAnswerRepository;
use App\Repositories\User\FeedbackLinkRepository;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\BusinessCalendar;
use App\Services\Shared\Features;
use App\Services\User\Apps\WorkspaceApps;
use App\Support\FeatureCatalog;
use Illuminate\Support\Facades\DB;

/**
 * Doc 21 Phase I2a: the page of a feedback template's own link, for whoever
 * opens it (21.29) - its questions about the business, answered while the
 * link, its template and Marketing are on. They may give a name and, where
 * the template asks whether they may be contacted, an e-mail address or a
 * phone number; without either, their answer is anonymous. Nothing links
 * them to a contact: they are who they say they are.
 */
class FeedbackLinkPages
{
    use ReadsFeedbackAnswers;

    public function __construct(
        protected FeedbackLinkRepository $links,
        protected FeedbackAnswerRepository $answers,
        protected FeedbackNotices $notices,
        protected MarketingSettingService $settings,
        protected BusinessCalendar $calendar,
    ) {}

    /** What the page of $code shows: its questions - or thanks, for a browser that $answered today - null for one that does not work. */
    public function page(string $code, bool $answered): ?array
    {
        $link = $this->working($code);

        return $link ? $this->shown($link, $answered, $answered) : null;
    }

    /**
     * Link $code answered with $data, validated (see
     * AnswerFeedbackLinkRequest): kept, and told to the business if it is a
     * bad one - but from a browser that $answered today already, left as it
     * was. Its page, thanking them - or null for one that does not work.
     */
    public function answer(string $code, array $data, bool $answered): ?array
    {
        $link = $this->working($code);

        if ($link === null || $answered) {
            return $link ? $this->shown($link, true, true) : null;
        }

        // A field no one sees, filled in: a program, thanked and not kept.
        if (blank($data['website'] ?? null)) {
            $given = $this->given($link->template, $data, route('feedback.link.show', $code));

            DB::transaction(function () use ($link, $given, $data) {
                $answer = $this->keep($link, $given, $data);

                if ($answer->mood === FeedbackAnswer::NEGATIVE) {
                    $this->notices->negative($link->workspace, $answer->setRelation('link', $link));
                }
            });
        }

        return $this->shown($link, true, false);
    }

    /** The link with $code while it works: on, its template too, and Marketing - and feedback - on for its business. */
    private function working(string $code): ?FeedbackLink
    {
        $link = $this->links->findByCode($code);

        return $link?->is_active && $link->template->is_active && WorkspaceApps::for($link->workspace)->has('marketing')
            && Features::enabled(FeatureCatalog::FEEDBACK, $link->workspace) ? $link : null;
    }

    /** $given kept as an answer through $link, with its mood and who they say they are; without a name or a way to reach them, only its day. */
    private function keep(FeedbackLink $link, array $given, array $data): FeedbackAnswer
    {
        $name    = trim((string) ($data['name'] ?? '')) ?: null;
        $contact = $link->template->asks(FeedbackTemplate::FOLLOW_UP) ? (trim((string) ($data['contact'] ?? '')) ?: null) : null;
        $row     = [
            ...$given,
            'workspace_id'  => $link->workspace_id,
            'template_id'   => $link->template_id,
            'link_id'       => $link->id,
            'source'        => FeedbackAnswer::LINK,
            'is_anonymous'  => $name === null && $contact === null,
            'given_name'    => $name,
            'given_contact' => $contact,
            'about'         => FeedbackRequest::BUSINESS,
            'location_id'   => $link->location_id,
            // Given to be reached: they may be contacted about it.
            'may_contact'   => $contact === null ? null : true,
            'mood'          => FeedbackAnswer::moodOf($given),
            'answered_on'   => $this->calendar->today($link->workspace)->toDateString(),
        ];

        if ($row['is_anonymous']) {
            return $this->answers->createAnonymous($row);
        }

        $answer = $this->answers->create($row);
        $scores = $answer->scoresInWords();
        ActivityLogService::recordCustomer($link->workspace, 'created', ($name ?? $contact)." gave feedback through the link \"{$link->name}\"".($scores ? ": {$scores}" : ''), $answer);

        return $answer;
    }

    /** The page's words: $answered to thank them, $already when it was earlier today. */
    private function shown(FeedbackLink $link, bool $answered, bool $already): array
    {
        $template = $link->template;

        return [
            'action'    => route('feedback.link.store', $link->code, false),
            'open'      => true,
            'sender'    => $this->settings->senderOf($link->workspace)['name'],
            'about'     => null,
            'questions' => $template->questions,
            'anonymous' => false,
            'which'     => null,
            'answered'  => $answered,
            'already'   => $already,
            'thanks'    => $template->thanks ?: FeedbackTemplate::THANKS,
        ];
    }
}
