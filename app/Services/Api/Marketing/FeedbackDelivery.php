<?php

namespace App\Services\Api\Marketing;

use App\Mail\MarketingCampaignMail;
use App\Models\User\Contact;
use App\Models\User\FeedbackRequest;
use App\Models\User\FeedbackTemplate;
use App\Models\User\MarketingConsent;
use App\Models\User\MarketingSuppression;
use App\Models\User\Workspace;
use App\Repositories\User\FeedbackRequestRepository;
use App\Repositories\User\MarketingConsentRepository;
use App\Repositories\User\MarketingSuppressionRepository;
use App\Services\Documents\DocumentFormat;
use App\Services\Shared\BusinessCalendar;
use App\Services\Shared\Features;
use App\Services\User\Apps\WorkspaceApps;
use App\Support\FeatureCatalog;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Doc 21 Phase I1a: a request for feedback e-mailed (21.29). It follows the
 * contact's communication preferences: none goes to an address on the
 * suppression list, to one who refused, withdrew or has not confirmed the
 * template's purpose by e-mail, nor - where the template says so - to one
 * who has not agreed to it. Looked at as it is asked, and again as it goes.
 * It comes under Marketing's sender, with an unsubscribe link and the
 * business's address. Sent again, it brings the same link.
 */
class FeedbackDelivery
{
    public function __construct(
        protected FeedbackRequestRepository $requests,
        protected MarketingSuppressionRepository $suppressions,
        protected MarketingConsentRepository $consents,
        protected MarketingSettingService $settings,
        protected MarketingEmailRenderer $renderer,
        protected MarketingUnsubscribeLinks $links,
        protected BusinessCalendar $calendar,
    ) {}

    /** Why $contact is not to be asked with $template - null when they may be. */
    public function obstacle(Workspace $workspace, FeedbackTemplate $template, ?Contact $contact): ?string
    {
        return $this->unreachable($workspace, $contact) ?? $this->declined($workspace, $template, $contact);
    }

    /** Why $contact is not to be asked whatever the template - null when they may be. */
    public function unreachable(Workspace $workspace, ?Contact $contact): ?string
    {
        if ($contact === null) {
            return 'The contact was deleted.';
        }

        if (! $contact->is_active || $contact->merged_into_id !== null) {
            return "{$contact->name} is deactivated.";
        }

        if (MarketingSuppression::normalize('email', $contact->email) === null) {
            return "{$contact->name} has no e-mail address.";
        }

        if ($this->suppressions->standingFor($workspace, $contact)->contains('channel', 'email')) {
            return "{$contact->name} is on the suppression list for e-mail.";
        }

        return null;
    }

    /**
     * The queue job's work: request $requestId's e-mail, while it waits - or
     * why it is not sent: Marketing turned off since, or the contact not to
     * be asked any more.
     */
    public function deliver(int $requestId): void
    {
        $request = $this->requests->findToSend($requestId);

        if ($request?->status !== FeedbackRequest::QUEUED) {
            return;
        }

        $workspace = $request->workspace;
        $why       = match (true) {
            ! WorkspaceApps::for($workspace)->has('marketing')          => 'Marketing was turned off before it went.',
            ! Features::enabled(FeatureCatalog::FEEDBACK, $workspace) => 'Feedback was not available for your business when it was to go.',
            default                                                     => $this->obstacle($workspace, $request->template, $request->contact),
        };

        if ($why !== null) {
            $this->notSent($request, $why);

            return;
        }

        $token   = $this->token($request);
        $expires = $this->calendar->today($workspace)->addDays($request->template->valid_days)->endOfDay();
        // Its link works as its e-mail arrives, not once it is marked as sent.
        $this->requests->update($request, ['token_hash' => hash('sha256', $token), 'address' => MarketingSuppression::normalize('email', $request->contact->email), 'expires_at' => $expires->utc()]);

        Mail::to(trim((string) $request->contact->email))->send($this->mail($workspace, $request, $expires->toDateString()));

        $this->requests->markSent($request);
    }

    /** The queue job's tries used up: request $requestId, still waiting, is not sent. */
    public function gaveUp(int $requestId): void
    {
        $request = $this->requests->findToSend($requestId);

        if ($request?->status === FeedbackRequest::QUEUED) {
            $this->notSent($request, 'The mail service did not take it.');
        }
    }

    /** $request not sent, for $why - or, where it went before, only its reminder: the link its first e-mail brought goes on working. */
    private function notSent(FeedbackRequest $request, string $why): void
    {
        $went = $request->sends > 0;

        $this->requests->settle($request, $went ? FeedbackRequest::SENT : FeedbackRequest::NOT_SENT, Str::limit($went ? "Its reminder was not sent: {$why}" : $why, FeedbackRequest::MAX_REASON - 3));
    }

    /** What $contact's word on $template's purpose, by e-mail, has against asking them - null for nothing. */
    public function declined(Workspace $workspace, FeedbackTemplate $template, Contact $contact): ?string
    {
        $purpose = $template->purpose;

        if ($purpose === null) {
            return $template->agreed_only ? 'The template asks only those who agreed, but names no consent purpose.' : null;
        }

        $answer = $this->consents->standing($workspace, 'contact_id', $contact->id, $purpose->id, 'email');
        $lapsed = $answer?->expires_on !== null && $answer->expires_on->toDateString() < $this->calendar->today($workspace)->toDateString();

        return match (true) {
            $answer?->status === MarketingConsent::REFUSED   => "{$contact->name} said no to {$purpose->name} by e-mail.",
            $answer?->status === MarketingConsent::WITHDRAWN => "{$contact->name} withdrew their consent to {$purpose->name} by e-mail.",
            $answer?->status === MarketingConsent::PENDING   => "{$contact->name} has not confirmed {$purpose->name} by e-mail yet.",
            ! $template->agreed_only                         => null,
            $answer === null                                 => "{$contact->name} has not agreed to {$purpose->name} by e-mail, which this template asks for.",
            $lapsed                                          => "{$contact->name}'s consent to {$purpose->name} by e-mail has expired.",
            default                                          => null,
        };
    }

    /** $request's e-mail: the template's words, what it is about, the button to its page and until when it works. */
    private function mail(Workspace $workspace, FeedbackRequest $request, string $lastDay): MarketingCampaignMail
    {
        ['name' => $sender, 'reply_to' => $replyTo] = $this->settings->senderOf($workspace);

        $template = $request->template;
        $format   = new DocumentFormat($workspace->date_format ?? 'd M Y', $workspace->number_format ?? 'comma_dot');
        $values   = [...$this->renderer->values($request->contact, $sender), 'about' => $request->subjectInWords($sender)];
        $values['first_name'] ??= $values['name'];
        $subject     = $this->renderer->plain($template->subject, $values);
        $unsubscribe = $this->links->make($workspace, $request->contact->email, $request->contact_id, $sender, 'feedback');
        $known       = $request->contact->role === Contact::ROLE_SUPPLIER ? 'contact' : 'customer';

        $body = view('emails.feedback-request', [
            'paragraphs' => preg_split('/\R{2,}/', trim($this->renderer->plain($template->message, $values))) ?: [],
            'about'      => $request->subject_label,
            'link'       => $this->link($request),
            'last_day'   => $format->date($lastDay),
        ])->render();

        return new MarketingCampaignMail(
            // A second e-mail about the same thing says so.
            $request->sends > 0 ? "Reminder: {$subject}" : $subject,
            $this->renderer->framed($workspace, $subject, $sender, $body, "You get this e-mail because you are a {$known} of {$sender}.", $unsubscribe),
            $sender,
            $replyTo,
            $unsubscribe,
        );
    }

    /** The address of $request's page: its link. */
    public function link(FeedbackRequest $request): string
    {
        return rtrim((string) config('app.url'), '/').route('feedback.show', $this->token($request), false);
    }

    /** $request's link's token: the same each time it is sent, so its first e-mail's link goes on working - kept only hashed. */
    private function token(FeedbackRequest $request): string
    {
        return substr(hash_hmac('sha256', "feedback-request:{$request->id}", (string) config('app.key')), 0, 48);
    }
}
