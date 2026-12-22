<?php

namespace App\Http\Resources\Loyalty;

use App\Models\User\LoyaltyReferral;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Doc 21 Phase H3a: a referral as the list shows it - its code and programme,
 * who referred whom, where and on what sale, where it stands and why, and
 * when. Phase H3c: the day it is due, while it waits - none until its
 * purchase is paid in full.
 */
class LoyaltyReferralResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'         => $this->id,
            'code'       => $this->code,
            'programme'  => $this->programme ? ['id' => $this->programme->id, 'name' => $this->programme->name] : null,
            'referrer'   => $this->referrer ? ['id' => $this->referrer->id, 'name' => $this->referrer->name] : null,
            'referred'   => $this->referred ? ['id' => $this->referred->id, 'name' => $this->referred->name] : null,
            'channel'    => $this->channel,
            'order'      => $this->order ? ['id' => $this->order->id, 'number' => $this->order->number] : null,
            'invoice'    => $this->invoice ? ['id' => $this->invoice->id, 'number' => $this->invoice->number] : null,
            'status'     => $this->status,
            'reason'     => $this->reason,
            'due_on'     => $this->status === LoyaltyReferral::PENDING ? $this->dueOn() : null,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
