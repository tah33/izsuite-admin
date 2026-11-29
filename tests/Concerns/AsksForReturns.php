<?php

namespace Tests\Concerns;

use App\Models\User\EcommerceFulfilment;
use App\Models\User\EcommerceOrder;
use App\Models\User\EcommerceOrderLine;
use App\Models\User\EcommerceReturn;
use App\Models\User\User;
use App\Models\User\WorkspaceMember;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/**
 * Return requests' tests (Doc 19 section 19.33 - Phases I1a and I1b): Rahman
 * Shop selling the Ceramic Mug ($8), the Tea Towel ($3) and an E-Book ($4) on
 * 29 November 2026, e-mails faked; an order of two mugs, a towel and the
 * e-book, shipped, a return asked for by its link, and a member of the
 * business with chosen permissions at chosen locations. With
 * ChecksOutAStore, RunsAStorefront, SignsInStoreCustomers and
 * SignsIntoBusinesses.
 */
trait AsksForReturns
{
    protected const ORDERS = '/api/v1/ecommerce/orders';

    protected const RETURNS = '/api/v1/ecommerce/returns';

    protected const TODAY = '2026-11-29';

    /** The last order's link key. */
    protected string $key = '';

    protected function openReturnsStore(): void
    {
        Mail::fake();
        $this->travelTo(self::TODAY.' 10:00:00');
        $this->openStorefront([
            'Ceramic Mug' => ['sale_price' => '8.00'],
            'Tea Towel'   => ['sale_price' => '3.00'],
            'E-Book'      => ['sale_price' => '4.00', 'type' => 'digital'],
        ]);
        foreach (['Ceramic Mug', 'Tea Towel', 'E-Book'] as $name) {
            $this->listed($name);
        }
        $this->setUpCheckout();
    }

    /** An order of two mugs, a towel and an e-book, paid on delivery and confirmed - placed signed in by $token, if given. */
    protected function placed(?string $token = null): EcommerceOrder
    {
        $cart = $this->cartWith(['ceramic-mug' => 2, 'tea-towel' => 1, 'e-book' => 1]);
        $this->key = $this->asCustomer($token)->withHeaders(['X-Cart-Token' => $cart])->postJson(self::STORE.'/checkout', $this->order('28.00', ['payment_method_id' => $this->ids['Cash on Delivery']]))->assertCreated()->json('data.key') ?? '';
        $this->flushHeaders();
        Sanctum::actingAs($this->user);
        $order = EcommerceOrder::query()->latest('id')->firstOrFail();
        $this->postJson(self::ORDERS."/{$order->id}/confirm")->assertOk();

        return $order;
    }

    protected function line(EcommerceOrder $order, string $title): EcommerceOrderLine
    {
        return $order->lines()->where('title', $title)->sole();
    }

    /** $order's mugs (or $quantities) shipped today - and delivered on $deliveredOn, if given, marked so that day. */
    protected function ship(EcommerceOrder $order, array $quantities = ['Ceramic Mug' => 2, 'Tea Towel' => 0], ?string $deliveredOn = null): void
    {
        Sanctum::actingAs($this->user);
        $this->postJson(self::ORDERS."/{$order->id}/shipments", [
            'lines'      => collect($quantities)->map(fn ($quantity, $title) => ['id' => $this->line($order, $title)->id, 'quantity' => $quantity])->values()->all(),
            'shipped_on' => self::TODAY,
        ])->assertOk();

        if ($deliveredOn) {
            $this->travelTo($deliveredOn.' 10:00:00');
            $shipment = EcommerceFulfilment::where('ecommerce_order_id', $order->id)->latest('id')->firstOrFail();
            $this->postJson(self::ORDERS."/{$order->id}/fulfilments/{$shipment->id}/complete", ['completed_on' => $deliveredOn])->assertOk();
        }
    }

    /** The last order's own page, by its link. */
    protected function page(): TestResponse
    {
        return $this->asCustomer(null)->getJson(self::STORE."/orders/{$this->key}");
    }

    protected function ask(array $lines, array $fields = [], ?string $path = null): TestResponse
    {
        return $this->postJson($path ?? self::STORE."/orders/{$this->key}/returns", ['lines' => $lines, 'reason' => 'damaged', 'resolution' => 'refund', 'comments' => 'One arrived chipped.', ...$fields]);
    }

    /** A return of one of $order's mugs - or $lines, by title and how many - asked for by its link: its id. */
    protected function asked(EcommerceOrder $order, array $fields = [], array $lines = ['Ceramic Mug' => 1]): int
    {
        $this->asCustomer(null)->ask(collect($lines)->map(fn ($quantity, $title) => ['line' => $this->line($order, $title)->id, 'quantity' => $quantity])->values()->all(), $fields)->assertCreated();

        return EcommerceReturn::query()->latest('id')->value('id');
    }

    protected function member(array $permissions, ?array $locations = null): User
    {
        $user   = User::factory()->create();
        $role   = $this->business->roles()->create(['name' => 'Role '.$user->id, 'permissions' => $permissions]);
        $member = $this->business->members()->create([
            'user_id' => $user->id, 'status' => 'active', 'role_id' => $role->id,
            'location_access' => $locations === null ? WorkspaceMember::ALL_LOCATIONS : WorkspaceMember::SELECTED_LOCATIONS,
        ]);
        $member->locations()->sync($locations ?? []);

        return $user;
    }
}
