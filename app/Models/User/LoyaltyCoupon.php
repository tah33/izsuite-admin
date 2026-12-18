<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Doc 21 Phase G1a: a Loyalty coupon (21.26) - its code, what it takes
 * off, when, for whom, through which channels and on what, how often, and
 * whether it goes with other discounts. Stored a draft, active or disabled;
 * shown scheduled before its first day and expired after its last.
 */
class LoyaltyCoupon extends Model
{
    public const DRAFT = 'draft';

    public const ACTIVE = 'active';

    public const DISABLED = 'disabled';

    public const STATUSES = [self::DRAFT, self::ACTIVE, self::DISABLED];

    /** Where an active coupon stands on a day, besides its stored statuses. */
    public const SCHEDULED = 'scheduled';

    public const EXPIRED = 'expired';

    public const STATES = [self::DRAFT, self::SCHEDULED, self::ACTIVE, self::EXPIRED, self::DISABLED];

    public const PERCENTAGE = 'percentage';

    public const AMOUNT = 'amount';

    public const FREE_SHIPPING = 'free_shipping';

    /** Doc 21 Phase G4a: one of the items it is for free - the cheapest. */
    public const FREE_ITEM = 'free_item';

    public const DISCOUNT_TYPES = [self::PERCENTAGE, self::AMOUNT, self::FREE_SHIPPING, self::FREE_ITEM];

    /** Where it is taken, and the app each needs. */
    public const CHANNELS = [
        'sales' => 'Sales',
        'pos'   => 'Point of Sale',
        'store' => 'Online Store',
    ];

    public const CHANNEL_APPS = ['sales' => 'sales', 'pos' => 'pos', 'store' => 'ecommerce'];

    public const MAX_NAME = 100;

    public const MAX_CODE = 40;

    public const MAX_AMOUNT = 1000000;

    public const MAX_USES = 1000000;

    public const MAX_ITEMS = 100;

    /** Where it stands on the business's today, set by the service for its resource. */
    public ?string $currentState = null;

    protected $fillable = [
        'workspace_id',
        'name',
        'code',
        'discount_type',
        'discount_value',
        'max_discount',
        'starts_on',
        'ends_on',
        'channels',
        'all_customers',
        'contact_id',
        'all_items',
        'minimum',
        'usage_limit',
        'per_customer_limit',
        'combines',
        'status',
        'activated_at',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'discount_value'     => 'decimal:2',
        'max_discount'       => 'decimal:2',
        'starts_on'          => 'date',
        'ends_on'            => 'date',
        'channels'           => 'array',
        'all_customers'      => 'boolean',
        'all_items'          => 'boolean',
        'minimum'            => 'decimal:2',
        'usage_limit'        => 'integer',
        'per_customer_limit' => 'integer',
        'combines'           => 'boolean',
        'activated_at'       => 'datetime',
    ];

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(CustomerGroup::class, 'loyalty_coupon_groups', 'coupon_id');
    }

    /** Doc 21 Phase G4a: the customer a code of their own is for - a reward's. */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(LoyaltyCouponItem::class, 'coupon_id')->orderBy('id');
    }

    /** Where it was taken (Doc 21 Phase G2a): a draft's not yet redeemed, a voided sale's released. */
    public function redemptions(): HasMany
    {
        return $this->hasMany(LoyaltyCouponRedemption::class, 'coupon_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /** Where it stands on $day (Y-m-d): scheduled before its first day and expired after its last while active. */
    public function stateOn(string $day): string
    {
        if ($this->status !== self::ACTIVE) {
            return $this->status;
        }

        return match (true) {
            $this->starts_on !== null && $this->starts_on->toDateString() > $day => self::SCHEDULED,
            $this->ends_on !== null && $this->ends_on->toDateString() < $day     => self::EXPIRED,
            default                                                             => self::ACTIVE,
        };
    }
}
