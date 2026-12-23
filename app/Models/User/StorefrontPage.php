<?php

namespace App\Models\User;

use App\Models\Concerns\RecordsAuthors;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A page of a storefront (Doc 19 section 19.6 - Phase C5a): its contact or
 * about page, or one of its four policies - its title, its words in rich text
 * (with headings), whether it is published, whether the footer links to it,
 * and its SEO. Each kind is at a link of its own, the same in every store.
 * From Phase C5b, a page of the business's own too, at a link it chooses, in
 * its place in the footer.
 */
class StorefrontPage extends Model
{
    use RecordsAuthors;

    public const PUBLISHED = 'published';

    public const DRAFT = 'draft';

    public const STATUSES = [self::PUBLISHED, self::DRAFT];

    public const CONTACT = 'contact';

    /** Phase C5b: a page of the business's own. */
    public const OWN = 'page';

    /** The title each of the standard pages starts with. */
    public const TITLES = [
        'about'    => 'About Us',
        'contact'  => 'Contact Us',
        'shipping' => 'Shipping Policy',
        'returns'  => 'Return and Refund Policy',
        'privacy'  => 'Privacy Policy',
        'terms'    => 'Terms and Conditions',
    ];

    /** The pages every storefront may have, in the footer's order: the title each starts with, and its link. */
    public const STANDARD = [
        'about'    => [self::TITLES['about'], 'about'],
        'contact'  => [self::TITLES['contact'], 'contact'],
        'shipping' => [self::TITLES['shipping'], 'shipping-policy'],
        'returns'  => [self::TITLES['returns'], 'return-and-refund-policy'],
        'privacy'  => [self::TITLES['privacy'], 'privacy-policy'],
        'terms'    => [self::TITLES['terms'], 'terms-and-conditions'],
    ];

    protected $fillable = [
        'kind',
        'title',
        'slug',
        'body',
        'status',
        'in_footer',
        'seo_title',
        'seo_description',
        'position',
    ];

    protected $casts = [
        'storefront_id' => 'integer',
        'in_footer'     => 'boolean',
        'position'      => 'integer',
    ];

    public function storefront(): BelongsTo
    {
        return $this->belongsTo(Storefront::class);
    }

    /** Its title as its store says it (Doc 19 section 19.4): the one its kind starts with in the visitor's language, any other as the business wrote it. */
    public function spokenTitle(): string
    {
        return $this->title === (self::TITLES[$this->kind] ?? null) ? __(self::TITLES[$this->kind]) : $this->title;
    }
}
