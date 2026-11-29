<?php

namespace App\Services\Api\Ecommerce;

use App\Models\User\EcommerceFulfilment;
use App\Models\User\EcommerceOrder;
use App\Models\User\EcommerceOrderLine;
use App\Repositories\User\EcommerceReturnRepository;
use App\Repositories\User\EcommerceSettingRepository;
use App\Services\Shared\BusinessCalendar;

/**
 * What of an online order its customer may ask to return today (Doc 19
 * section 19.33 - Phase I1a), as Settings → eCommerce's Returns Accepted
 * Within says - nothing while it is empty:
 *
 * - its products that ship, once sent - in a shipment shipped or delivered,
 *   or collected - never more than was sent (19.33), less what its other
 *   returns hold (rejected ones aside, and from Phase I1b cancelled ones and
 *   a received one's products that did not come back);
 * - within the days from when they reached the customer: the day a shipment
 *   was delivered or the order collected, else the day it was shipped, each
 *   shipment's products by its own day;
 * - nothing of a cancelled order. Digital products and services are not sent
 *   back: refunding them comes with Phase I2.
 */
class EcommerceReturnPolicy
{
    /** A fulfilment whose products reached the customer, or are on their way. */
    private const SENT = [EcommerceFulfilment::SHIPPED, EcommerceFulfilment::DELIVERED, EcommerceFulfilment::COLLECTED];

    public function __construct(
        protected EcommerceReturnRepository $returns,
        protected EcommerceSettingRepository $settings,
        protected BusinessCalendar $calendar,
    ) {}

    /**
     * Each of $order's products with something to return today, keyed by its
     * line's id: the line, how much is left to return and the last day it
     * may be asked for - $order's lines and fulfilments, with theirs, loaded.
     *
     * @return array<int, array{line: EcommerceOrderLine, left: string, until: string}>
     */
    public function returnable(EcommerceOrder $order): array
    {
        $days = $this->settings->forWorkspace($order->workspace)->return_days;

        if ($days === null || $order->status === EcommerceOrder::CANCELLED) {
            return [];
        }

        $today = $this->calendar->today($order->workspace)->toDateString();
        $sent  = [];
        $open  = [];
        $until = [];

        foreach ($order->fulfilments as $fulfilment) {
            $reached = $fulfilment->completed_on ?? $fulfilment->fulfilled_on;

            if ($reached === null || ! in_array($fulfilment->status, self::SENT, true)) {
                continue;
            }

            $last = $reached->copy()->addDays($days)->toDateString();

            foreach ($fulfilment->lines as $part) {
                $id        = $part->ecommerce_order_line_id;
                $sent[$id] = bcadd($sent[$id] ?? '0', (string) $part->quantity, 3);

                if ($last >= $today) {
                    $open[$id]  = bcadd($open[$id] ?? '0', (string) $part->quantity, 3);
                    $until[$id] = max($until[$id] ?? $last, $last);
                }
            }
        }

        $held = $this->returns->heldOf($order);
        $rows = [];

        foreach ($open as $id => $within) {
            $line = $order->lines->firstWhere('id', $id);
            $free = bcsub($sent[$id], (string) ($held[$id] ?? '0'), 3);
            $left = bccomp($within, $free, 3) <= 0 ? $within : $free;

            if ($line && $line->shipped && bccomp($left, '0', 3) > 0) {
                $rows[$id] = ['line' => $line, 'left' => $left, 'until' => $until[$id]];
            }
        }

        return $rows;
    }
}
