<?php

namespace App\Http\Resources\Ecommerce;

use App\Models\User\EcommerceOrderLine;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One of an order's products its customer may ask to return today (Doc 19
 * Phase I1a), as EcommerceReturnPolicy::returnable() gives it: its line, its
 * title and options, how many are left and the last day.
 *
 * @property array{line: EcommerceOrderLine, left: string, until: string} $resource
 */
class StoreReturnableResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $line = $this->resource['line'];

        return [
            'line'    => $line->id,
            'title'   => $line->title,
            'options' => array_column($line->options ?? [], 'value'),
            'left'    => (int) $this->resource['left'],
            'until'   => $this->resource['until'],
        ];
    }
}
