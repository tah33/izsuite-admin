<?php

namespace App\Services\Api\Ecommerce;

use App\Models\User\EcommerceOrder;
use App\Models\User\EcommerceOrderEmail;
use App\Models\User\EcommerceOrderLine;
use App\Models\User\EcommerceReturn;
use App\Models\User\StorefrontCustomer;
use App\Repositories\User\EcommerceOrderRepository;
use App\Repositories\User\EcommerceReturnRepository;
use App\Services\Shared\ActivityLogService;
use App\Services\User\Workspaces\WorkspaceSequence;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A customer's request to return some of an order's products (Doc 19
 * section 19.33 - Phase I1a), from the order's own page - by its link's key -
 * or their account's: each product within what EcommerceReturnPolicy leaves
 * of it, the order locked so two requests never take the same products; why,
 * what they would like and their comments. Kept as Requested, numbered
 * RMA-00001; its customer e-mailed it arrived - one of the order's e-mails,
 * with the page it was asked from - and the Activity Log told, on the order,
 * put down to the customer. From Phase I1b the customer withdraws one still
 * Requested, the same two ways.
 */
class StorefrontReturns
{
    public function __construct(
        protected StorefrontOrderPage $orderPage,
        protected StorefrontCustomerOrders $accountOrders,
        protected EcommerceOrderRepository $orders,
        protected EcommerceReturnRepository $returns,
        protected EcommerceReturnPolicy $policy,
        protected WorkspaceSequence $sequence,
        protected StoreOrderMailer $mailer,
    ) {}

    /** $data as SubmitStoreReturnRequest takes it, for the order whose link carries $key. */
    public function byKey(string $code, string $key, array $data): EcommerceReturn
    {
        $order = $this->orderPage->show($code, $key);

        return $this->ask($order, $data, null, StorefrontOrderPlacement::linkOf($order->storefront, $key));
    }

    /** $data likewise, for $customer's order $id, signed in to their account. */
    public function ofAccount(StorefrontCustomer $customer, int $id, array $data): EcommerceReturn
    {
        $order = $this->accountOrders->show($customer, $id);

        return $this->ask($order, $data, $customer, self::accountLinkOf($order));
    }

    /**
     * Phase I1b: the return $number of the order whose link carries $key,
     * withdrawn by its customer while it is Requested - with what of the order
     * may be asked to return now (EcommerceReturnPolicy::returnable()).
     *
     * @return array{return: EcommerceReturn, returnable: array}
     */
    public function withdrawByKey(string $code, string $key, string $number): array
    {
        $order = $this->orderPage->show($code, $key);

        return $this->withdraw($order, $number, StorefrontOrderPlacement::linkOf($order->storefront, $key));
    }

    /**
     * Phase I1b: likewise, for $customer's order $id, signed in to their account.
     *
     * @return array{return: EcommerceReturn, returnable: array}
     */
    public function withdrawOfAccount(StorefrontCustomer $customer, int $id, string $number): array
    {
        $order = $this->accountOrders->show($customer, $id);

        return $this->withdraw($order, $number, self::accountLinkOf($order));
    }

    /** $order's page in its customer's account, where it has one - for the e-mails sent without its link's key. */
    public static function accountLinkOf(EcommerceOrder $order): ?string
    {
        return $order->storefront_customer_id === null ? null : rtrim((string) config('app.frontend_url'), '/').'/store/'.$order->storefront->code.'/account/orders/'.$order->id;
    }

    private function ask(EcommerceOrder $order, array $data, ?StorefrontCustomer $account, ?string $link): EcommerceReturn
    {
        $return = DB::transaction(function () use ($order, $data, $account, $link) {
            $locked = $this->orders->forFulfilling($order, true);
            $offer  = $this->policy->returnable($locked);

            if ($offer === []) {
                throw ValidationException::withMessages(['lines' => 'Nothing of this order can be returned now.']);
            }

            $return = $this->returns->create($locked, [
                'storefront_customer_id' => $account?->id,
                'number'                 => $this->number($locked),
                'status'                 => EcommerceReturn::REQUESTED,
                'reason'                 => $data['reason'],
                'resolution'             => $data['resolution'],
                'comments'               => trim((string) ($data['comments'] ?? '')) ?: null,
            ], $this->lines($offer, $data['lines']));

            $this->mailer->queue($locked, EcommerceOrderEmail::RETURN_REQUESTED, $link, ['return' => $return->id]);

            return $return;
        });

        ActivityLogService::recordCustomer($order->workspace, 'created', ($order->customer['name'] ?? 'The customer')." asked to return products of the order {$order->number}: {$return->number}", $order);

        return $return;
    }

    /**
     * Phase I1b: $order's return $number - read again locked, so it changes
     * once - cancelled while it is still Requested, by no one in the business:
     * its products may be asked for again, as what is returnable now says.
     * Its customer is e-mailed, and the order's log told.
     *
     * @return array{return: EcommerceReturn, returnable: array}
     */
    private function withdraw(EcommerceOrder $order, string $number, ?string $link): array
    {
        $return = DB::transaction(function () use ($order, $number, $link) {
            $return = $this->returns->forWithdrawing($order, $number) ?? abort(404, 'There is no such return for this order.');

            if ($return->status !== EcommerceReturn::REQUESTED) {
                throw ValidationException::withMessages(['return' => $return->status === EcommerceReturn::CANCELLED
                    ? "{$return->number} is cancelled already."
                    : "We have answered {$return->number} already: write to us about it instead."]);
            }

            $this->returns->update($return, ['status' => EcommerceReturn::CANCELLED, 'cancelled_at' => now()]);
            $this->mailer->queue($order, EcommerceOrderEmail::RETURN_CANCELLED, $link, ['return' => $return->id]);

            return $return;
        });

        ActivityLogService::recordCustomer($order->workspace, 'updated', ($order->customer['name'] ?? 'The customer')." withdrew the return request {$return->number} of the order {$order->number}", $order);

        return ['return' => $return->load('lines'), 'returnable' => $this->policy->returnable($order)];
    }

    /**
     * The products asked for, each within what is left of it in $offer
     * (EcommerceReturnPolicy::returnable()) - once each - as the return keeps
     * them: its order line, its title with its options, and how many.
     */
    private function lines(array $offer, array $asked): array
    {
        $lines = [];

        foreach (array_values($asked) as $at => $row) {
            $id = (int) $row['line'];

            if (! isset($offer[$id])) {
                throw ValidationException::withMessages(["lines.{$at}.line" => 'This product cannot be returned now.']);
            }

            if (isset($lines[$id])) {
                throw ValidationException::withMessages(["lines.{$at}.line" => 'Ask for each product once.']);
            }

            if (bccomp((string) $row['quantity'], $offer[$id]['left'], 3) > 0) {
                throw ValidationException::withMessages(["lines.{$at}.quantity" => 'Return '.rtrim(rtrim($offer[$id]['left'], '0'), '.').' at most.']);
            }

            $lines[$id] = ['ecommerce_order_line_id' => $id, 'title' => $this->title($offer[$id]['line']), 'quantity' => (string) $row['quantity']];
        }

        return $lines;
    }

    /** $line's product as it was ordered: its title, with its options. */
    private function title(EcommerceOrderLine $line): string
    {
        $options = array_column($line->options ?? [], 'value');

        return $options ? "{$line->title} (".implode(', ', $options).')' : $line->title;
    }

    /** The next number of the business's returns, RMA-00001 on - one taken already skipped. */
    private function number(EcommerceOrder $order): string
    {
        do {
            $number = EcommerceReturn::NUMBER_PREFIX.sprintf('%05d', $this->sequence->next($order->workspace_id, EcommerceReturn::NUMBER_SEQUENCE));
        } while ($this->returns->numberTaken($order->workspace, $number));

        return $number;
    }
}
