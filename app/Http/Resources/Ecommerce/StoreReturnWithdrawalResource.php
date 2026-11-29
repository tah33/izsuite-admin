<?php

namespace App\Http\Resources\Ecommerce;

use App\Models\User\EcommerceReturn;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A return request its customer withdrew (Doc 19 Phase I1b), as their order's
 * page takes it back: the return as it now stands, and what of the order may
 * be asked to return today - its products offered again.
 *
 * @property array{return: EcommerceReturn, returnable: array} $resource
 */
class StoreReturnWithdrawalResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'return'     => new StoreReturnResource($this->resource['return']),
            'returnable' => StoreReturnableResource::collection(array_values($this->resource['returnable'])),
        ];
    }
}
