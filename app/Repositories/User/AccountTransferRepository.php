<?php

namespace App\Repositories\User;

use App\Models\User\AccountTransfer;
use App\Models\User\Workspace;

/**
 * Transfers between a business's payment accounts. Every lookup is scoped to
 * the business, so another business's transfer is simply not found.
 */
class AccountTransferRepository
{
    /** What a transfer's dialog shows with it. */
    private const SHOWN_WITH = [
        'fromAccount:id,name,currency,bank_name', 'fromAccount.locations:id,name', 'toAccount:id,name,currency', 'toAccount.locations:id,name', 'location:id,name',
        'feeExpenses:id,number,status,currency,grand_total,fee_for_type,fee_for_id',
    ];

    public function findFor(Workspace $workspace, int $id): ?AccountTransfer
    {
        return $workspace->accountTransfers()->with(self::SHOWN_WITH)->find($id);
    }

    public function loadShown(AccountTransfer $transfer): AccountTransfer
    {
        return $transfer->load(self::SHOWN_WITH);
    }

    /** Made through the business, so its workspace is never read from $data - with its accounts, as the lookups have it. */
    public function create(Workspace $workspace, array $data): AccountTransfer
    {
        return $this->loadShown($workspace->accountTransfers()->create($data));
    }

    /** With the accounts it is between now, which $data may change. */
    public function update(AccountTransfer $transfer, array $data): AccountTransfer
    {
        $transfer->update($data);

        return $this->loadShown($transfer);
    }

    public function delete(AccountTransfer $transfer): void
    {
        $transfer->delete();
    }
}
