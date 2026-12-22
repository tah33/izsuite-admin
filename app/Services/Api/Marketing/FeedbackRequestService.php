<?php

namespace App\Services\Api\Marketing;

use App\Jobs\SendFeedbackRequest;
use App\Models\User\Contact;
use App\Models\User\FeedbackRequest;
use App\Models\User\FeedbackTemplate;
use App\Models\User\MarketingSuppression;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\ContactRepository;
use App\Repositories\User\FeedbackRequestRepository;
use App\Repositories\User\FeedbackTemplateRepository;
use App\Services\Api\Sales\RefusesConflicts;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\LocationAccess;
use App\Services\Shared\WorkspaceAccess;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Doc 21 Phase I1a: customers asked for feedback (21.29), under Ask for
 * Feedback - a contact, with a template, about one of their sales,
 * deliveries, items or subscriptions, or the business. Its e-mail goes
 * through the queue. No one is pestered: nobody is asked about the same
 * thing while a request on it is open, nor again about a sale or a delivery
 * they answered on; one is sent again a day later at the soonest, and three
 * times at most. Cancelled, its link stops working.
 */
class FeedbackRequestService
{
    use RefusesConflicts;

    /** Asked about once: answered, they are not asked again - the rest may be, as a customer buys again. */
    private const ONCE = [FeedbackRequest::SALE, FeedbackRequest::DELIVERY];

    public function __construct(
        protected FeedbackRequestRepository $requests,
        protected FeedbackTemplateRepository $templates,
        protected ContactRepository $contacts,
        protected FeedbackSubjects $subjects,
        protected FeedbackDelivery $delivery,
        protected WorkspaceAccess $access,
        protected LocationAccess $locationAccess,
    ) {}

    /** A page of the requests at the signed-in user's locations. */
    public function page(Workspace $workspace, array $filters): LengthAwarePaginator
    {
        return $this->requests->list($workspace, [...$filters, 'location_ids' => $this->access->locations()], (int) ($filters['page'] ?? 1));
    }

    /**
     * What asking contact $contactId offers: each active template, with why
     * they are not to be asked with it, if so, and what they can be asked
     * about.
     *
     * @return array{contact: Contact, templates: list<array{template: FeedbackTemplate, refused: ?string}>, subjects: array<string, list<array>>}
     */
    public function offer(Workspace $workspace, int $contactId): array
    {
        $contact     = $this->contacts->findFor($workspace, $contactId) ?? abort(404, 'Contact not found.');
        $unreachable = $this->delivery->unreachable($workspace, $contact);

        return [
            'contact'   => $contact,
            'templates' => $this->templates->activeFor($workspace)
                ->map(fn (FeedbackTemplate $template) => ['template' => $template, 'refused' => $unreachable ?? $this->delivery->declined($workspace, $template, $contact)])
                ->all(),
            'subjects'  => $this->subjects->offered($workspace, $contact),
        ];
    }

    /** A contact asked; $data is validated (see AskForFeedbackRequest). */
    public function ask(Workspace $workspace, User $user, array $data): FeedbackRequest
    {
        $template = $this->templates->findFor($workspace, (int) $data['template_id']);
        $contact  = $this->contacts->findFor($workspace, (int) $data['contact_id']);

        if (! $template?->is_active) {
            throw ValidationException::withMessages(['template_id' => 'Choose one of your feedback templates that is on.']);
        }

        if ($contact === null) {
            throw ValidationException::withMessages(['contact_id' => 'Choose one of your contacts.']);
        }

        if ($why = $this->delivery->obstacle($workspace, $template, $contact)) {
            throw ValidationException::withMessages(['contact_id' => $why]);
        }

        $about   = $data['about'];
        $subject = $this->subjects->find($workspace, $contact, $about, $data['subject_type'] ?? null, isset($data['subject_id']) ? (int) $data['subject_id'] : null);

        return DB::transaction(function () use ($workspace, $user, $template, $contact, $about, $subject) {
            $this->askedOnce($workspace, $contact, $about, $subject['type'], $subject['id']);

            $request = $this->requests->create([
                'workspace_id'  => $workspace->id,
                'template_id'   => $template->id,
                'contact_id'    => $contact->id,
                'address'       => MarketingSuppression::normalize('email', $contact->email),
                'about'         => $about,
                'subject_type'  => $subject['type'],
                'subject_id'    => $subject['id'],
                'subject_label' => $subject['label'],
                // Asked by someone of some locations only, one at no location is at theirs, so they see it.
                'location_id'   => $subject['location_id'] ?? ($this->access->locations() === null ? null : $this->locationAccess->defaultFor($workspace)),
                'status'        => FeedbackRequest::QUEUED,
                'created_by'    => $user->id,
            ]);

            ActivityLogService::record('created', "Asked {$contact->name} for feedback on {$request->subjectInWords()}", $request, ['source' => 'api', 'template' => $template->name]);
            SendFeedbackRequest::dispatch($request->id)->afterCommit();

            return $this->find($workspace, $request->id);
        });
    }

    /** Request $id sent once more - a reminder, with the same link, its days starting again - or tried again where it did not go. */
    public function sendAgain(Workspace $workspace, int $id): FeedbackRequest
    {
        $found = $this->find($workspace, $id);

        return DB::transaction(function () use ($workspace, $found) {
            $request = $this->requests->locked($found);

            if (! $request->canSendAgain()) {
                $this->refuse(match ($request->status) {
                    FeedbackRequest::ANSWERED  => 'It is answered already.',
                    FeedbackRequest::CANCELLED => 'It was cancelled: ask them anew.',
                    FeedbackRequest::QUEUED    => 'It is on its way.',
                    default                    => 'It went '.FeedbackRequest::MAX_SENDS.' times already.',
                });
            }

            if ($request->status === FeedbackRequest::SENT && $request->sent_at->gt(now()->subHours(FeedbackRequest::AGAIN_AFTER))) {
                $this->refuse('It went less than a day ago: send it again tomorrow.');
            }

            $template = $this->templates->findFor($workspace, $request->template_id);

            if (! $template->is_active) {
                $this->refuse('Its template is turned off.');
            }

            $contact = $request->contact_id === null ? null : $this->contacts->findFor($workspace, $request->contact_id);

            if ($why = $this->delivery->obstacle($workspace, $template, $contact)) {
                $this->refuse($why);
            }

            // Asked about it anew since this one's days were over.
            $this->askedOnce($workspace, $contact, $request->about, $request->subject_type, $request->subject_id, $request->id);

            $this->requests->update($request, ['status' => FeedbackRequest::QUEUED, 'reason' => null]);
            ActivityLogService::record('updated', "Asked {$contact->name} again for feedback on {$request->subjectInWords()}", $request, ['source' => 'api']);
            SendFeedbackRequest::dispatch($request->id)->afterCommit();

            return $this->find($workspace, $request->id);
        });
    }

    /** Request $id cancelled: not sent, if it still waits, and its link no longer takes an answer. */
    public function cancel(Workspace $workspace, int $id): FeedbackRequest
    {
        $found = $this->find($workspace, $id);

        return DB::transaction(function () use ($workspace, $found) {
            $request = $this->requests->locked($found);

            if (! $request->canCancel()) {
                $this->refuse(match ($request->shownStatus()) {
                    FeedbackRequest::ANSWERED  => 'It is answered already.',
                    FeedbackRequest::CANCELLED => 'It is cancelled already.',
                    FeedbackRequest::EXPIRED   => 'Its days are over: it takes no answer.',
                    default                    => 'It was not sent.',
                });
            }

            $this->requests->update($request, ['status' => FeedbackRequest::CANCELLED, 'cancelled_at' => now()]);
            ActivityLogService::record('updated', 'Cancelled the request to '.($request->contact?->name ?? $request->address)." for feedback on {$request->subjectInWords()}", $request, ['source' => 'api']);

            return $this->find($workspace, $request->id);
        });
    }

    /**
     * Refused while $contact has another request open about the same thing -
     * or, for what is asked about once, answered one; $except is the one sent
     * again. Their row is held, so two asking them at once ask once.
     */
    private function askedOnce(Workspace $workspace, Contact $contact, string $about, ?string $type, ?int $id, ?int $except = null): void
    {
        $this->requests->holdContact($contact);
        $standing = $this->requests->standing($workspace, $contact->id, $about, $type, $id, in_array($about, self::ONCE, true), $except);

        if ($standing !== null) {
            $this->refuse($standing->status === FeedbackRequest::ANSWERED
                ? "{$contact->name} answered about it already."
                : "{$contact->name} was asked about it already, and can still answer. Send that request again, or cancel it first.");
        }
    }

    private function find(Workspace $workspace, int $id): FeedbackRequest
    {
        return $this->requests->findFor($workspace, $id) ?? abort(404, 'Request not found.');
    }
}
