<?php

namespace App\Services\Api\Ecommerce;

use App\Models\User\EcommerceOrderEmail;
use App\Models\User\EcommerceReturn;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\EcommerceReturnRepository;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\WorkspaceAccess;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The business's return requests (Doc 19 section 19.33 - Phase I1a): the
 * Returns page and one return whole, under View Orders, at the member's
 * locations (by its order's) - to anyone else not found. Under Process
 * Returns each is answered once: approved, with instructions for sending
 * the products back, or rejected with a reason the customer is shown -
 * either e-mailed to the customer as one of the order's e-mails, with their
 * account's page of it where they have one, and in the Activity Log on the
 * order. Approving refunds nothing (19.33): that comes with Phase I2.
 */
class EcommerceReturnService
{
    public function __construct(
        protected EcommerceReturnRepository $returns,
        protected WorkspaceAccess $access,
        protected StoreOrderMailer $mailer,
    ) {}

    /** $filters: status, storefront_id and search. */
    public function list(Workspace $workspace, array $filters, int $perPage): LengthAwarePaginator
    {
        return $this->returns->paginateFor($workspace, $this->access->locations(), $filters, $perPage);
    }

    public function find(Workspace $workspace, int $id): EcommerceReturn
    {
        return $this->returns->findFor($workspace, $id, $this->access->locations()) ?? abort(404, 'There is no such return.');
    }

    public function approve(Workspace $workspace, User $user, int $id, ?string $instructions): EcommerceReturn
    {
        return $this->answer($workspace, $user, $id, [
            'status'       => EcommerceReturn::APPROVED,
            'instructions' => trim((string) $instructions) ?: null,
        ], EcommerceOrderEmail::RETURN_APPROVED, 'Approved');
    }

    public function reject(Workspace $workspace, User $user, int $id, string $reason): EcommerceReturn
    {
        return $this->answer($workspace, $user, $id, [
            'status'           => EcommerceReturn::REJECTED,
            'rejection_reason' => trim($reason),
        ], EcommerceOrderEmail::RETURN_REJECTED, 'Rejected');
    }

    /** The return $id answered with $fields - once, while it is Requested - its customer e-mailed $kind and the order's log told it was $done. */
    private function answer(Workspace $workspace, User $user, int $id, array $fields, string $kind, string $done): EcommerceReturn
    {
        DB::transaction(function () use ($workspace, $user, $id, $fields, $kind, $done) {
            $return = $this->returns->forAnswering($workspace, $id, $this->access->locations()) ?? abort(404, 'There is no such return.');

            if ($return->status !== EcommerceReturn::REQUESTED) {
                throw ValidationException::withMessages(['status' => "Return {$return->number} was {$return->status} already."]);
            }

            $this->returns->update($return, [...$fields, 'decided_at' => now(), 'decided_by' => $user->id]);

            $order = $return->order;
            $this->mailer->queue($order, $kind, StorefrontReturns::accountLinkOf($order), ['return' => $return->id]);

            ActivityLogService::record('updated', "{$done} the return {$return->number} of the order {$order->number}", $order, ['source' => 'api']);
        });

        return $this->find($workspace, $id);
    }
}
