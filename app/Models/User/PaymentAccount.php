<?php

namespace App\Models\User;

use App\Models\Concerns\RecordsAuthors;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A cash drawer, bank account, mobile wallet, payment gateway or other account
 * one business takes or pays money with (Doc 05). Each uses one currency (Doc
 * 01 section 11): the business's base currency or one of its additional
 * currencies; it may belong to one location, to several (Doc 12 section 21),
 * or to the whole business.
 *
 * Its recorded balance is its opening balance - what it held on
 * opening_balance_date - plus the completed money in and less the completed
 * money out in its history (Doc 05 section 10). opening_balance_date is the
 * "2026-10-28" string the column holds.
 *
 * Its type decides which details it keeps (section 7): bank_name is the bank,
 * provider or description, account_number the account number, IBAN, wallet
 * number or reference; a bank adds its branch, SWIFT / BIC / routing code and
 * country, a wallet its merchant or till number, a gateway its merchant name
 * and settlement currency. allow_customer_payments and allow_supplier_payments
 * say what may be recorded in it; default_receiving and default_payment mark
 * the account each kind of payment starts with, one of each per currency and
 * location (section 8). show_on_documents prints its public details on
 * customer documents (section 9).
 */
class PaymentAccount extends Model
{
    use RecordsAuthors;

    public const TYPES = ['cash', 'bank', 'mobile_money', 'payment_gateway', 'other'];

    /** What each kind of default is for, and the flag an account needs to be it. */
    public const DEFAULTS = ['receiving' => 'allow_customer_payments', 'payment' => 'allow_supplier_payments'];

    protected $fillable = [
        'workspace_id',
        'type',
        'name',
        'currency',
        'responsible_user_id',
        'bank_name',
        'holder_name',
        'account_number',
        'branch',
        'swift_code',
        'bank_country',
        'merchant_name',
        'merchant_number',
        'settlement_currency',
        'opening_balance',
        'opening_balance_date',
        'payment_instructions',
        'show_on_documents',
        'allow_customer_payments',
        'allow_supplier_payments',
        'default_receiving',
        'default_payment',
        'notes',
        'is_active',
    ];

    /** The column defaults, so an account just made reads the same as one fetched. */
    protected $attributes = [
        'opening_balance'         => 0,
        'show_on_documents'       => false,
        'allow_customer_payments' => true,
        'allow_supplier_payments' => true,
        'default_receiving'       => false,
        'default_payment'         => false,
        'is_active'               => true,
    ];

    protected $casts = [
        'responsible_user_id'     => 'integer',
        'opening_balance'         => 'decimal:2',
        'show_on_documents'       => 'boolean',
        'allow_customer_payments' => 'boolean',
        'allow_supplier_payments' => 'boolean',
        'default_receiving'       => 'boolean',
        'default_payment'         => 'boolean',
        'is_active'               => 'boolean',
    ];

    /**
     * The Payment Accounts sidebar item shows once a business has one (Doc 01
     * section 6.2), so the first one made and the last one deleted each change
     * the sidebar: the business's nav_version goes up, and it is rebuilt.
     */
    protected static function booted(): void
    {
        static::created(function (self $account) {
            if ($account->workspace->paymentAccounts()->count() === 1) {
                $account->workspace->increment('nav_version');
            }
        });

        static::deleted(function (self $account) {
            if (! $account->workspace->paymentAccounts()->exists()) {
                $account->workspace->increment('nav_version');
            }
        });
    }

    // ── Relationships ──

    /** The business it belongs to. */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /** The locations it belongs to, by name - none for the whole business. */
    public function locations(): BelongsToMany
    {
        return $this->belongsToMany(Location::class, 'payment_account_locations')->orderBy('locations.name');
    }

    /** Who looks after it: a cash account's cashier or keyholder, if one was named (Doc 05 section 7.1). */
    public function responsibleUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsible_user_id');
    }

    /** Its history: each money in or out, whatever its status. */
    public function transactions(): HasMany
    {
        return $this->hasMany(AccountTransaction::class);
    }

    // ── Where it is used (Doc 12 section 21) ──

    /** @return list<int> its locations, none for the whole business */
    public function locationIds(): array
    {
        return $this->locations->modelKeys();
    }

    /** The one location it belongs to - null for the whole business, and for an account of several. */
    public function onlyLocation(): ?int
    {
        $ids = $this->locationIds();

        return count($ids) === 1 ? $ids[0] : null;
    }

    /** Whether it is used at $locationId: the whole business's is, everywhere. */
    public function servesLocation(?int $locationId): bool
    {
        return $this->locationIds() === [] || in_array($locationId, $this->locationIds(), true);
    }

    // ── Scopes ──

    /**
     * The accounts a user of the locations $ids may use (Doc 12 section 21):
     * the whole business's, and those of any of their locations - every one
     * for null.
     *
     * @param  list<int>|null  $ids
     */
    public function scopeUsableAt(Builder $query, ?array $ids): void
    {
        if ($ids !== null) {
            $query->where(fn (Builder $query) => $query->whereDoesntHave('locations')->orWhereHas('locations', fn (Builder $query) => $query->whereKey($ids)));
        }
    }
}
