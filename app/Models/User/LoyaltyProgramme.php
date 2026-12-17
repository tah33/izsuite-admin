<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A loyalty programme (Doc 21 Phase F1a, 21.20 and 21.22): what its points
 * are called; the days, locations, sales channels and customers it issues
 * them for; how they are earned - for every so much of eligible sales value,
 * and by its rules - less what it leaves out; when they become usable: once
 * the sale is paid and, with a return period, that many days after it; when
 * they expire; what they are worth redeemed (Phase G); and its terms. A
 * draft until made active; paused and resumed; ended, it issues no more -
 * by hand, or by the scheduler after its last day; archived once ended.
 * Only an active one issues new points. Once active, it is kept.
 */
class LoyaltyProgramme extends Model
{
    public const DRAFT = 'draft';

    public const ACTIVE = 'active';

    public const PAUSED = 'paused';

    public const ENDED = 'ended';

    public const ARCHIVED = 'archived';

    public const STATUSES = [self::DRAFT, self::ACTIVE, self::PAUSED, self::ENDED, self::ARCHIVED];

    public const STATUS_NAMES = [
        self::DRAFT    => 'a draft',
        self::ACTIVE   => 'active',
        self::PAUSED   => 'paused',
        self::ENDED    => 'ended',
        self::ARCHIVED => 'archived',
    ];

    /** Where its sales come from, and the app each needs (21.20's participating sales channels). */
    public const CHANNELS = [
        'sales'         => 'Sales',
        'pos'           => 'Point of Sale',
        'store'         => 'Online Store',
        'subscriptions' => 'Subscriptions',
    ];

    public const CHANNEL_APPS = ['sales' => 'sales', 'pos' => 'pos', 'store' => 'ecommerce', 'subscriptions' => 'subscriptions'];

    public const MAX_NAME = 100;

    public const MAX_POINTS_NAME = 30;

    public const MAX_TERMS = 5000;

    public const MAX_POINTS = 1000000;

    public const MAX_AMOUNT = 1000000;

    public const MAX_RETURN_DAYS = 365;

    public const MAX_EXPIRY_MONTHS = 120;

    public const MAX_RULES = 50;

    public const MAX_EXCLUSIONS = 100;

    protected $fillable = [
        'workspace_id',
        'name',
        'points_name',
        'status',
        'starts_on',
        'ends_on',
        'all_locations',
        'channels',
        'all_customers',
        'earn_points',
        'earn_per',
        'exclude_tax',
        'exclude_shipping',
        'exclude_discounts',
        'exclude_gift_cards',
        'return_days',
        'expiry_months',
        'notify_tier_changes',
        'redeem_points',
        'redeem_value',
        'redeem_minimum',
        'redeem_max_percent',
        'terms',
        'created_by',
        'updated_by',
        'activated_at',
        'paused_at',
        'ended_at',
    ];

    protected $casts = [
        'starts_on'          => 'date',
        'ends_on'            => 'date',
        'all_locations'      => 'boolean',
        'channels'           => 'array',
        'all_customers'      => 'boolean',
        'earn_points'        => 'integer',
        'earn_per'           => 'decimal:2',
        'exclude_tax'        => 'boolean',
        'exclude_shipping'   => 'boolean',
        'exclude_discounts'  => 'boolean',
        'exclude_gift_cards' => 'boolean',
        'return_days'        => 'integer',
        'expiry_months'      => 'integer',
        'notify_tier_changes' => 'boolean',
        'redeem_points'      => 'integer',
        'redeem_value'       => 'decimal:2',
        'redeem_minimum'     => 'integer',
        'redeem_max_percent' => 'integer',
        'activated_at'       => 'datetime',
        'paused_at'          => 'datetime',
        'ended_at'           => 'datetime',
    ];

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function locations(): BelongsToMany
    {
        return $this->belongsToMany(Location::class, 'loyalty_programme_locations', 'programme_id');
    }

    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(CustomerGroup::class, 'loyalty_programme_groups', 'programme_id');
    }

    public function rules(): HasMany
    {
        return $this->hasMany(LoyaltyEarningRule::class, 'programme_id')->orderBy('id');
    }

    public function exclusions(): HasMany
    {
        return $this->hasMany(LoyaltyProgrammeExclusion::class, 'programme_id')->orderBy('id');
    }

    /** Doc 21 Phase F3a: its tiers, the first level first. */
    public function tiers(): HasMany
    {
        return $this->hasMany(LoyaltyTier::class, 'programme_id')->orderBy('level');
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(LoyaltyMembership::class, 'programme_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /** Ended or archived: kept as it was. */
    public function isClosed(): bool
    {
        return in_array($this->status, [self::ENDED, self::ARCHIVED], true);
    }

    /** Whether it issues points on $day (Y-m-d, the business's): active, from its first day to its last. */
    public function issuesOn(string $day): bool
    {
        return $this->status === self::ACTIVE && $this->starts_on !== null && $this->starts_on->toDateString() <= $day
            && ($this->ends_on === null || $this->ends_on->toDateString() >= $day);
    }

    /** Its rule of $kind, if it has one - one of the kinds it has once at most. */
    public function ruleOf(string $kind): ?LoyaltyEarningRule
    {
        return $this->rules->firstWhere('kind', $kind);
    }

    /** Those seen at $locationIds - every one for null: for every location, or for one of them. */
    public function scopeSeenAt(Builder $query, ?array $locationIds): Builder
    {
        return $query->when($locationIds !== null, fn (Builder $query) => $query->where(fn (Builder $query) => $query
            ->where('all_locations', true)
            ->orWhereHas('locations', fn (Builder $query) => $query->whereIn('locations.id', $locationIds))));
    }
}
