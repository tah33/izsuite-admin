<?php

namespace App\Repositories\User;

use App\Models\User\EcommerceOrder;
use App\Models\User\EcommerceReturn;
use App\Models\User\EcommerceReturnLine;
use App\Models\User\Workspace;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * Return requests (Doc 19 Phase I1a): one made for an order with its
 * products, a number checked as free, how much of each of an order's
 * products its returns hold, the business's a page at a time at a member's
 * locations (by their order's), and one of them with all it holds.
 */
class EcommerceReturnRepository
{
    /** Made for $order, so its business and storefront are never read from $data; with $lines, each a product's fields in the order asked. */
    public function create(EcommerceOrder $order, array $data, array $lines): EcommerceReturn
    {
        $return = new EcommerceReturn(['storefront_id' => $order->storefront_id, 'ecommerce_order_id' => $order->id, ...$data]);
        $return->workspace_id = $order->workspace_id;
        $return->save();

        foreach (array_values($lines) as $position => $line) {
            $return->lines()->create([...$line, 'position' => $position]);
        }

        return $return->load('lines');
    }

    public function update(EcommerceReturn $return, array $data): EcommerceReturn
    {
        $return->update($data);

        return $return;
    }

    public function numberTaken(Workspace $workspace, string $number): bool
    {
        return EcommerceReturn::query()->where('workspace_id', $workspace->id)->where('number', $number)->exists();
    }

    /** How much of each of $order's products its returns hold - rejected ones aside: [order line id => quantity]. */
    public function heldOf(EcommerceOrder $order): array
    {
        return EcommerceReturnLine::query()
            ->whereIn('ecommerce_return_id', EcommerceReturn::query()->select('id')->where('ecommerce_order_id', $order->id)->where('status', '!=', EcommerceReturn::REJECTED))
            ->groupBy('ecommerce_order_line_id')
            ->selectRaw('ecommerce_order_line_id, SUM(quantity) AS held')
            ->pluck('held', 'ecommerce_order_line_id')
            ->map(fn ($held) => (string) $held)
            ->all();
    }

    /**
     * The Returns page - the business's returns at $locationIds (any, when
     * null), the newest first, by status and storefront, or a number, its
     * order's number, or its customer's name or e-mail searched for - each
     * with its products and its order's number and customer.
     */
    public function paginateFor(Workspace $workspace, ?array $locationIds, array $filters, int $perPage): LengthAwarePaginator
    {
        $search = trim((string) ($filters['search'] ?? ''));

        return $this->at($workspace, $locationIds)
            ->when($filters['status'] ?? null, fn (Builder $query, string $status) => $query->where('status', $status))
            ->when($filters['storefront_id'] ?? null, fn (Builder $query, int|string $id) => $query->where('storefront_id', (int) $id))
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->where('number', 'like', "%{$search}%")
                ->orWhereHas('order', fn (Builder $order) => $order->where(fn (Builder $order) => $order
                    ->where('number', 'like', "%{$search}%")
                    ->orWhere('customer_email', 'like', '%'.mb_strtolower($search).'%')
                    ->orWhere('customer->name', 'like', "%{$search}%")))))
            ->with(['lines:id,ecommerce_return_id,title,quantity,position', 'order:id,number,customer,customer_email', 'storefront:id,name'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    /** $workspace's return $id at $locationIds (any, when null), with what its View shows - or none. */
    public function findFor(Workspace $workspace, int $id, ?array $locationIds): ?EcommerceReturn
    {
        return $this->at($workspace, $locationIds)
            ->with(['lines', 'order:id,number,customer,customer_email,currency,storefront_customer_id', 'storefront:id,name', 'decider:id,first_name,last_name'])
            ->find($id);
    }

    /** $workspace's return $id at $locationIds (any, when null), locked so it is answered once, with its order whole - or none. */
    public function forAnswering(Workspace $workspace, int $id, ?array $locationIds): ?EcommerceReturn
    {
        return $this->at($workspace, $locationIds)->lockForUpdate()->with(['order.storefront'])->find($id);
    }

    /** The return $id with what its e-mail shows - its order and store, and its products - or none. */
    public function findForEmail(int $id): ?EcommerceReturn
    {
        return EcommerceReturn::query()->with(['lines', 'order.storefront', 'order.workspace'])->find($id);
    }

    /** The business's returns, kept to those whose order is at $locationIds when given. */
    private function at(Workspace $workspace, ?array $locationIds): Builder
    {
        return EcommerceReturn::query()
            ->where('workspace_id', $workspace->id)
            ->when($locationIds !== null, fn (Builder $query) => $query->whereIn('ecommerce_order_id', EcommerceOrder::query()->select('id')->where('workspace_id', $workspace->id)->whereIn('location_id', $locationIds)));
    }
}
