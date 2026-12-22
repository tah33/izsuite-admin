<?php

namespace App\Http\Requests\Api\Pos;

use App\Models\User\PosOrder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** The POS Orders page's filters (Doc 18 Phase G1): register, session and cashier, where the sale stands (section 18.10), and a receipt number searched for. */
class ListPosOrdersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'register_id' => ['nullable', 'integer'],
            'session_id'  => ['nullable', 'integer'],
            'cashier_id'  => ['nullable', 'integer'],
            'status'      => ['nullable', Rule::in([PosOrder::COMPLETED, PosOrder::PAYMENT_PENDING, PosOrder::CANCELLED])],
            'search'      => ['nullable', 'string', 'max:100'],
        ];
    }
}
