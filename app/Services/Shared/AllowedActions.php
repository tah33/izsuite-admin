<?php

namespace App\Services\Shared;

use App\Enums\DocumentType;
use App\Enums\Edition;
use App\Models\User\Workspace;
use App\Repositories\User\CrmSettingRepository;
use App\Repositories\User\SalesSettingRepository;
use App\Services\User\Apps\WorkspaceApps;
use Illuminate\Http\Request;

/**
 * The actions a record offers (Doc 12 section 13), less those the signed-in
 * user's role does not allow - so a page shows only the buttons that work.
 * The API refuses the rest on its own (EnsurePermission); this only keeps
 * them off the page.
 *
 * Each action needs one permission, or - a list - all of them: an invoice's
 * refund is a credit note and a refund at once.
 */
class AllowedActions
{
    public function __construct(
        protected WorkspaceAccess $access,
    ) {}

    /**
     * A sales document's actions, by its kind. On Sales Lite a sales order -
     * the full Sales app's (Doc 16 Phase B) - offers none, as it is only read,
     * and nothing converts to one.
     */
    public function sales(DocumentType $type, array $actions): array
    {
        $kind = $type->permissionGroup();

        if (! $this->fullSales()) {
            $actions = $type->edition() === Edition::Full ? [] : array_values(array_diff($actions, ['convert_to_sales_order', 'apply_credit']));
        }

        // Advances are taken only where Settings > Sales has them on (Doc 16 section 16.15).
        if (in_array('record_advance', $actions, true) && ! $this->advancesOn()) {
            $actions = array_values(array_diff($actions, ['record_advance']));
        }

        // A subscription is made from a quotation or order only while Subscriptions is on (Doc 20 Phase I2b).
        if (in_array('create_subscription', $actions, true) && ! $this->subscriptionsOn()) {
            $actions = array_values(array_diff($actions, ['create_subscription']));
        }

        // A gift card pays an invoice that takes a payment while Loyalty is on (Doc 21 Phase H2b): offered after Record Payment.
        if (in_array('record_payment', $actions, true) && $this->loyaltyOn()) {
            array_splice($actions, array_search('record_payment', $actions, true) + 1, 0, ['pay_by_gift_card']);
        }

        return $this->keep($actions, [
            'edit'                   => "{$kind}.edit",
            'accept'                 => "{$kind}.edit",
            'reject'                 => "{$kind}.edit",
            'issue'                  => "{$kind}.issue",
            'send'                   => "{$kind}.send",
            'cancel'                 => "{$kind}.cancel",
            'void'                   => "{$kind}.void",
            'delete'                 => "{$kind}.delete",
            'confirm'                => "{$kind}.confirm",
            'hold'                   => "{$kind}.confirm",
            'resume'                 => "{$kind}.confirm",
            'complete'               => "{$kind}.confirm",
            'amend'                  => "{$kind}.amend",
            'duplicate'              => "{$kind}.create",
            'convert_to_proforma'    => 'sales.proformas.create',
            'convert_to_sales_order' => 'sales.orders.create',
            'convert_to_invoice'     => 'sales.invoices.create',
            'create_proforma'        => 'sales.proformas.create',
            'create_invoice'         => 'sales.invoices.create',
            'create_deposit'         => 'sales.invoices.create',
            'create_return'          => 'sales.returns.create',
            'create_delivery'        => 'sales.deliveries.create',
            'create_subscription'    => 'subscriptions.subscriptions.create',
            'record_advance'         => 'sales.advances.record',
            'apply_credit'           => 'sales.advances.apply',
            'record_payment'         => 'sales.payments.record',
            'pay_by_gift_card'       => 'sales.payments.record',
            'credit_note'            => 'sales.credit_notes.create',
            'refund'                 => $type === DocumentType::Invoice ? ['sales.credit_notes.create', 'sales.refunds.record'] : 'sales.refunds.record',
        ]);
    }

    /** How a sales document reaches its customer - e-mail, reminder, a link: its kind's Send or Share - none for an order on Sales Lite. */
    public function delivery(DocumentType $type, array $ways): array
    {
        if ($type->edition() === Edition::Full && ! $this->fullSales()) {
            return [];
        }

        return $this->access->can("{$type->permissionGroup()}.send") ? $ways : [];
    }

    /** A delivery note's actions (Doc 16 Phase C): Ready and Delivered come under Mark Ready or Delivered. */
    /** A customer return's (Doc 16 Phase E). */
    public function salesReturn(array $actions): array
    {
        return $this->keep($actions, [
            'edit'      => 'sales.returns.edit',
            'submit'    => 'sales.returns.edit',
            'authorise' => 'sales.returns.authorise',
            'reject'    => 'sales.returns.authorise',
            'receive'   => 'sales.returns.receive',
            'complete'  => 'sales.returns.receive',
            'cancel'    => 'sales.returns.cancel',
            'delete'    => 'sales.returns.delete',
        ]);
    }

    /** A customer advance's (Doc 16 Phase D1). */
    public function advance(array $actions): array
    {
        return $this->keep($actions, ['apply' => 'sales.advances.apply', 'reverse' => 'sales.advances.reverse']);
    }

    public function deliveryNote(array $actions): array
    {
        return $this->keep($actions, [
            'edit'    => 'sales.deliveries.edit',
            'ready'   => 'sales.deliveries.deliver',
            'deliver' => 'sales.deliveries.deliver',
            'cancel'  => 'sales.deliveries.cancel',
            'delete'  => 'sales.deliveries.delete',
            'return'  => 'sales.returns.create',
        ]);
    }

    /** A lead's (Doc 17 Phase B1): none while the business works with opportunities only, when leads are read but not changed. */
    public function lead(array $actions): array
    {
        $workspace = app(Request::class)->attributes->get('workspace');

        if ($workspace instanceof Workspace && ! app(CrmSettingRepository::class)->forWorkspace($workspace)->usesLeads()) {
            return [];
        }

        return $this->keep($actions, [
            'edit'      => 'crm.leads.manage',
            'contact'   => 'crm.leads.manage',
            'qualify'   => 'crm.leads.manage',
            'unqualify' => 'crm.leads.manage',
            'archive'   => 'crm.leads.manage',
            'assign'    => 'crm.leads.assign',
            'reopen'    => 'crm.leads.reopen',
            'convert'   => 'crm.leads.convert',
        ]);
    }

    /** An opportunity's (Doc 17 Phases D1 and D2a), in either way of working. */
    public function opportunity(array $actions): array
    {
        // A won one makes a subscription only while Subscriptions is on (Doc 20 Phase I3).
        if (in_array('create_subscription', $actions, true) && ! $this->subscriptionsOn()) {
            $actions = array_values(array_diff($actions, ['create_subscription']));
        }

        return $this->keep($actions, [
            'edit'    => 'crm.opportunities.manage',
            'stage'   => 'crm.opportunities.stage',
            'win'     => 'crm.opportunities.close',
            'lose'    => 'crm.opportunities.close',
            'reopen'  => 'crm.opportunities.reopen',
            'archive' => 'crm.opportunities.manage',
            'restore' => 'crm.opportunities.manage',

            'create_subscription' => 'subscriptions.subscriptions.create',
        ]);
    }

    /** Settings > Sales's Customer Advances, read once a request. */
    private function advancesOn(): bool
    {
        $request = app(Request::class);

        if (! $request->attributes->has('sales.advances_on')) {
            $workspace = $request->attributes->get('workspace');

            $request->attributes->set('sales.advances_on', $workspace instanceof Workspace
                && (bool) (app(SalesSettingRepository::class)->forWorkspace($workspace)->customer_advances ?? true));
        }

        return (bool) $request->attributes->get('sales.advances_on');
    }

    /** Whether the business the request is for has the full Sales app on. */
    private function fullSales(): bool
    {
        $workspace = app(Request::class)->attributes->get('workspace');

        return $workspace instanceof Workspace && WorkspaceApps::for($workspace)->has('sales', Edition::Full);
    }

    /** Whether the business the request is for has Subscriptions on (Doc 20 Phase I2b), read once a request - a list asks for each row. */
    private function subscriptionsOn(): bool
    {
        $request = app(Request::class);

        if (! $request->attributes->has('subscriptions.on')) {
            $workspace = $request->attributes->get('workspace');

            $request->attributes->set('subscriptions.on', $workspace instanceof Workspace && WorkspaceApps::for($workspace)->has('subscriptions'));
        }

        return (bool) $request->attributes->get('subscriptions.on');
    }

    /** Whether the business the request is for has Loyalty on (Doc 21 Phase H2b), read once a request. */
    private function loyaltyOn(): bool
    {
        $request = app(Request::class);

        if (! $request->attributes->has('loyalty.on')) {
            $workspace = $request->attributes->get('workspace');

            $request->attributes->set('loyalty.on', $workspace instanceof Workspace && WorkspaceApps::for($workspace)->has('loyalty'));
        }

        return (bool) $request->attributes->get('loyalty.on');
    }

    /** A purchase's or an expense's actions - $group "purchases.purchases" or "expenses.expenses". */
    public function record(string $group, array $actions): array
    {
        $family = strtok($group, '.');

        return $this->keep($actions, [
            'edit'           => "{$group}.edit",
            'record'         => "{$group}.record",
            'void'           => "{$group}.void",
            'delete'         => "{$group}.delete",
            'record_payment' => "{$family}.payments.record",
        ]);
    }

    /** A payment's reversal, and a receipt's e-mail - $family "sales", "purchases" or "expenses". */
    public function payment(string $family, array $actions): array
    {
        return $this->keep($actions, ['reverse' => "{$family}.payments.reverse", 'fail' => "{$family}.payments.reverse", 'email' => "{$family}.payments.record"]);
    }

    /** A transfer between accounts: Transfer Money. */
    public function transfer(array $actions): array
    {
        return $this->access->can('payment_accounts.transfer') ? $actions : [];
    }

    /**
     * @param  array<string, string|list<string>>  $needs  an action not here needs nothing
     * @return list<string>
     */
    private function keep(array $actions, array $needs): array
    {
        return array_values(array_filter($actions, fn (string $action) => collect((array) ($needs[$action] ?? []))
            ->every(fn (string $permission) => $this->access->can($permission))));
    }
}
