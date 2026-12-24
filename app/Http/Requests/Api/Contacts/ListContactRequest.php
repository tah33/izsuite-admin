<?php

namespace App\Http\Requests\Api\Contacts;

use App\Enums\TaxTreatment;
use App\Models\User\Contact;
use App\Support\ListFile;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListContactRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * The search and the filters of the Contacts list (Doc 03 section 3) - the
     * tax treatment is filtered only while the business uses taxes - and
     * for_sale: only those a sale can be made to - active customers, and
     * contacts that are both; for_purchase: only those a purchase can be made
     * from - active suppliers, and contacts that are both; customers and
     * suppliers: those, active or not - for a list's filter, whose records
     * may be old.
     */
    public function rules(): array
    {
        return [
            'search'        => ['nullable', 'string', 'max:255'],
            // The file format an export of the list was chosen in.
            'format'        => ['nullable', Rule::in(ListFile::FORMATS)],
            'role'          => ['nullable', Rule::in(Contact::ROLES)],
            'type'          => ['nullable', Rule::in(Contact::TYPES)],
            'status'        => ['nullable', Rule::in(['active', 'inactive'])],
            'tax_treatment' => ['nullable', Rule::enum(TaxTreatment::class)],
            'for_sale'      => ['nullable', 'boolean'],
            'for_purchase'  => ['nullable', 'boolean'],
            'customers'     => ['nullable', 'boolean'],
            'suppliers'     => ['nullable', 'boolean'],
            'unmerged'      => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'in:10,15,25,50,100'],
            'page'     => ['nullable', 'integer', 'min:1'],
        ];
    }
}
