<?php

namespace App\Models\User;

use App\Enums\FileCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

/**
 * A line of an online order (Doc 19 Phase D4): a product bought - its
 * listing, variant and item, kept by name, options and SKU as the store
 * showed them - or the order's shipping. Its price as the business keeps
 * prices and where it came from (the item, or the storefront's price list),
 * its tax as it was, and its amounts - and as the store showed them. A line
 * of a product to deliver is marked shipped, with its weight (kg).
 */
class EcommerceOrderLine extends Model
{
    public const PRODUCT = 'product';

    public const SHIPPING = 'shipping';

    /** What its shipping line's name starts with, before its method's: "Shipping: Standard". */
    public const SHIPPING_NAME = 'Shipping: ';

    protected $fillable = [
        'kind',
        'catalog_product_id',
        'catalog_product_variant_id',
        'item_id',
        // Doc 20 Phase I4a: a subscription bought - its plan and the version bought.
        'customer_plan_id',
        'plan_version',
        'title',
        'options',
        'sku',
        'name',
        'unit',
        'quantity',
        'unit_price',
        'price_source',
        'price_list_id',
        'price_list_rule_id',
        'tax_rate_id',
        'tax_name',
        'tax_code',
        'tax_rate',
        'tax_treatment',
        'amount',
        'tax_amount',
        'shown_unit_price',
        'shown_amount',
        'weight',
        'shipped',
        'position',
    ];

    protected $casts = [
        'catalog_product_id'         => 'integer',
        'catalog_product_variant_id' => 'integer',
        'item_id'                    => 'integer',
        'customer_plan_id'           => 'integer',
        'plan_version'               => 'integer',
        'options'                    => 'array',
        'quantity'                   => 'decimal:3',
        'unit_price'                 => 'decimal:2',
        'price_list_id'              => 'integer',
        'price_list_rule_id'         => 'integer',
        'tax_rate_id'                => 'integer',
        'tax_rate'                   => 'decimal:4',
        'amount'                     => 'decimal:2',
        'tax_amount'                 => 'decimal:2',
        'shown_unit_price'           => 'decimal:2',
        'shown_amount'               => 'decimal:2',
        'weight'                     => 'decimal:3',
        'shipped'                    => 'boolean',
        'position'                   => 'integer',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(EcommerceOrder::class, 'ecommerce_order_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(CatalogProduct::class, 'catalog_product_id');
    }

    /** Phase F1: the price list its price came from, when it came from one. */
    public function priceList(): BelongsTo
    {
        return $this->belongsTo(PriceList::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /** Doc 20 Phase I4a: the plan a subscription bought is to - none for a product or its shipping. */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(CustomerPlan::class, 'customer_plan_id');
    }

    /** Phase G3a: a product that does not ship is a service, by its item - else a digital product. */
    public function isService(): bool
    {
        return $this->item?->type === Item::TYPE_SERVICE;
    }

    /** Doc 20 Phase I4b: a plan bought - its subscription made as the order is confirmed (Phase I4a) - not a service to perform. */
    public function isSubscription(): bool
    {
        return $this->plan_version !== null;
    }

    /** Doc 21 Phase H2j: a gift card bought - neither shipped nor delivered as a digital product: its cards are given, and their codes e-mailed, as its invoice is paid in full (LoyaltyGiftCardSales). */
    public function isGiftCard(): bool
    {
        return $this->item?->type === Item::TYPE_GIFT_CARD;
    }

    /** Phase G3b: its item's Digital Files, from its item's files, loaded - in the order they were added. */
    public function digitalFiles(): Collection
    {
        return ($this->item?->files ?? collect())->filter(fn (WorkspaceFile $file) => $file->collection === FileCollection::DigitalFiles)->sortBy('id')->values();
    }

    /** Phase G3a: how its item delivers it, as a digital product - by hand when the item says nothing. */
    public function deliveryMethod(): string
    {
        $method = $this->item?->delivery_method;

        return in_array($method, Item::DELIVERY_METHODS, true) ? $method : EcommerceOrderDelivery::MANUAL;
    }
}
