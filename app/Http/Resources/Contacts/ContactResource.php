<?php

namespace App\Http\Resources\Contacts;

use App\Services\Shared\EditConflicts;
use App\Http\Resources\Concerns\HidesValues;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ContactResource extends JsonResource
{
    use HidesValues;

    /** What a user without View Tax Information does not see (Doc 12 section 14). */
    public const TAX_DETAILS = ['tax_number', 'tax_country', 'tax_treatment', 'tax_exemption_number'];

    /**
     * Every field, flat, as the table holds it: countries as codes, a default
     * currency of null meaning the base currency, payment terms in days, and
     * a shipping address of nulls when it is the billing one. `in_use` says a
     * sales document, a purchase or an expense names it, so it can only be
     * deactivated, not deleted (Doc 03 section 13), `in_sales` that a sales
     * document does, `in_purchases` that a purchase does and `in_expenses`
     * that an expense does; one just made is none of them.
     */
    public function toArray(Request $request): array
    {
        return $this->hideWithout('taxes.view', [
            'id'                       => $this->id,
            // When it was last changed: sent back as If-Match when it is saved (Doc 14 section 22).
            'version' => EditConflicts::version($this->resource),
            'contact_number'           => $this->contact_number,
            'contact_type'             => $this->contact_type,
            'role'                     => $this->role,
            'name'                     => $this->name,
            'trading_name'             => $this->trading_name,
            'contact_person'           => $this->contact_person,
            'job_title'                => $this->job_title,
            'phone'                    => $this->phone,
            'alt_phone'                => $this->alt_phone,
            'email'                    => $this->email,
            'website'                  => $this->website,
            'preferred_language'       => $this->preferred_language,
            'tags'                     => $this->tags ?? [],
            // Doc 21 Phase B1: an individual's birthday.
            'birthday_day'             => $this->birthday_day,
            'birthday_month'           => $this->birthday_month,
            'birth_year'               => $this->birth_year,
            'billing_line1'            => $this->billing_line1,
            'billing_line2'            => $this->billing_line2,
            'billing_city'             => $this->billing_city,
            'billing_state'            => $this->billing_state,
            'billing_postal_code'      => $this->billing_postal_code,
            'billing_country'          => $this->billing_country,
            'shipping_same_as_billing' => $this->shipping_same_as_billing,
            'shipping_line1'           => $this->shipping_line1,
            'shipping_line2'           => $this->shipping_line2,
            'shipping_city'            => $this->shipping_city,
            'shipping_state'           => $this->shipping_state,
            'shipping_postal_code'     => $this->shipping_postal_code,
            'shipping_country'         => $this->shipping_country,
            'sales_currency'           => $this->sales_currency,
            'customer_payment_terms'   => $this->customer_payment_terms,
            'purchase_currency'        => $this->purchase_currency,
            'supplier_payment_terms'   => $this->supplier_payment_terms,
            'tax_number'               => $this->tax_number,
            'tax_country'              => $this->tax_country,
            'tax_treatment'            => $this->tax_treatment?->value,
            'tax_exemption_number'     => $this->tax_exemption_number,
            'notes'                    => $this->notes,
            'is_active'                => $this->is_active,
            // Merged into another contact (Doc 17 Phase C3): archived, and no longer changed.
            'merged'                   => $this->merged_into_id !== null,

            // On its own page: the contact it was merged into - when and by whom - or those merged into it
            'merged_into' => $this->whenLoaded('mergedInto', fn () => $this->mergedInto ? [
                'id'             => $this->mergedInto->id,
                'contact_number' => $this->mergedInto->contact_number,
                'name'           => $this->mergedInto->name,
                'merged_at'      => $this->merged_at?->toIso8601String(),
                'merged_by'      => $this->merger?->name,
            ] : null),
            'merged_contacts' => $this->whenLoaded('mergedContacts', fn () => $this->mergedContacts->map(fn ($contact) => [
                'id'             => $contact->id,
                'contact_number' => $contact->contact_number,
                'name'           => $contact->name,
                'merged_at'      => $contact->merged_at?->toIso8601String(),
            ])->all()),

            // Who added it and who last changed it (Doc 14 section 14.5), where it was read with them
            'authors' => $this->whenLoaded('creator', fn () => [
                'added_by'   => $this->creator?->name,
                'added_at'   => $this->created_at?->toIso8601String(),
                'changed_by' => $this->updater?->name,
                'changed_at' => $this->updated_at?->toIso8601String(),
            ]),
            'in_use'                   => (bool) ($this->in_sales ?? false) || (bool) ($this->in_purchases ?? false) || (bool) ($this->in_expenses ?? false),
            'in_sales'                 => (bool) ($this->in_sales ?? false),
            'in_purchases'             => (bool) ($this->in_purchases ?? false),
            'in_expenses'              => (bool) ($this->in_expenses ?? false),
        ], self::TAX_DETAILS);
    }
}
