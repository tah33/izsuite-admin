<?php

namespace App\Services\Api\Marketing;

use App\Models\User\FeedbackAnswer;
use App\Models\User\FeedbackRequest;
use App\Models\User\Workspace;
use App\Services\Shared\Notifications\Notice;
use App\Services\Shared\Notifications\NotificationAudience;
use App\Services\Shared\Notifications\Notifier;
use Illuminate\Support\Str;

/**
 * Doc 21 Phase I1a: negative feedback told, as it is given, to those who may
 * see it at its location - with its scores and the start of its comment - so
 * someone can get back to its customer. A Helpdesk follow-up (21.29) comes
 * with Helpdesk.
 */
class FeedbackNotices
{
    public function __construct(
        protected Notifier $notifier,
        protected NotificationAudience $audience,
    ) {}

    public function negative(Workspace $workspace, FeedbackAnswer $answer): void
    {
        $from  = $answer->is_anonymous ? 'someone who left out their name' : ($answer->contact?->name ?? $answer->given_name ?? $answer->given_contact ?? 'a customer');
        // Without a name, not which sale - only that it was one. Phase I2a: through a template's own link, which.
        $about = $answer->link ? "Through {$answer->link->name}" : $answer->subject_label ?? ($answer->about === FeedbackRequest::BUSINESS ? 'the business' : 'a '.mb_strtolower(FeedbackRequest::ABOUT[$answer->about]));

        $this->notifier->send($workspace, $this->audience->withPermission($workspace, 'marketing.feedback.view', $answer->location_id), new Notice(
            trigger: 'feedback.negative',
            key: "feedback.negative:{$answer->id}",
            title: "Negative feedback from {$from}",
            body: implode(' - ', array_filter([Str::ucfirst($about), $answer->scoresInWords(), $answer->comment ? '"'.Str::limit($answer->comment, 160).'"' : null])),
            link: "/marketing/feedback/{$answer->id}",
            subject: $answer,
            email: true,
        ));
    }
}
