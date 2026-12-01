<?php

namespace App\Models\User;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Settings → eCommerce (Doc 19 section 19.37 - Phase A1): the business's own
 * rules for its storefronts - whether a guest may check out (19.15), whether
 * a customer's account waits for their e-mail to be verified (19.16),
 * whether prices are shown with tax or without it (19.13), and the prefix of
 * its online orders' numbers. From Phase C6b, whether its storefronts show a
 * cookie notice, and its words (none: izSuite's own). From Phase H3a, how
 * many hours a cart whose customer is known goes unused before it is
 * Abandoned; from Phase H4b, what a request for a quotation also becomes -
 * nothing more, a CRM lead while CRM is on, or (Phase H4c) a draft quotation;
 * from Phase H4d, whether a customer may attach files to one. From Phase
 * I4a, whether the storefronts take product reviews - off, each waiting for
 * moderation, or published at once - and the words that hold one back. From
 * Phase I5, the business's own words in each of an order's e-mails to its
 * customer, and which optional ones it does not send.
 */
class EcommerceSetting extends Model
{
    public const WITH_TAX = 'with_tax';

    public const WITHOUT_TAX = 'without_tax';

    public const PRICE_DISPLAYS = [self::WITH_TAX, self::WITHOUT_TAX];

    /** Phase D4: whether checkout asks for a phone number. */
    public const PHONE_FIELDS = ['required', 'optional', 'hidden'];

    /** Phase H4c: what a request for a quotation also becomes - nothing more, a CRM lead (while CRM is on) or a draft quotation. */
    public const BECOME_NOTHING = 'nothing';

    public const BECOME_LEAD = 'lead';

    public const BECOME_QUOTATION = 'quotation';

    public const QUOTE_REQUESTS_BECOME = [self::BECOME_NOTHING, self::BECOME_LEAD, self::BECOME_QUOTATION];

    /** Phase I4a: whether the storefronts take and show product reviews - and whether each waits for moderation or is published at once. */
    public const REVIEWS_OFF = 'off';

    public const REVIEWS_MODERATED = 'moderated';

    public const REVIEWS_IMMEDIATE = 'immediate';

    public const PRODUCT_REVIEWS = [self::REVIEWS_OFF, self::REVIEWS_MODERATED, self::REVIEWS_IMMEDIATE];

    protected $fillable = [
        'guest_checkout',
        'verify_customer_email',
        'price_display',
        'order_prefix',
        // Phase D3: how many days a cart is kept without activity.
        'cart_days',
        // Phase H3a: how many hours a cart whose customer is known goes unused before it is Abandoned.
        'abandoned_hours',
        // Phase H4b, a choice from H4c: what a request for a quotation also becomes (QUOTE_REQUESTS_BECOME).
        'quote_requests_become',
        // Phase H4d: whether a customer may attach files to a request for a quotation.
        'quote_request_files',
        // Phase D4: whether checkout asks for a phone number - required, optional or hidden - and a note.
        'checkout_phone',
        'checkout_notes',
        'cookie_notice',
        'cookie_notice_text',
        // Phase F4: Review Orders Above (base currency; none to start), and whether such orders are held as placed.
        'review_above',
        'hold_for_review',
        // Phase F6a: how many days a payment link works (7 to start), and whether one may ask less than is owed (off).
        'payment_link_days',
        'partial_payments',
        // Phase G3b: for how many days a delivered download works (30) and how many times each file (5) - null for no
        // limit - and whether downloading needs the customer signed in to their account (off).
        'download_days',
        'download_limit',
        'downloads_need_account',
        // Phase I1a: for how many days after an order's products reach the customer they may ask for a return (30) - null:
        // the store takes no return requests online.
        'return_days',
        // Phase I4a: product reviews - off, each moderated, or published at once (PRODUCT_REVIEWS) - and the words, separated by
        // commas, that hold one for moderation even when they are published at once.
        'product_reviews',
        'review_held_words',
        // Phase I5: the order e-mails' own words and those not sent, by kind - {kind: {words?, off?}} - null for none.
        'customer_emails',
    ];

    protected $casts = [
        'guest_checkout'        => 'boolean',
        'verify_customer_email' => 'boolean',
        'cookie_notice'         => 'boolean',
        'cart_days'             => 'integer',
        'abandoned_hours'       => 'integer',
        'quote_request_files'   => 'boolean',
        'checkout_notes'        => 'boolean',
        'review_above'          => 'decimal:2',
        'hold_for_review'       => 'boolean',
        'payment_link_days'     => 'integer',
        'partial_payments'      => 'boolean',
        'download_days'         => 'integer',
        'download_limit'        => 'integer',
        'downloads_need_account' => 'boolean',
        'return_days'           => 'integer',
        'customer_emails'       => 'array',
    ];

    // The columns' defaults, so settings never saved read as they would be.
    protected $attributes = [
        'guest_checkout'        => true,
        'verify_customer_email' => true,
        'price_display'         => self::WITH_TAX,
        'order_prefix'          => 'EC-',
        'cart_days'             => 30,
        'abandoned_hours'       => 24,
        'quote_requests_become' => self::BECOME_LEAD,
        'quote_request_files'   => false,
        'checkout_phone'        => 'required',
        'checkout_notes'        => true,
        'cookie_notice'         => true,
        'hold_for_review'       => false,
        'payment_link_days'     => 7,
        'partial_payments'      => false,
        'download_days'         => 30,
        'download_limit'        => 5,
        'downloads_need_account' => false,
        'return_days'           => 30,
        'product_reviews'       => self::REVIEWS_OFF,
    ];

    /** Phase I5: whether an order's e-mail of $kind goes to its customer - always, unless it is optional and the business stopped it. */
    public function sendsEmail(string $kind): bool
    {
        return ! in_array($kind, EcommerceOrderEmail::OPTIONAL, true) || ! (($this->customer_emails ?? [])[$kind]['off'] ?? false);
    }

    /** Phase I5: the business's own words for an order's e-mail of $kind - none unless it wrote some. */
    public function emailWords(string $kind): ?string
    {
        return ($this->customer_emails ?? [])[$kind]['words'] ?? null;
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }
}
