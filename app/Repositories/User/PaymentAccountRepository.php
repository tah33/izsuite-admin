<?php

namespace App\Repositories\User;

use App\Models\User\PaymentAccount;
use App\Models\User\Workspace;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Payment accounts belong to one business (workspace). Every lookup is scoped
 * to it, so another business's account - the same owner's or anyone else's -
 * is simply not found.
 */
class PaymentAccountRepository
{
    /** What the list and an account's page show with it. */
    private const SHOWN_WITH = ['locations:id,name', 'responsibleUser:id,first_name,last_name'];

    /**
     * All of them, alphabetical, with their locations: a business has a
     * handful, and the list shows every one - for a user of the locations
     * $locationIds, those they may use (see PaymentAccount::usableAt).
     *
     * @param  list<int>|null  $locationIds
     */
    public function getFor(Workspace $workspace, ?array $locationIds = null): Collection
    {
        return $workspace->paymentAccounts()->usableAt($locationIds)->with(self::SHOWN_WITH)->orderBy('name')->orderBy('id')->get();
    }

    /**
     * Its active accounts that take customer payments, alphabetical, with
     * their locations: those a POS payment method may take money into (Doc 18
     * Phase A1).
     */
    public function takingCustomerPayments(Workspace $workspace): Collection
    {
        return $workspace->paymentAccounts()->with('locations:id,name')->where('is_active', true)->where('allow_customer_payments', true)->orderBy('name')->orderBy('id')->get(['id', 'name', 'currency', 'type']);
    }

    /**
     * Its active accounts in $currency but $except, alphabetical: those cash
     * moves to or from at a POS drawer (Doc 18 Phase F1) - for a user of the
     * locations $locationIds, those they may use.
     */
    public function forCashMovements(Workspace $workspace, string $currency, int $except, ?array $locationIds): Collection
    {
        return $workspace->paymentAccounts()->usableAt($locationIds)->where('is_active', true)->where('currency', $currency)->whereKeyNot($except)
            ->orderBy('name')->orderBy('id')->get(['id', 'name', 'type', 'currency']);
    }

    /**
     * The cash account a business's POS Cash method starts on (Doc 18 Phase
     * A1): an active one taking customer payments, in the base currency and
     * the receiving default first.
     */
    public function startingCash(Workspace $workspace): ?PaymentAccount
    {
        return $workspace->paymentAccounts()
            ->where('type', 'cash')
            ->where('is_active', true)
            ->where('allow_customer_payments', true)
            ->orderByRaw('case when currency = ? then 0 else 1 end', [$workspace->base_currency])
            ->orderByDesc('default_receiving')
            ->orderBy('id')
            ->first();
    }

    /** @param  list<int>|null  $locationIds  as for getFor() */
    public function findFor(Workspace $workspace, int $id, ?array $locationIds = null): ?PaymentAccount
    {
        return $workspace->paymentAccounts()->usableAt($locationIds)->with(self::SHOWN_WITH)->find($id);
    }

    /**
     * The business's other active accounts that could take over $account's
     * $for default (Doc 05 section 8): of the same currency, sharing a
     * location with it, and allowed that kind of payment - alphabetical.
     */
    public function defaultCandidates(Workspace $workspace, PaymentAccount $account, string $for): Collection
    {
        return $this->inScope($workspace, $account->currency, $account->locationIds())
            ->where('id', '!=', $account->id)
            ->where('is_active', true)
            ->where(PaymentAccount::DEFAULTS[$for], true)
            ->orderBy('name')
            ->get();
    }

    /**
     * $account its currency's $for default at every location it belongs to,
     * in place of the accounts it shares one with - or, the whole business's,
     * in place of the other such account.
     */
    public function makeDefault(Workspace $workspace, PaymentAccount $account, string $for): void
    {
        $this->inScope($workspace, $account->currency, $account->locationIds())->whereKeyNot($account->id)->update(["default_{$for}" => false]);

        $account->update(["default_{$for}" => true]);
    }

    /**
     * Whether another account than $account is $currency's $for default at one
     * of the locations $locationIds - none for the whole business.
     *
     * @param  list<int>  $locationIds
     */
    public function hasOtherDefault(Workspace $workspace, PaymentAccount $account, string $for, string $currency, array $locationIds): bool
    {
        return $this->inScope($workspace, $currency, $locationIds)->whereKeyNot($account->id)->where("default_{$for}", true)->exists();
    }

    /**
     * What a document in $currency at location $locationId shows of the
     * business's accounts (Doc 05 section 9): the active ones set to show on
     * documents, of that location or the whole business - of any, for one
     * with no location, like a statement - the default receiving one first,
     * then by name.
     */
    public function forDocuments(Workspace $workspace, string $currency, ?int $locationId): Collection
    {
        return $workspace->paymentAccounts()
            ->where('currency', $currency)
            ->where('is_active', true)
            ->where('show_on_documents', true)
            ->usableAt($locationId ? [$locationId] : null)
            ->orderByDesc('default_receiving')
            ->orderBy('name')
            ->get();
    }

    public function existsFor(Workspace $workspace): bool
    {
        return $workspace->paymentAccounts()->exists();
    }

    /** Whether any account starts with money in it (or owed) - which ties the base currency down. */
    public function hasOpeningBalance(Workspace $workspace): bool
    {
        return $workspace->paymentAccounts()->where('opening_balance', '!=', 0)->exists();
    }

    /** The first account, by name, in a currency outside $currencies. */
    public function firstOutside(Workspace $workspace, array $currencies): ?PaymentAccount
    {
        return $workspace->paymentAccounts()->whereNotIn('currency', $currencies)->orderBy('name')->first();
    }

    /**
     * Made through the business, so its workspace is never read from $data -
     * at $locationIds, as the lookups have it.
     *
     * @param  list<int>  $locationIds
     */
    public function create(Workspace $workspace, array $data, array $locationIds): PaymentAccount
    {
        $account = $workspace->paymentAccounts()->create($data);
        $account->locations()->sync($locationIds);

        return $account->load('locations:id,name');
    }

    /**
     * $data, and the locations it belongs to now - null to leave them, none
     * for the whole business. A change of its locations alone is a change of
     * the account too: whoever else has it open is told (EditConflicts).
     *
     * @param  list<int>|null  $locationIds
     */
    public function update(PaymentAccount $account, array $data, ?array $locationIds = null): PaymentAccount
    {
        $moved = $locationIds !== null && array_filter($account->locations()->sync($locationIds)) !== [];

        $account->fill($data);
        $moved && ! $account->isDirty() ? $account->touch() : $account->save();

        return $moved ? $account->load('locations:id,name') : $account;
    }

    public function delete(PaymentAccount $account): void
    {
        $account->delete();
    }

    /**
     * The business's accounts of one currency at any of the locations
     * $locationIds - or, with none, those of the whole business.
     *
     * @param  list<int>  $locationIds
     */
    private function inScope(Workspace $workspace, string $currency, array $locationIds): HasMany
    {
        return $workspace->paymentAccounts()
            ->where('currency', $currency)
            ->when($locationIds, fn ($query) => $query->whereHas('locations', fn ($query) => $query->whereKey($locationIds)), fn ($query) => $query->whereDoesntHave('locations'));
    }
}
