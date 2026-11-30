<?php

namespace App\Http\Requests\Api\Ecommerce;

use App\Models\User\EcommerceReturn;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A received return completed by sending its products to the customer (Doc
 * 19 Phase I3): `as` a replacement or a repair, the day it went, and its
 * carrier, tracking number and link, as a shipment's are. The day's bounds -
 * from the day the return came to today - are EcommerceReturnService's to
 * check.
 */
class SendBackEcommerceReturnRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'as'              => ['required', Rule::in(EcommerceReturn::SENT_AS)],
            'sent_on'         => ['required', 'date_format:Y-m-d'],
            'carrier'         => ['nullable', 'string', 'max:100'],
            'tracking_number' => ['nullable', 'string', 'max:100'],
            'tracking_url'    => ['nullable', 'string', 'max:500', 'url:https,http'],
        ];
    }

    public function messages(): array
    {
        return [
            'as.required'          => 'Say whether a replacement or the repaired products go.',
            'as.in'                => 'Say whether a replacement or the repaired products go.',
            'sent_on.required'     => 'Give the day it went.',
            'sent_on.date_format'  => 'Give the day it went.',
            'carrier.max'          => 'Keep the carrier to 100 characters.',
            'tracking_number.max'  => 'Keep the tracking number to 100 characters.',
            'tracking_url.max'     => 'Keep the tracking link to 500 characters.',
            'tracking_url.url'     => 'Give the tracking link as a web address, starting https://.',
        ];
    }
}
