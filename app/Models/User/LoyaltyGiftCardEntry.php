<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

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

    public const TYPES = [self::ISSUED, self::REDEEMED, self::RESTORED, self::ADJUSTED];

    public const MAX_REASON = 500;

    public const SOURCE_API = 'api';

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

    /** Doc 21 Phase H2a: a payment's giving back, once it is given back. */
    public function restoring(): HasOne
    {
        return $this->hasOne(self::class, 'restores_entry_id');
    }
}
