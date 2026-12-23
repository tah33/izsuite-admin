<?php

namespace App\Http\Requests\Api\Items;

use App\Enums\ItemLabel;
use App\Models\User\Item;
use App\Models\User\LoyaltyGiftCard;
use App\Models\User\TaxRate;
use App\Repositories\User\ItemLabelRepository;
use App\Repositories\User\ItemRepository;
use App\Repositories\User\SalesDocumentRepository;
use App\Repositories\User\TaxRateRepository;
use App\Services\User\Apps\WorkspaceApps;
use App\Support\Barcodes;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class SaveItemRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * The same for adding and for editing (Doc 04). The name, type, usage and
     * unit are required. A SKU and a barcode are each unique within the
     * business, and an item being edited may keep its own.
     *
     * Prices are in the business's base currency, never negative, to the
     * cent. The sales and purchase tax are rates of this business for that
     * side (Doc 04 sections 8 to 10). An optional field left out of an update
     * is left as it was - how a form keeps what it hides: the purchase side of
     * an item only sold, a physical product's warranty once it is something
     * else, its taxes while taxes are off.
     *
     * A combo is only sold. It needs its pricing and display methods, two or
     * more components with quantities above zero, and - priced on its own - a
     * sales price.
     *
     * A gift card (Doc 21 Phase H2g) is only sold, its sales price its value -
     * above zero, at most what a card holds - with no sales tax.
     */
    public function rules(): array
    {
        $workspace  = $this->attributes->get('workspace');
        $combo      = $this->input('type') === Item::TYPE_COMBO;
        $giftCard   = $this->input('type') === Item::TYPE_GIFT_CARD;
        $warranty   = $this->boolean('warranty_available');
        $price      = ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999999.99'];
        $text       = ['nullable', 'string', 'max:5000'];
        $unique     = fn (string $column) => Rule::unique(Item::class, $column)->where('workspace_id', $workspace?->id)->ignore($this->route('id'));
        $inBusiness = fn (string $table) => Rule::exists($table, 'id')->where('workspace_id', $workspace?->id);
        $taxFor     = fn (string $side) => Rule::exists(TaxRate::class, 'id')->where('workspace_id', $workspace?->id)->where("for_{$side}", true);

        return [
            'type'                  => ['required', Rule::in(Item::TYPES)],
            'usage'                 => ['required', Rule::in($combo || $giftCard ? [Item::USAGE_SALES] : Item::USAGES)],
            'name'                  => ['required', 'string', 'max:255'],
            'unit'                  => ['required', 'string', 'max:20'],
            'sku'                   => ['nullable', 'string', 'max:64', $unique('sku')],
            'barcode'               => ['nullable', 'string', 'max:64', $unique('barcode')],
            'category_id'           => ['nullable', 'integer', $inBusiness('item_categories')],
            'brand_id'              => ['nullable', 'integer', $inBusiness('item_brands')],
            'description'           => $text,
            'sale_price'            => [Rule::requiredIf(($combo && $this->input('combo_pricing') === 'fixed') || $giftCard), ...$price, ...($giftCard ? ['gt:0', 'max:'.LoyaltyGiftCard::MAX_VALUE] : [])],
            'sales_tax_id'          => ['nullable', 'integer', 'prohibited_if:type,'.Item::TYPE_GIFT_CARD, $taxFor(TaxRate::SALES)],
            'sales_description'     => $text,
            // The full Sales app's (Doc 16 Phase B): sent only from its form, null for the business's.
            'invoice_policy'        => ['sometimes', 'nullable', Rule::in(['ordered', 'delivered'])],
            'purchase_price'        => $price,
            'purchase_tax_id'       => ['nullable', 'integer', $taxFor(TaxRate::PURCHASES)],
            'purchase_description'  => $text,
            'delivery_method'       => ['nullable', Rule::in(Item::DELIVERY_METHODS)],
            'delivery_instructions' => $text,
            'warranty_available'    => ['sometimes', 'boolean'],
            'warranty_period'       => [Rule::requiredIf($warranty), 'nullable', 'integer', 'min:1', 'max:1000'],
            'warranty_unit'         => [Rule::requiredIf($warranty), 'nullable', Rule::in(Item::WARRANTY_UNITS)],
            'warranty_start_rule'   => [Rule::requiredIf($warranty), 'nullable', Rule::in(Item::WARRANTY_START_RULES)],
            'warranty_terms'        => $text,
            'combo_pricing'         => [Rule::requiredIf($combo), 'nullable', Rule::in(Item::COMBO_PRICING)],
            'combo_display'         => [Rule::requiredIf($combo), 'nullable', Rule::in(Item::COMBO_DISPLAY)],
            'components'            => [Rule::requiredIf($combo), 'nullable', 'array', 'min:2', 'max:50'],
            'components.*.item_id'  => ['required', 'integer', 'distinct'],
            'components.*.quantity' => ['required', 'numeric', 'decimal:0,3', 'gt:0', 'max:999999999.999'],
            'is_active'             => ['sometimes', 'boolean'],
        ];
    }

    /**
     * What needs the database: a combo's components are active items of this
     * business that are sold, never a combo and never the combo itself. And an
     * item that is already part of a combo can neither become a combo nor
     * stop being sold.
     *
     * Only this business's rows are read. An id of another business's item is
     * answered with a 404 by the service, without a word about its combos.
     */
    public function after(): array
    {
        return [function (Validator $validator) {
            $edited = $this->route('id')
                ? app(ItemRepository::class)->findInWorkspace($this->attributes->get('workspace')?->id, (int) $this->route('id'))
                : null;

            if ($this->route('id') && ! $edited) {
                return;
            }

            $this->checkLabels($validator, $edited);
            $this->checkComponents($validator, $edited);
            $this->checkUseInCombos($validator, $edited);
            $this->checkTaxes($validator, $edited);
            $this->checkBarcode($validator, $edited);
            $this->checkGiftCard($validator, $edited);
        }];
    }

    /** A category or brand switched off stays on the item that has it, and is given to no other (Doc 11 section 18). */
    private function checkLabels(Validator $validator, ?Item $edited): void
    {
        foreach (['category_id' => ItemLabel::Category, 'brand_id' => ItemLabel::Brand] as $key => $label) {
            $id = $this->input($key);

            if (! is_numeric($id) || $validator->errors()->has($key) || (int) $id === $edited?->{$key}) {
                continue;
            }

            $row = app(ItemLabelRepository::class)->findFor($this->attributes->get('workspace'), $label, (int) $id);

            if ($row && ! $row->is_active) {
                $validator->errors()->add($key, "{$row->name} is switched off.");
            }
        }
    }

    /**
     * A barcode is of the business's format (Doc 11 section 18) - one the item
     * already has may stay, so the rest of it can still be edited.
     */
    private function checkBarcode(Validator $validator, ?Item $edited): void
    {
        $barcode = $this->input('barcode');
        $format  = $this->attributes->get('workspace')?->barcode_format ?? 'any';

        if (! is_string($barcode) || $barcode === '' || $barcode === $edited?->barcode || $validator->errors()->has('barcode')) {
            return;
        }

        if (! Barcodes::valid($barcode, $format)) {
            $validator->errors()->add('barcode', Barcodes::rule($format));
        }
    }

    /**
     * A tax switched off since the item was given it may stay, so the rest of
     * the item can still be edited; a newly chosen one must be active.
     */
    private function checkTaxes(Validator $validator, ?Item $edited): void
    {
        foreach (['sales_tax_id', 'purchase_tax_id'] as $key) {
            $id = $this->input($key);

            if (! is_numeric($id) || $validator->errors()->has($key) || (int) $id === $edited?->{$key}) {
                continue;
            }

            $rate = app(TaxRateRepository::class)->findFor($this->attributes->get('workspace'), (int) $id);

            if ($rate && ! $rate->is_active) {
                $validator->errors()->add($key, "{$rate->name} is inactive. Choose an active tax.");
            }
        }
    }

    /**
     * A component that has been deactivated since it was added may stay, so
     * the rest of the combo can still be edited: it only stops the combo being
     * used in new sales (Doc 04 section 14). A new one must be active.
     */
    private function checkComponents(Validator $validator, ?Item $edited): void
    {
        $rows = $this->input('components');

        if ($this->input('type') !== Item::TYPE_COMBO || ! is_array($rows)) {
            return;
        }

        $ids   = collect($rows)->pluck('item_id')->filter(fn ($id) => is_numeric($id))->map(fn ($id) => (int) $id);
        $items = app(ItemRepository::class)->findManyInWorkspace($this->attributes->get('workspace')?->id, $ids)->keyBy('id');
        $kept  = $edited ? app(ItemRepository::class)->componentIdsOf($edited) : [];

        foreach ($rows as $index => $row) {
            $key = "components.{$index}.item_id";

            if (! is_array($row) || $validator->errors()->has($key)) {
                continue;
            }

            $component = $items->get((int) ($row['item_id'] ?? 0));

            $message = match (true) {
                $component === null                                              => 'Choose an item of this business.',
                $component->id === $edited?->id                                  => 'A combo cannot contain itself.',
                $component->isCombo()                                            => 'A combo cannot contain another combo.',
                $component->isGiftCard()                                         => 'A gift card cannot be part of a combo.',
                ! $component->is_active && ! in_array($component->id, $kept, true) => "{$component->name} is inactive.",
                ! $component->isSold()                                           => "{$component->name} is only purchased, so it cannot be sold in a combo.",
                default                                                          => null,
            };

            if ($message) {
                $validator->errors()->add($key, $message);
            }
        }
    }

    private function checkUseInCombos(Validator $validator, ?Item $edited): void
    {
        if (! $edited || $validator->errors()->hasAny(['type', 'usage'])) {
            return;
        }

        $combo = app(ItemRepository::class)->firstComboNamedUsing($edited);

        if (! $combo) {
            return;
        }

        if ($this->input('type') === Item::TYPE_COMBO) {
            $validator->errors()->add('type', "This item is part of the combo \"{$combo->name}\", so it cannot be a combo itself.");
        } elseif ($this->input('type') === Item::TYPE_GIFT_CARD) {
            $validator->errors()->add('type', "This item is part of the combo \"{$combo->name}\", so it cannot be a gift card.");
        } elseif ($this->input('usage') === Item::USAGE_PURCHASE) {
            $validator->errors()->add('usage', "This item is part of the combo \"{$combo->name}\", so it must stay sold.");
        }
    }

    /**
     * Doc 21 Phase H2g: a gift card is sold with Loyalty on - one made before
     * it was switched off may still be edited. An item on sales documents
     * already keeps its kind as to gift cards, so what they sold stays so.
     */
    private function checkGiftCard(Validator $validator, ?Item $edited): void
    {
        if ($validator->errors()->has('type')) {
            return;
        }

        $giftCard = $this->input('type') === Item::TYPE_GIFT_CARD;
        $was      = $edited?->type === Item::TYPE_GIFT_CARD;

        if ($giftCard && ! $was && ! WorkspaceApps::for($this->attributes->get('workspace'))->has('loyalty')) {
            $validator->errors()->add('type', 'Gift cards are sold with the Loyalty app: switch it on first.');
        } elseif ($edited && $giftCard !== $was && app(SalesDocumentRepository::class)->usesItem($edited)) {
            $validator->errors()->add('type', $was
                ? 'It has been sold as a gift card, so it stays one.'
                : 'It is on sales documents already, so it cannot become a gift card: add a new item for gift cards.');
        }
    }

    public function attributes(): array
    {
        return [
            'sku'                   => 'SKU',
            'unit'                  => 'unit of measure',
            'category_id'           => 'category',
            'brand_id'              => 'brand',
            'sale_price'            => 'sales price',
            'sales_tax_id'          => 'sales tax',
            'purchase_tax_id'       => 'purchase tax',
            'warranty_period'       => 'warranty period',
            'components.*.item_id'  => 'component',
            'components.*.quantity' => 'quantity',
        ];
    }

    public function messages(): array
    {
        return [
            'type.in'                     => 'Choose physical product, digital product, service, combo or gift card.',
            'usage.in'                    => match ($this->input('type')) {
                Item::TYPE_COMBO     => 'A combo can only be sold.',
                Item::TYPE_GIFT_CARD => 'A gift card can only be sold.',
                default              => 'Choose sales, purchase or both.',
            },
            'sku.unique'                  => 'Another item of this business already has that SKU.',
            'barcode.unique'              => 'Another item of this business already has that barcode.',
            'category_id.exists'          => 'Choose one of this business\'s categories.',
            'brand_id.exists'             => 'Choose one of this business\'s brands.',
            'sales_tax_id.exists'         => 'Choose one of this business\'s sales taxes.',
            'purchase_tax_id.exists'      => 'Choose one of this business\'s purchase taxes.',
            'sale_price.required'         => $this->input('type') === Item::TYPE_GIFT_CARD ? 'A gift card needs its value as its sales price.' : 'A combo with its own price needs a sales price.',
            'sale_price.gt'               => 'A gift card needs a value above zero.',
            'sales_tax_id.prohibited_if'  => 'A gift card takes no tax: tax is charged on what it pays for.',
            ...($this->input('type') === Item::TYPE_GIFT_CARD ? ['sale_price.max' => 'A gift card holds at most '.number_format(LoyaltyGiftCard::MAX_VALUE, 2).'.'] : []),
            'components.required'         => 'A combo needs at least two components.',
            'components.min'              => 'A combo needs at least two components.',
            'components.*.item_id.distinct' => 'Each item can be a component once.',
            'components.*.quantity.gt'    => 'The quantity must be more than zero.',
            'decimal'                     => 'The :attribute has too many decimal places.',
        ];
    }
}
