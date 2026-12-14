<?php

namespace App\Http\Resources\Subscriptions;

use App\Models\User\CustomerUsageRecord;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A usage record (Doc 20 Phase F1), as the Usage page lists it and as it is
 * answered once recorded or decided: its subscription and customer, its
 * metric, day, quantity, reference and note, how it stands - and why, once
 * rejected or reversed - who recorded it, and who last decided it. Phase
 * F2: Invoiced, with its invoice, once billed on one that stands.
 *
 * @mixin CustomerUsageRecord
 */
class CustomerUsageRecordResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $closed = in_array($this->status, [CustomerUsageRecord::REJECTED, CustomerUsageRecord::REVERSED], true);
        $atOnce = (int) $this->approved_by === (int) $this->recorded_by;

        return [
            'id'           => $this->id,
            'number'       => $this->number,
            'subscription' => [
                'id'       => $this->subscription?->id,
                'number'   => $this->subscription?->number,
                'customer' => $this->subscription?->contact?->name,
            ],
            'metric'       => ['code' => $this->metric?->code, 'name' => $this->metric?->name, 'unit' => $this->metric?->unit],
            'used_on'      => $this->used_on?->toDateString(),
            'quantity'     => (string) $this->quantity,
            'reference'    => $this->reference,
            'note'         => $this->note,
            'status'       => $this->shownStatus(),
            'invoice'      => $this->isInvoiced() ? ['id' => $this->billedPeriod->invoice->id, 'number' => $this->billedPeriod->invoice->number] : null,
            'reason'       => $this->reason,
            'recorded_by'  => $this->recorder?->name,
            // Approved - at once by who recorded it, or since - or rejected or reversed: by whom, and when.
            'decided_by'   => $closed ? $this->closer?->name : ($atOnce ? null : $this->approver?->name),
            'decided_at'   => ($closed ? $this->closed_at : ($atOnce ? null : $this->approved_at))?->toIso8601String(),
        ];
    }
}
