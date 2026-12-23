<?php

namespace App\Http\Resources\Sales;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What a new sales document starts with (see SalesFormService::defaults()).
 * exchange_rate is null when no rate was entered for the currency by the
 * document's date; the tax ids are null for none. customer_treatment is the
 * customer's own tax treatment when it is not the standard one: their lines
 * then start with customer_tax_id - null being no tax. `customer` is the
 * contact asked about, when it is an active customer - the one a sale
 * started from their profile is made out to. `opportunity` is the CRM
 * opportunity it is made from (Doc 17 Phase F1), with what it starts with:
 * its location, salesperson and team, and a line for each interested item.
 */
class SalesDefaultsResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'document_date'      => $this->resource['document_date'],
            'due_date'           => $this->resource['due_date'],
            'expiry_date'        => $this->resource['expiry_date'],
            'payment_terms'      => $this->resource['payment_terms'],
            'currency'           => $this->resource['currency'],
            'exchange_rate'      => $this->resource['exchange_rate'],
            'location_id'        => $this->resource['location_id'],
            'notes'              => $this->resource['notes'],
            'terms'              => $this->resource['terms'],
            'price_tax_mode'     => $this->resource['price_tax_mode'],
            'tax_rounding'       => $this->resource['tax_rounding'],
            'taxes_enabled'      => $this->resource['taxes_enabled'],
            'line_discounts'     => $this->resource['line_discounts'],
            'document_discounts' => $this->resource['document_discounts'],
            // What this user may discount and price (Doc 16 Phase F2).
            'max_discount'       => $this->resource['max_discount'] ?? null,
            'prices_by_hand'     => $this->resource['prices_by_hand'] ?? true,
            'rate_by_hand'       => $this->resource['rate_by_hand'],
            'taxes_by_hand'      => $this->resource['taxes_by_hand'],
            'default_tax_id'     => $this->resource['default_tax_id'],
            'customer_treatment' => $this->resource['customer_treatment'],
            'customer_tax_id'    => $this->resource['customer_tax_id'],
            'customer'           => $this->resource['customer'] ? ['id' => $this->resource['customer']->id, 'name' => $this->resource['customer']->name] : null,
            // The full Sales app's starting shipping terms and salesperson (Doc 16 Phase H1).
            'shipping_terms'     => $this->resource['shipping_terms'] ?? null,
            'salesperson_id'     => $this->resource['salesperson_id'] ?? null,
            'opportunity'        => ($from = $this->resource['opportunity'] ?? null) ? [
                'id'             => $from['id'],
                'name'           => $from['name'],
                'location_id'    => $from['location_id'],
                'salesperson_id' => $from['salesperson_id'],
                'sales_team_id'  => $from['sales_team_id'],
                'lines'          => $from['lines'],
            ] : null,
        ];
    }
}
