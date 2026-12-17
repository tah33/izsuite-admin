<?php

namespace App\Http\Requests\Api\Loyalty;

use App\Models\User\LoyaltyPointEntry;
use Illuminate\Foundation\Http\FormRequest;

/** Doc 21 Phase F2a: a member's points added - or, below zero, taken away - by hand, with a reason (21.22). */
class AdjustLoyaltyPointsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $most = LoyaltyPointEntry::MAX_ADJUSTMENT;

        return [
            'points' => ['required', 'integer', 'not_in:0', 'between:-'.$most.','.$most],
            'reason' => ['required', 'string', 'max:'.LoyaltyPointEntry::MAX_REASON],
        ];
    }

    public function messages(): array
    {
        return [
            'points.required' => 'Say how many points to add - or, with a minus, to take away.',
            'points.integer'  => 'Use whole points.',
            'points.not_in'   => 'Say how many points to add - or, with a minus, to take away.',
            'points.between'  => 'Adjust by '.number_format(LoyaltyPointEntry::MAX_ADJUSTMENT).' points at most.',
            'reason.required' => 'Say why: it stays in the ledger.',
            'reason.max'      => 'Keep the reason to '.LoyaltyPointEntry::MAX_REASON.' characters.',
        ];
    }
}
