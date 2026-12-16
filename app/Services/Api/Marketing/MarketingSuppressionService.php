<?php

namespace App\Services\Api\Marketing;

use App\Models\User\Contact;
use App\Models\User\MarketingConsent;
use App\Models\User\MarketingSuppression;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\ContactRepository;
use App\Repositories\User\MarketingSuppressionRepository;
use App\Services\Api\Crm\CrmConsentService;
use App\Services\Api\Sales\RefusesConflicts;
use App\Services\Shared\ActivityLogService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The suppression list (Doc 21 section 21.7 - Phase A2a): who no marketing
 * reaches on a channel, and why. Added in Settings → Marketing, Loyalty and
 * Engagement, or from a contact's page; removed only with a reason, and kept
 * with it. Kept, and still enforced, while Marketing is off.
 */
class MarketingSuppressionService
{
    use RefusesConflicts;

    public function __construct(
        protected MarketingSuppressionRepository $suppressions,
        protected ContactRepository $contacts,
        protected CrmConsentService $consents,
    ) {}

    public function page(Workspace $workspace, array $filters): LengthAwarePaginator
    {
        return $this->suppressions->page($workspace, $filters);
    }

    /** An address or number put on the list by $user; $data is validated (see AddSuppressionRequest). */
    public function add(Workspace $workspace, User $user, array $data): MarketingSuppression
    {
        return $this->store($workspace, $user, $data, MarketingSuppression::normalize($data['channel'], $data['address']), null);
    }

    /**
     * Contact $id put on the list for $data['channel'] by $user: their
     * address on it - the e-mail, or the phone, else the alternative one -
     * and the contact, so a changed address stays blocked for them. The
     * contact's consent, as its card shows it.
     */
    public function addForContact(Workspace $workspace, User $user, int $id, array $data): array
    {
        $contact = $this->contact($workspace, $id);

        if ($contact->isMerged()) {
            $this->refuse('This contact was merged into another: suppress it there.');
        }

        $address = match ($data['channel']) {
            'email' => $contact->email,
            'push'  => null,
            default => $contact->phone ?: $contact->alt_phone,
        };

        $this->store($workspace, $user, $data, MarketingSuppression::normalize($data['channel'], $address), $contact);

        return $this->consents->index($workspace, $user, 'contact', $contact->id);
    }

    /** Entry $id taken off the list by $user for $reason: kept, with who removed it, when and why. */
    public function remove(Workspace $workspace, User $user, int $id, string $reason): MarketingSuppression
    {
        $suppression = $this->suppressions->findFor($workspace, $id) ?? abort(404, 'Not found on your suppression list.');

        if ($suppression->removed_at !== null) {
            $this->refuse('It was taken off the suppression list already.');
        }

        return DB::transaction(function () use ($suppression, $user, $reason) {
            $suppression = $this->suppressions->update($suppression, ['removed_at' => now(), 'removed_by' => $user->id, 'removal_reason' => $reason]);

            ActivityLogService::record('updated', 'Removed '.$this->who($suppression).' from the suppression list for '.MarketingConsent::CHANNEL_NAMES[$suppression->channel].": {$reason}", $suppression, ['source' => 'api']);

            return $suppression;
        });
    }

    /** Entry $suppressionId - one that reaches contact $id - removed as remove() does: the contact's consent, as its card shows it. */
    public function removeForContact(Workspace $workspace, User $user, int $id, int $suppressionId, string $reason): array
    {
        $contact = $this->contact($workspace, $id);

        if (! $this->suppressions->standingFor($workspace, $contact)->contains('id', $suppressionId)) {
            abort(404, 'Not on the suppression list for this contact.');
        }

        $this->remove($workspace, $user, $suppressionId, $reason);

        return $this->consents->index($workspace, $user, 'contact', $contact->id);
    }

    private function store(Workspace $workspace, User $user, array $data, ?string $address, ?Contact $contact): MarketingSuppression
    {
        $channel = $data['channel'];

        if ($address === null && $contact === null) {
            throw ValidationException::withMessages(['address' => 'Enter the e-mail address or number to suppress.']);
        }

        if ($this->suppressions->standing($workspace, $channel, $address, $contact?->id)) {
            throw ValidationException::withMessages([$contact ? 'channel' : 'address' => ($address ?? $contact->name).' is on the suppression list for '.MarketingConsent::CHANNEL_NAMES[$channel].' already.']);
        }

        return DB::transaction(function () use ($workspace, $user, $data, $channel, $address, $contact) {
            $suppression = $this->suppressions->create([
                'workspace_id' => $workspace->id,
                'channel'      => $channel,
                'address'      => $address,
                'contact_id'   => $contact?->id,
                'reason'       => $data['reason'],
                'note'         => filled($data['note'] ?? null) ? trim($data['note']) : null,
                'added_by'     => $user->id,
            ]);

            ActivityLogService::record('created', 'Added '.$this->who($suppression).' to the suppression list for '.MarketingConsent::CHANNEL_NAMES[$channel].': '.MarketingSuppression::REASONS[$suppression->reason], $suppression, ['source' => 'api']);

            return $suppression;
        });
    }

    private function contact(Workspace $workspace, int $id): Contact
    {
        return $this->contacts->findFor($workspace, $id) ?? abort(404, 'Contact not found.');
    }

    /** How the Activity Log names an entry: its address, with its contact's name where it has one. */
    private function who(MarketingSuppression $suppression): string
    {
        return match (true) {
            $suppression->address !== null && $suppression->contact !== null => "{$suppression->address} ({$suppression->contact->name})",
            $suppression->address !== null                                   => $suppression->address,
            default                                                          => (string) $suppression->contact?->name,
        };
    }
}
