<?php

namespace App\Http\Resources\Ecommerce;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Settings → eCommerce's customer e-mails (Doc 19 Phase I5), as its card
 * shows them: each kind in its order, whether the business may stop it,
 * whether it is sent, and its own words (EcommerceCustomerEmailService).
 */
class EcommerceCustomerEmailsResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return array_map(fn (array $email) => [
            'kind'     => $email['kind'],
            'optional' => $email['optional'],
            'send'     => $email['send'],
            'words'    => $email['words'],
        ], $this->resource);
    }
}
