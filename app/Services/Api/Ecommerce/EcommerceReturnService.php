<?php

namespace App\Services\Api\Ecommerce;

use App\Models\User\EcommerceOrderEmail;
use App\Models\User\EcommerceReturn;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\EcommerceOrderRepository;
use App\Repositories\User\EcommerceReturnRepository;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\BusinessCalendar;
use App\Services\Shared\WorkspaceAccess;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The business's return requests (Doc 19 section 19.33 - Phase I1a): the
 * Returns page and one return whole, under View Orders, at the member's
 * locations (by its order's) - to anyone else not found. Under Process
 * Returns each is answered once: approved, with instructions for sending
 * the products back, or rejected with a reason the customer is shown. From
 * Phase I1b an approved one is received - the day it came and each product's
 * condition, the order's delivery status following - and one not yet
 * received is cancelled, with why. From Phase I3 a received one is completed
 * by a replacement, or by its products sent back repaired - at no charge, its
 * carrier and tracking kept - while Phase I2a's refund completes it the other
 * way (EcommerceOrderRefunds). Each is e-mailed to the customer as one of the
 * order's e-mails, with their account's page of it where they have one, and
 * in the Activity Log on the order. Approving refunds nothing (19.33).
 */
class EcommerceReturnService
{
    public function __construct(
        protected EcommerceReturnRepository $returns,
        protected EcommerceOrderRepository $orders,
        protected EcommerceOrderProgress $progress,
        protected WorkspaceAccess $access,
        protected BusinessCalendar $calendar,
        protected StoreOrderMailer $mailer,
        protected StorefrontAddress $address,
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
        return $this->act($workspace, $id, [EcommerceReturn::REQUESTED], function (EcommerceReturn $return) use ($user, $instructions) {
            $this->returns->update($return, ['status' => EcommerceReturn::APPROVED, 'instructions' => trim((string) $instructions) ?: null, 'decided_at' => now(), 'decided_by' => $user->id]);

            return [EcommerceOrderEmail::RETURN_APPROVED, 'Approved'];
        });
    }

    public function reject(Workspace $workspace, User $user, int $id, string $reason): EcommerceReturn
    {
        return $this->act($workspace, $id, [EcommerceReturn::REQUESTED], function (EcommerceReturn $return) use ($user, $reason) {
            $this->returns->update($return, ['status' => EcommerceReturn::REJECTED, 'rejection_reason' => trim($reason), 'decided_at' => now(), 'decided_by' => $user->id]);

            return [EcommerceOrderEmail::RETURN_REJECTED, 'Rejected'];
        });
    }

    /**
     * Phase I1b: an approved return received on $data's received_on - from the
     * day it was asked for to today, where the business is - each of its
     * products, and no other, with its condition (lines: [{id, condition}]),
     * something among them come back, and a note; its order read again,
     * locked, for its delivery status to follow.
     */
    public function receive(Workspace $workspace, User $user, int $id, array $data): EcommerceReturn
    {
        return $this->act($workspace, $id, [EcommerceReturn::APPROVED], function (EcommerceReturn $return) use ($workspace, $user, $data) {
            $timezone = $this->calendar->timezone($workspace);
            $asked    = $return->created_at->copy()->setTimezone($timezone)->toDateString();

            if ($data['received_on'] < $asked || $data['received_on'] > $this->calendar->today($workspace)->toDateString()) {
                throw ValidationException::withMessages(['received_on' => "Give a day from {$asked} to today."]);
            }

            $conditions = array_column($data['lines'], 'condition', 'id');
            $ids        = $return->lines->pluck('id')->all();

            if (array_diff($ids, array_keys($conditions)) !== [] || array_diff(array_keys($conditions), $ids) !== []) {
                throw ValidationException::withMessages(['lines' => "Give each product's condition."]);
            }

            if (array_diff($conditions, [EcommerceReturn::NOT_RETURNED]) === []) {
                throw ValidationException::withMessages(['lines' => 'Nothing came back? Cancel the return instead, saying why.']);
            }

            foreach ($return->lines as $line) {
                $this->returns->updateLine($line, ['condition' => $conditions[$line->id]]);
            }

            $this->returns->update($return, [
                'status' => EcommerceReturn::RECEIVED, 'received_on' => $data['received_on'], 'received_note' => trim((string) ($data['note'] ?? '')) ?: null, 'received_at' => now(), 'received_by' => $user->id,
            ]);
            $this->progress->follow($this->orders->forFulfilling($return->order, true));

            return [EcommerceOrderEmail::RETURN_RECEIVED, 'Received'];
        });
    }

    /** Phase I1b: a return not yet received or rejected cancelled, with $reason - shown to its customer. Its products may be asked for again. */
    public function cancel(Workspace $workspace, User $user, int $id, string $reason): EcommerceReturn
    {
        return $this->act($workspace, $id, [EcommerceReturn::REQUESTED, EcommerceReturn::APPROVED], function (EcommerceReturn $return) use ($user, $reason) {
            $this->returns->update($return, ['status' => EcommerceReturn::CANCELLED, 'cancel_reason' => trim($reason), 'cancelled_at' => now(), 'cancelled_by' => $user->id]);

            return [EcommerceOrderEmail::RETURN_CANCELLED, 'Cancelled'];
        });
    }

    /**
     * Phase I3: a received return completed by $data's `as` - a replacement,
     * or a repair - its products that came back sent to its customer at no
     * charge on $data's sent_on (from the day it came to today, where the
     * business is), with its carrier and tracking. No money moves, and no
     * credit note is issued; stock follows with Inventory (19.25). What it
     * sends is the return's, not the order's: the order's delivery status
     * stays as its returns left it.
     */
    public function sendBack(Workspace $workspace, User $user, int $id, array $data): EcommerceReturn
    {
        return $this->act($workspace, $id, [EcommerceReturn::RECEIVED], function (EcommerceReturn $return) use ($workspace, $user, $data) {
            $received = $return->received_on->toDateString();

            if ($data['sent_on'] < $received || $data['sent_on'] > $this->calendar->today($workspace)->toDateString()) {
                throw ValidationException::withMessages(['sent_on' => "Give a day from {$received} to today."]);
            }

            $text = fn (string $key) => trim((string) ($data[$key] ?? '')) ?: null;
            $this->returns->update($return, [
                'status'          => EcommerceReturn::COMPLETED,
                'completed_as'    => $data['as'],
                'sent_on'         => $data['sent_on'],
                'carrier'         => $text('carrier'),
                'tracking_number' => $text('tracking_number'),
                'tracking_url'    => $text('tracking_url'),
                'sent_at'         => now(),
                'sent_by'         => $user->id,
            ]);

            return $data['as'] === EcommerceReturn::BY_REPLACEMENT
                ? [EcommerceOrderEmail::RETURN_REPLACED, 'Sent a replacement for']
                : [EcommerceOrderEmail::RETURN_REPAIRED, 'Sent the repaired products of'];
        }, 'Receive return %s before sending anything back.');
    }

    /**
     * The return $id, read again locked so it changes once, while its status
     * is among $from: $change makes the change and names the e-mail its
     * customer is sent and what the order's log says was done. $notYet says
     * what to do first of one still before $from (Requested or Approved).
     */
    private function act(Workspace $workspace, int $id, array $from, \Closure $change, ?string $notYet = null): EcommerceReturn
    {
        DB::transaction(function () use ($workspace, $id, $from, $change, $notYet) {
            $return = $this->returns->forAnswering($workspace, $id, $this->access->locations()) ?? abort(404, 'There is no such return.');

            if (! in_array($return->status, $from, true)) {
                throw ValidationException::withMessages(['status' => match (true) {
                    $notYet !== null && in_array($return->status, [EcommerceReturn::REQUESTED, EcommerceReturn::APPROVED], true) => sprintf($notYet, $return->number),
                    $return->status === EcommerceReturn::REQUESTED => "Approve return {$return->number} before receiving it.",
                    default => "Return {$return->number} was {$return->status} already.",
                }]);
            }

            [$kind, $done] = $change($return);
            $order         = $return->order;

            $this->mailer->queue($order, $kind, $this->address->accountOrder($order), ['return' => $return->id]);
            ActivityLogService::record('updated', "{$done} the return {$return->number} of the order {$order->number}", $order, ['source' => 'api']);
        });

        return $this->find($workspace, $id);
    }
}
