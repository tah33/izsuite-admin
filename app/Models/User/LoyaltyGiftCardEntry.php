<?php

namespace App\Models\User;

use App\Support\Decimal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Doc 21 Phase H1a: a line of a gift card's history (21.27) - its value
 * issued, taken as a payment, given back or adjusted by hand, with the
 * balance it left. Written once and never changed: a correction is another
 * entry. Phase H2 takes it as a payment and gives it back.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $gift_card_id
 * @property string $type
 * @property string $amount
 * @property string $balance_after
 * @property string|null $reason
 * @property int|null $sales_document_id
 * @property int|null $restores_entry_id
 * @property string $source
 * @property \Illuminate\Support\Carbon $occurred_on
 * @property int|null $created_by
 */
class LoyaltyGiftCardEntry extends Model
{
    public const UPDATED_AT = null;

    public const ISSUED = 'issued';

    public const REDEEMED = 'redeemed';

    public const RESTORED = 'restored';

    public const ADJUSTED = 'adjusted';

    // Doc 21 Phase H2g: emptied as the sale it was sold on was credited or voided.
    public const CREDITED = 'credited';

    public const TYPES = [self::ISSUED, self::REDEEMED, self::RESTORED, self::ADJUSTED, self::CREDITED];

    public const MAX_REASON = 500;

    public const SOURCE_API = 'api';

    /** Doc 21 Phase H2e: taken, or given back, at the online store's checkout. */
    public const SOURCE_STOREFRONT = 'storefront';

    protected $table = 'loyalty_gift_card_entries';

    protected $fillable = [
        'workspace_id',
        'gift_card_id',
        'type',
        'amount',
        'balance_after',
        'reason',
        // Doc 21 Phase H2a: the invoice it was taken for or given back from, and the entry it gives back.
        'sales_document_id',
        'restores_entry_id',
        // Doc 21 Phase H2e: the online order it was taken for, or given back from.
        'ecommerce_order_id',
        'source',
        'occurred_on',
        'created_by',
    ];

    protected $casts = [
        'amount'        => 'decimal:2',
        'balance_after' => 'decimal:2',
        'occurred_on'   => 'date',
    ];

    public function giftCard(): BelongsTo
    {
        return $this->belongsTo(LoyaltyGiftCard::class, 'gift_card_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Doc 21 Phase H2a: the invoice its value was taken for, or given back from. */
    public function salesDocument(): BelongsTo
    {
        return $this->belongsTo(SalesDocument::class, 'sales_document_id');
    }

    /** Doc 21 Phase H2e: the online order its value was taken for at checkout, or given back from. */
    public function ecommerceOrder(): BelongsTo
    {
        return $this->belongsTo(EcommerceOrder::class, 'ecommerce_order_id');
    }

    /** Doc 21 Phase H2a: a payment's givings back - all of it by hand, or a share at a time by the Point of Sale's returns (Phase H2c). */
    public function restorings(): HasMany
    {
        return $this->hasMany(self::class, 'restores_entry_id')->orderBy('id');
    }

    /** Doc 21 Phase H2c: what of a payment was given back. Expects its givings back loaded. */
    public function givenBack(): string
    {
        return Decimal::sum($this->restorings->map(fn (self $entry) => (string) $entry->amount)->all());
    }

    /** Doc 21 Phase H2c: what of a payment still stands - what it paid, less what was given back. Expects its givings back loaded. */
    public function standing(): string
    {
        return bcsub(bcmul((string) $this->amount, '-1', 2), $this->givenBack(), 2);
    }
}
