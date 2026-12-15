<?php

namespace App\Services\Api\Subscriptions;

use App\Models\User\CrmOpportunity;
use App\Models\User\CrmOpportunityItem;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\CrmOpportunityRepository;
use App\Services\Api\Crm\CrmOpportunityService;
use App\Services\Crm\OpportunityDocuments;
use App\Services\Shared\WorkspaceAccess;
use Illuminate\Validation\ValidationException;

/**
 * A subscription made from a CRM opportunity (Doc 20 Phase I3, section
 * 20.34): a won one the user sees, while CRM is on, not archived - as
 * OpportunityDocuments makes its sales documents. Its form starts from the
 * opportunity's contact, location, owner (its salesperson) and team, and the
 * quantities of its interested items; saved, the subscription keeps it - the
 * opportunity stays as it is, and may make as many as it needs. Its value
 * stays its own: they add nothing to it, or to the pipeline and forecast.
 */
class CustomerSubscriptionOpportunities
{
    public function __construct(
        protected OpportunityDocuments $documents,
        protected CrmOpportunityRepository $opportunities,
        protected CustomerSubscriptionSources $sources,
        protected WorkspaceAccess $access,
    ) {}

    /**
     * What a new subscription's form starts from, opened from opportunity
     * $id's page - none, unless $user may make one from it: its contact (if
     * a subscription may be theirs), its location (if the user may use it),
     * owner and team, its currency, and how much of each item it is
     * interested in.
     */
    public function prefill(Workspace $workspace, User $user, int $id): ?array
    {
        $opportunity = $this->documents->seen($workspace, $user, $id);

        if ($opportunity === null || $this->refusal($opportunity, null) !== null) {
            return null;
        }

        $opportunity = $this->opportunities->loadForDocuments($opportunity);
        $items       = [];

        foreach ($opportunity->interestedItems->whereNotNull('item_id') as $row) {
            /** @var CrmOpportunityItem $row */
            $items[$row->item_id] = bcadd($items[$row->item_id] ?? '0', (string) $row->quantity, 3);
        }

        return [
            'id'             => $opportunity->id,
            'name'           => $opportunity->name,
            'currency'       => $opportunity->currency,
            'customer'       => $this->sources->customer($opportunity->contact),
            'location_id'    => $opportunity->location_id !== null && $this->access->usesLocation($opportunity->location_id) ? $opportunity->location_id : null,
            'salesperson_id' => $opportunity->owner_id,
            'sales_team_id'  => $opportunity->sales_team_id,
            'items'          => array_map(fn (int $item, string $quantity) => ['item_id' => $item, 'quantity' => $quantity], array_keys($items), array_values($items)),
        ];
    }

    /** Opportunity $id, for a new subscription for contact $contactId - or why not: won, one $user sees, and its contact. */
    public function check(Workspace $workspace, User $user, int $id, int $contactId): CrmOpportunity
    {
        $opportunity = $this->documents->seen($workspace, $user, $id);
        $opportunity = $opportunity === null ? null : $this->opportunities->loadForDocuments($opportunity);
        $refusal     = $this->refusal($opportunity, $contactId);

        if ($refusal !== null) {
            throw ValidationException::withMessages([$refusal[0] => $refusal[1]]);
        }

        return $opportunity;
    }

    /** 'opportunity "Website Redesign"', as CRM's log names it - its service made only for a log line. */
    public function describe(CrmOpportunity $opportunity): string
    {
        return app(CrmOpportunityService::class)->describe($opportunity);
    }

    /**
     * Why a subscription cannot be made from $opportunity - one the user does
     * not see is null - for contact $contactId: [field, message], or null.
     *
     * @return array{0: string, 1: string}|null
     */
    private function refusal(?CrmOpportunity $opportunity, ?int $contactId): ?array
    {
        return match (true) {
            $opportunity === null                         => ['opportunity_id', 'Choose an opportunity you can see, while CRM is on.'],
            $opportunity->isArchived()                    => ['opportunity_id', 'This opportunity is archived. Restore it before making a subscription from it.'],
            $opportunity->status === CrmOpportunity::LOST => ['opportunity_id', 'This opportunity was lost. Reopen it and mark it won before making a subscription from it.'],
            $opportunity->status !== CrmOpportunity::WON  => ['opportunity_id', 'Mark this opportunity won before making a subscription from it.'],
            $contactId !== null && $contactId !== $opportunity->contact_id => [
                'contact_id', 'A subscription made from an opportunity is for its contact'.($opportunity->contact ? ", {$opportunity->contact->name}" : '').'.',
            ],
            default => null,
        };
    }
}
