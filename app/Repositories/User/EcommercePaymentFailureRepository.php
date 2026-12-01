<?php

namespace App\Repositories\User;

use App\Models\User\EcommerceOrder;
use App\Models\User\EcommercePaymentFailure;

/** Each time an online order's payment was marked failed (Doc 19 Phase J4a). */
class EcommercePaymentFailureRepository
{
    /** $order's payment marked failed now - $data the method, what it owed, why and by whom; its business, order and currency never read from $data. */
    public function create(EcommerceOrder $order, array $data): EcommercePaymentFailure
    {
        $failure               = new EcommercePaymentFailure([...$data, 'ecommerce_order_id' => $order->id, 'currency' => $order->currency]);
        $failure->workspace_id = $order->workspace_id;
        $failure->save();

        return $failure;
    }
}
