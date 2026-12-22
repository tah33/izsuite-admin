<?php

namespace App\Services\Api\Marketing;

use App\Models\User\MarketingConsent;
use App\Models\User\MarketingEngagement;
use App\Models\User\MarketingJourneyEnrolment;
use App\Models\User\MarketingSuppression;
use App\Models\User\MarketingUnsubscribeLink;
use App\Models\User\Workspace;
use App\Repositories\User\MarketingConsentRepository;
use App\Repositories\User\MarketingEngagementRepository;
use App\Repositories\User\MarketingJourneyEnrolmentRepository;
use App\Repositories\User\MarketingSuppressionRepository;
use App\Repositories\User\MarketingUnsubscribeLinkRepository;
use App\Services\Shared\ActivityLogService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The unsubscribe link in each marketing e-mail (Doc 21 Phase A2b; section
 * 21.6: "Opt-out is applied immediately"). Made as the e-mail is; its page
 * asks first - a link a mail scanner opens unsubscribes no one - then,
 * asked, or by a mail provider's one-click unsubscribe, puts the address on
 * the suppression list as Unsubscribed and withdraws every consent given by
 * e-mail standing for a contact with that address. Marketing on or off: an
 * opt-out is kept, and enforced, either way.
 */
class MarketingUnsubscribeLinks
{
    public function __construct(
        protected MarketingUnsubscribeLinkRepository $links,
        protected MarketingSuppressionRepository $suppressions,
        protected MarketingConsentRepository $consents,
        protected MarketingEngagementRepository $engagements,
        protected MarketingJourneyEnrolmentRepository $journeyEnrolments,
    ) {}

    /**
     * A new link for an e-mail from $workspace to $address - contact
     * $contactId's, if known - under $sender's name, sent by $source (one of
     * MarketingUnsubscribeLink::SOURCES): where it opens, at the API's own
     * address (APP_URL), as a secure link does.
     */
    public function make(Workspace $workspace, string $address, ?int $contactId, string $sender, string $source, ?int $messageId = null): string
    {
        $token = Str::random(48);

        $this->links->create([
            'workspace_id' => $workspace->id,
            'channel'      => 'email',
            'address'      => MarketingSuppression::normalize('email', $address),
            'contact_id'   => $contactId,
            'sender'       => $sender,
            'source'       => $source,
            // Phase D1: the campaign e-mail it comes in, whose unsubscribe it then is.
            'message_id'   => $messageId,
            'token_hash'   => hash('sha256', $token),
        ]);

        return rtrim((string) config('app.url'), '/').route('marketing.unsubscribe', $token, false);
    }

    /** What link $token's page shows - whose e-mails, to which address, and whether it is unsubscribed - or null for no such link. */
    public function page(string $token): ?array
    {
        $link = $this->links->findByToken($token);

        return $link ? $this->shown($link, $token, $this->standing($link) !== null, false) : null;
    }

    /**
     * Link $token followed: its address put on the suppression list, unless
     * an entry stands there for it already, and the consents given by e-mail
     * standing for contacts with that address - or for the link's contact -
     * withdrawn, each logged; from Phase A2c those waiting to be confirmed
     * too. Its page, or null for no such link.
     */
    public function unsubscribe(string $token): ?array
    {
        $link = $this->links->findByToken($token);

        if (! $link) {
            return null;
        }

        $changed = DB::transaction(function () use ($link) {
            $link      = $this->links->locked($link);
            $workspace = $link->workspace;
            $how       = 'the link in '.(MarketingUnsubscribeLink::SOURCES[$link->source] ?? 'an e-mail')." from {$link->sender}";
            $added     = $this->standing($link) === null;

            if ($added) {
                $entry = $this->suppressions->create([
                    'workspace_id' => $workspace->id,
                    'channel'      => $link->channel,
                    'address'      => $link->address,
                    'contact_id'   => $link->contact_id,
                    'reason'       => 'unsubscribed',
                    'note'         => 'Unsubscribed through '.$how,
                    'added_by'     => null,
                    // Phase J2: what the Unsubscribe Report puts it down to.
                    'unsubscribe_link_id' => $link->id,
                ]);

                ActivityLogService::recordCustomer($workspace, 'created', "{$link->address} unsubscribed from marketing by e-mail through {$how}: added to the suppression list", $entry);
            }

            $given = $this->consents->agreedByEmail($workspace, $link->address, $link->contact_id, $link->channel);

            foreach ($given->groupBy('contact_id') as $theirs) {
                $purposes = $theirs->map(fn (MarketingConsent $consent) => $consent->purpose?->name)->filter()->implode(', ');
                $contact  = $theirs->first()->contact;

                foreach ($theirs as $consent) {
                    $this->consents->update($consent, ['status' => MarketingConsent::WITHDRAWN, 'withdrawn_at' => now(), 'withdrawn_by' => null, 'withdrawal_note' => 'Unsubscribed through '.$how]);
                }

                ActivityLogService::recordCustomer($workspace, 'updated', "Recorded marketing consent withdrawn for {$purposes} by e-mail: {$contact->name} unsubscribed through {$how}", $contact);
            }

            $this->links->markUsed($link);

            // Doc 21 Phase E1 (21.19): the contacts with that address leave the journeys they are in.
            $contacts = array_unique(array_filter([$link->contact_id, ...$this->journeyEnrolments->contactsWithAddress($workspace->id, $link->address)]));
            $this->journeyEnrolments->exitContacts($workspace->id, $contacts, MarketingJourneyEnrolment::UNSUBSCRIBED);
            $changed = $added || $given->isNotEmpty();

            // Phase D1: through a campaign e-mail, an unsubscribe that changed something is that e-mail's (21.16) - once.
            $message = $changed && $link->message_id ? $this->engagements->message($link->message_id) : null;

            if ($message && ! $this->engagements->has($message, MarketingEngagement::UNSUBSCRIBE)) {
                $this->engagements->record($message, MarketingEngagement::UNSUBSCRIBE);
            }

            return $changed;
        });

        return $this->shown($link, $token, true, ! $changed);
    }

    /** The entry standing on the suppression list for $link's address, if one does - for any reason. */
    private function standing(MarketingUnsubscribeLink $link): ?MarketingSuppression
    {
        return $this->suppressions->standing($link->workspace, $link->channel, $link->address, null);
    }

    /** The page's words: $already when following it changed nothing - it was done before. */
    private function shown(MarketingUnsubscribeLink $link, string $token, bool $unsubscribed, bool $already): array
    {
        return ['token' => $token, 'sender' => $link->sender, 'address' => MarketingSuppression::masked($link->address), 'unsubscribed' => $unsubscribed, 'already' => $already];
    }

}
