<?php

namespace App\Http\Requests\Frontend;

use Illuminate\Foundation\Http\FormRequest;

/**
 * A customer saying they paid a subscription's invoice, through its secure
 * link (Doc 20 Phase G3a): how much, on what day, into which account it
 * shows - none: another way - and their reference, name and note. Whether
 * the account is one it shows, the amount its balance at most and the day
 * today at the latest is the service's to check. Its errors go to the
 * page's payment form alone.
 */
class ReportInvoicePaymentRequest extends FormRequest
{
    protected $errorBag = 'payment';

    /** Back to the payment form. */
    protected function getRedirectUrl()
    {
        return strtok(url()->previous(), '#').'#pay';
    }

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'payment_account_id' => ['nullable', 'integer'],
            'amount'             => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:9999999999999.99'],
            'paid_on'            => ['required', 'date_format:Y-m-d'],
            'reference'          => ['nullable', 'string', 'max:100'],
            'name'               => ['nullable', 'string', 'max:100'],
            'note'               => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function messages(): array
    {
        return [
            'payment_account_id.integer' => 'Choose one of the accounts shown - or Another Way.',
            'amount.required'            => 'Enter the amount you paid.',
            'amount.numeric'             => 'Enter the amount you paid as a number, like 50.00.',
            'amount.decimal'             => 'Enter the amount you paid to the cent at most, like 50.00.',
            'amount.gt'                  => 'Enter the amount you paid.',
            'amount.max'                 => 'Enter the amount you paid.',
            'paid_on.required'           => 'Give the day you paid.',
            'paid_on.date_format'        => 'Give the day you paid.',
            'reference.max'              => 'Keep the reference to 100 characters.',
            'name.max'                   => 'Keep your name to 100 characters.',
            'note.max'                   => 'Keep the note to 1,000 characters.',
        ];
    }
}
