<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Doc 21 Phase H1a: a gift card (21.27) - its number, its code, its value
 * and balance in the currency it was issued in, its status, the day it was
 * issued and its last day, if any, and its customer, if any.
 *
 * Its code is protected: kept encrypted, found by the hash of its letters
 * and digits, shown by its last four - in full only when it is issued and
 * to whoever manages gift cards, who asks for it. Stored inactive, active
 * or disabled; while active, shown expired after its last day and used once
 * nothing is left on it. Its balance moves only through its entries.
 *
 * @property int $id
 * @property int $workspace_id
 * @property string $number
 * @property string $code
 * @property string $code_hash
 * @property string $last4
 * @property string $currency
 * @property string $initial_value
 * @property string $balance
 * @property string $status
 * @property \Illuminate\Support\Carbon $issued_on
 * @property \Illuminate\Support\Carbon|null $activated_at
 * @property \Illuminate\Support\Carbon|null $expires_on
 * @property int|null $contact_id
 * @property string|null $notes
 * @property string $source
 * @property int|null $created_by
 * @property int|null $updated_by
 */
class LoyaltyGiftCard extends Model
{
    public const INACTIVE = 'inactive';

    public const ACTIVE = 'active';

    public const DISABLED = 'disabled';

    public const STATUSES = [self::INACTIVE, self::ACTIVE, self::DISABLED];

    // Issued inactive - to be made active later - or active.
    public const ISSUED_AS = [self::INACTIVE, self::ACTIVE];

    // While active: past its last day, or nothing left on it.
    public const EXPIRED = 'expired';

    public const USED = 'used';

    public const STATES = [self::ACTIVE, self::INACTIVE, self::USED, self::EXPIRED, self::DISABLED];

    // Doc 21 Phase H2: why a card that is not active pays nothing, by where it stands.
    public const NOT_USABLE = [
        self::INACTIVE => 'It is not active yet: make it active first.',
        self::USED     => 'Nothing is left on it.',
        self::EXPIRED  => 'Its last day has passed.',
        self::DISABLED => 'It is disabled.',
    ];

    public const MAX_VALUE = 10000000;

    public const MAX_NOTES = 1000;

    public const NUMBER_SEQUENCE = 'loyalty_gift_card';

    public const NUMBER_PREFIX = 'GC-';

    // Sixteen of these, with no 0, 1, I or O to be misread: 80 bits.
    public const CODE_ALPHABET = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';

    public const CODE_LENGTH = 16;

    public const SOURCE_API = 'api';

    // Doc 21 Phase H2g: made for a unit of an invoice's Gift Card line, once the invoice was paid.
    public const SOURCE_SALE = 'sale';

    // Where it stands today, as stateOn() says: set when it is read, never saved.
    public ?string $currentState = null;

    protected $table = 'loyalty_gift_cards';

    protected $fillable = [
        'workspace_id',
        'number',
        'code',
        'code_hash',
        'last4',
        'currency',
        'initial_value',
        'balance',
        'status',
        'issued_on',
        'activated_at',
        'expires_on',
        'contact_id',
        'notes',
        'source',
        // Doc 21 Phase H2g: the invoice and line it was sold on, and when their credit or the invoice voided took it back.
        'sales_document_id',
        'sales_document_line_id',
        'taken_back_at',
        'created_by',
        'updated_by',
    ];

    // Never written out with the card: the code is asked for on its own.
    protected $hidden = ['code', 'code_hash'];

    protected $casts = [
        'code'          => 'encrypted',
        'initial_value' => 'decimal:2',
        'balance'       => 'decimal:2',
        'issued_on'     => 'date',
        'activated_at'  => 'datetime',
        'expires_on'    => 'date',
        'taken_back_at' => 'datetime',
    ];

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    /** Doc 21 Phase H2g: the invoice it was sold on - none for one issued by hand. */
    public function sale(): BelongsTo
    {
        return $this->belongsTo(SalesDocument::class, 'sales_document_id');
    }

    public function entries(): HasMany
    {
        return $this->hasMany(LoyaltyGiftCardEntry::class, 'gift_card_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /** Where it stands on $day: disabled, inactive, expired after its last day, used once nothing is left, or active. */
    public function stateOn(string $day): string
    {
        return match (true) {
            $this->status !== self::ACTIVE                                       => $this->status,
            $this->expires_on !== null && $this->expires_on->toDateString() < $day => self::EXPIRED,
            (float) $this->balance <= 0                                          => self::USED,
            default                                                              => self::ACTIVE,
        };
    }

    /** $code's letters and digits alone, in capitals: as it is kept and found, however it was typed. */
    public static function normalize(string $code): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $code));
    }

    /** The hash a card with $code is found by. */
    public static function hashOf(string $code): string
    {
        return hash('sha256', self::normalize($code));
    }

    /** $code as it is shown and given: in fours, with dashes. */
    public static function written(string $code): string
    {
        return implode('-', str_split(self::normalize($code), 4));
    }
}
