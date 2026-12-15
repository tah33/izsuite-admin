<?php

namespace App\Services\Api\Subscriptions;

use App\Jobs\SendDocumentEmail;
use App\Models\User\CustomerSubscription;
use App\Models\User\DocumentEmail;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\CustomerPortalLinkRepository;
use App\Repositories\User\CustomerSubscriptionRepository;
use App\Repositories\User\DocumentEmailRepository;
use App\Repositories\User\EmailSettingRepository;
use App\Services\Api\Sales\RefusesConflicts;
use App\Services\Documents\DocumentEmailText;
use App\Services\Documents\DocumentPdf;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\WorkspaceAccess;

/**
 * A subscription's confirmation (Doc 20 section 20.29 - Phase H3): what it
 * bills and when, as a PDF in the invoice's template, for one that has begun
 * - a draft has nothing to confirm yet - and e-mailed with it to its
 * customer, the text from Settings → Email ("Subscription Confirmation") to
 * read over first. Each e-mail is written down - queued, then sent or failed
 * - and shows on its page; the Activity Log says who sent it, and to whom.
 * Its customer sees the same PDF from their portal (CustomerPortal).
 */
class CustomerSubscriptionDocuments
{
    use RefusesConflicts;

    public function __construct(
        protected CustomerSubscriptionRepository $subscriptions,
        protected CustomerPortalLinkRepository $links,
        protected CustomerPortalLinks $portalLinks,
        protected DocumentEmailRepository $emails,
        protected EmailSettingRepository $emailSettings,
        protected DocumentEmailText $emailText,
        protected DocumentPdf $documentPdf,
        protected WorkspaceAccess $access,
    ) {}

    /** @return array{0: string, 1: string} subscription $id's confirmation: its file name and PDF */
    public function pdf(Workspace $workspace, int $id): array
    {
        return $this->documentPdf->subscription($workspace, $this->begun($workspace, $id));
    }

    /** @return array{to: ?string, subject: string, body: string, reminder: bool} what its e-mail form starts with: to its customer */
    public function emailDraft(Workspace $workspace, int $id): array
    {
        $subscription = $this->begun($workspace, $id);
        $template     = $this->emailSettings->forWorkspace($workspace)->template('subscription');
        $values       = $this->values($workspace, $subscription);

        return [
            'to'       => $subscription->contact?->email ?: null,
            'subject'  => $this->emailText->fill($template['subject'], $values),
            'body'     => $this->emailText->fill($template['body'], $values),
            'reminder' => false,
        ];
    }

    /** $data is validated (see SendDocumentEmailRequest): written down as queued, and handed to the queue with its PDF to make. It, its e-mails among it. */
    public function email(Workspace $workspace, int $id, User $user, array $data): CustomerSubscription
    {
        $subscription = $this->begun($workspace, $id);
        $values       = $this->values($workspace, $subscription);
        $email        = $this->emails->create($workspace, $subscription, [
            'kind'    => DocumentEmail::DOCUMENT,
            'to'      => $data['to'],
            'cc'      => $data['cc'] ?? [],
            'subject' => mb_substr($this->emailText->fill($data['subject'], $values), 0, 255),
            'sent_by' => $user->id,
        ]);

        SendDocumentEmail::dispatch($email->id, $this->emailText->fill($data['body'], $values));

        ActivityLogService::record('updated', "Emailed subscription {$subscription->number}'s confirmation to {$data['to']}", $subscription, ['source' => 'api']);

        return $this->subscriptions->loadShown($subscription);
    }

    /** Subscription $id at the member's locations, one that has begun, with what its confirmation shows. */
    private function begun(Workspace $workspace, int $id): CustomerSubscription
    {
        $subscription = $this->subscriptions->findFor($workspace, $id, $this->access->locations()) ?? abort(404, 'Subscription not found.');

        if ($subscription->status === CustomerSubscription::DRAFT) {
            $this->refuse('Activate it first: a draft has nothing to confirm yet.');
        }

        return $this->subscriptions->loadForDocument($subscription);
    }

    /** What its e-mail's placeholders stand for - {document_link} its customer's portal, while a link works. */
    private function values(Workspace $workspace, CustomerSubscription $subscription): array
    {
        $link = $this->links->liveFor($workspace, $subscription->contact_id);

        return $this->emailText->forSubscription($workspace, $subscription, $link ? $this->portalLinks->url($link) : null);
    }
}
