<?php

namespace App\Services\Api\Marketing;

use App\Mail\MarketingCampaignMail;
use App\Models\User\MarketingCampaign;
use App\Models\User\MarketingCampaignMessage;
use App\Models\User\MarketingSuppression;
use App\Models\User\Workspace;
use App\Repositories\User\MarketingCampaignMessageRepository;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * One marketing e-mail sent (Doc 21 Phases C3a, C4a and D1): a campaign's
 * recipient re-checked as it goes, then sent with its unsubscribe link and
 * its tracking. Since Phase E1, a journey's e-mail step's too - through
 * that step's own campaign.
 */
class MarketingMessageDelivery
{
    public function __construct(
        protected MarketingCampaignMessageRepository $messages,
        protected MarketingEmailRenderer $renderer,
        protected MarketingUnsubscribeLinks $links,
        protected MarketingSendingControls $controls,
    ) {}

    /**
     * $message sent - true - or skipped, its recipient no longer to be sent
     * it; or the mail service refusing it, left Queued for its next try, or,
     * its tries used up, failed. $after follows its message: a journey's
     * cart or subscription (Phase E3a).
     */
    public function deliver(Workspace $workspace, MarketingCampaign $campaign, MarketingCampaignMessage $message, string $today, string $sender, array $controls, string $after = ''): bool
    {
        $contact = $message->contact;
        $version = $message->version;
        $skip    = match (true) {
            $contact === null || ! $contact->is_active || $contact->merged_into_id !== null => 'Its contact was deleted, merged or deactivated.',
            MarketingSuppression::normalize('email', $contact->email) !== $message->address => 'Its contact\'s e-mail address changed.',
            ! $this->messages->stillAgreed($workspace, $contact->id, $campaign->consent_purpose_id, $today) => 'No longer to be sent marketing by e-mail: unsubscribed, on the suppression list, or its consent withdrawn.',
            $version === null || $campaign->template === null => 'Its template version was deleted.',
            // Phase C4a (21.18): a country campaigns are not sent to, and the frequency cap.
            in_array($contact->billing_country, $controls['countries'], true) => 'Its contact is now in '.$this->controls->countryNames([$contact->billing_country]).', where campaigns are not sent.',
            $this->controls->capped($workspace, $controls, $message->address) => 'Its address already had '.$this->controls->capText($controls).', the frequency cap.',
            default => null,
        };

        if ($skip !== null) {
            $this->messages->update($message, ['status' => MarketingCampaignMessage::SKIPPED, 'retry_at' => null, 'failure_reason' => $skip]);

            return false;
        }

        $link   = $this->links->make($workspace, $message->address, $contact->id, $sender, 'campaign', $message->id);
        // Phase D1 (21.16): its own tracking token, which its open image and its links name - as Settings allow.
        $token    = Str::random(40);
        $tracking = ['token' => $token, 'opens' => $controls['track_opens'], 'clicks' => $controls['track_clicks']];
        $email    = $this->renderer->email($workspace, $campaign->template, $version->language, $version->subject, (string) $version->content, $version->fallbacks ?? [], $contact, $campaign->purpose?->name, $link, $tracking, $after);

        if ($email['missing'] !== []) {
            $this->messages->update($message, ['status' => MarketingCampaignMessage::SKIPPED, 'subject' => Str::limit($email['subject'], 250), 'retry_at' => null, 'failure_reason' => $this->lacking($email['missing'])]);

            return false;
        }

        $attempts = $message->attempts + 1;

        try {
            $sent = Mail::to($message->address)->send(new MarketingCampaignMail($email['subject'], $email['html'], $email['sender_name'], $email['reply_to'], $link));

            $this->messages->update($message, [
                'status'             => MarketingCampaignMessage::SENT,
                'subject'            => Str::limit($email['subject'], 250),
                'sent_at'            => now(),
                'provider_reference' => $sent?->getMessageId(),
                'attempts'           => $attempts,
                'retry_at'           => null,
                'failure_reason'     => null,
                'token_hash'         => $tracking['opens'] || $tracking['clicks'] ? hash('sha256', $token) : null,
                'links'              => $email['links'] !== [] ? $email['links'] : null,
            ]);

            return true;
        } catch (Throwable $error) {
            report($error);

            // Phase C4a: tried again, 15 minutes on, while the business's tries last (21.18: not indefinitely).
            $retryAt = $this->controls->retryAt($controls, $attempts);

            $this->messages->update($message, [
                'status'         => $retryAt ? MarketingCampaignMessage::QUEUED : MarketingCampaignMessage::FAILED,
                'subject'        => Str::limit($email['subject'], 250),
                'attempts'       => $attempts,
                'retry_at'       => $retryAt,
                'failure_reason' => Str::limit('The mail service refused it: '.$error->getMessage(), MarketingCampaignMessage::MAX_REASON - 3),
            ]);

            return false;
        }
    }

    /** Why a recipient lacking $variables is skipped. */
    public function lacking(array $variables): string
    {
        $names = collect($variables)->map(fn (string $variable) => MarketingEmailRenderer::VARIABLES[$variable] ?? $variable)->join(', ', ' and ');

        return "No {$names}, which its e-mail uses without a fallback.";
    }
}
