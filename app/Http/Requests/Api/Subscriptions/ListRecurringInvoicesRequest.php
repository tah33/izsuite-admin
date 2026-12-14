<?php

namespace App\Http\Requests\Api\Subscriptions;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The Recurring Invoices page's filters (Doc 20 Phase C1): its search by
 * subscription number, customer or invoice number; how a period stands -
 * review (its invoice a draft), issued, void (voided, or its draft deleted),
 * failed or nothing (nothing to bill); and made late.
 */
class ListRecurringInvoicesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100'],
            // Phase E2a: paused - not billed, begun while its billing was stopped.
            'status' => ['nullable', Rule::in(['review', 'issued', 'unpaid', 'overdue', 'reported', 'void', 'failed', 'nothing', 'paused'])],
            'late'   => ['nullable', 'boolean'],
        ];
    }
}
