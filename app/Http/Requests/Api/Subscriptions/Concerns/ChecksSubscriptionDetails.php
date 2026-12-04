<?php

namespace App\Http\Requests\Api\Subscriptions\Concerns;

use App\Models\User\Contact;
use App\Models\User\CustomerSubscription;
use App\Models\User\SalesDocument;
use App\Repositories\User\SalesTeamRepository;
use App\Support\Countries;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * A subscription's details (Doc 20 Phases B1 and B2), as its draft's form and
 * an active subscription's details both send them: how its invoices are made,
 * payment terms (none: the customer's), the customer's reference and notes,
 * its salesperson - the business's owner or an active member - and a sales
 * team switched on, and its own billing address (none: its customer's).
 */
trait ChecksSubscriptionDetails
{
    /** The rules of its details. */
    protected function detailRules(): array
    {
        return [
            'invoice_method'               => ['required', Rule::in(CustomerSubscription::INVOICE_METHODS)],
            'payment_terms'                => ['nullable', 'integer', 'min:0', 'max:'.Contact::MAX_PAYMENT_TERMS],
            'customer_reference'           => ['nullable', 'string', 'max:100'],
            'notes'                        => ['nullable', 'string', 'max:5000'],
            'salesperson_id'               => ['nullable', 'integer'],
            'sales_team_id'                => ['nullable', 'integer'],
            'billing_address'              => ['nullable', 'array:'.implode(',', SalesDocument::ADDRESS_PARTS)],
            'billing_address.line1'        => ['nullable', 'string', 'max:255'],
            'billing_address.line2'        => ['nullable', 'string', 'max:255'],
            'billing_address.city'         => ['nullable', 'string', 'max:100'],
            'billing_address.state'        => ['nullable', 'string', 'max:100'],
            'billing_address.postal_code'  => ['nullable', 'string', 'max:20'],
            'billing_address.country'      => ['nullable', Rule::in(Countries::codes())],
        ];
    }

    /**
     * Its salesperson and team are the business's own - as a sales
     * document's: a member who has left and a team switched off since are
     * kept; the form offers the active ones.
     */
    public function after(): array
    {
        return [
            function (Validator $validator) {
                $workspace = $this->attributes->get('workspace');
                $teams     = app(SalesTeamRepository::class);

                if ($this->filled('salesperson_id') && ! $teams->isMember($workspace, (int) $this->input('salesperson_id'))) {
                    $validator->errors()->add('salesperson_id', 'Choose a member of this business.');
                }

                if ($this->filled('sales_team_id') && ! $teams->find($workspace, (int) $this->input('sales_team_id'))) {
                    $validator->errors()->add('sales_team_id', 'Choose one of the business\'s sales teams.');
                }
            },
        ];
    }
}
