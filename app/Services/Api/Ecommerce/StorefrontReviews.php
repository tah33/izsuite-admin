<?php

namespace App\Services\Api\Ecommerce;

use App\Models\User\CatalogProduct;
use App\Models\User\EcommerceReview;
use App\Models\User\EcommerceReviewReport;
use App\Models\User\EcommerceSetting;
use App\Models\User\Storefront;
use App\Models\User\StorefrontCustomer;
use App\Models\User\User;
use App\Repositories\User\EcommerceReviewRepository;
use App\Repositories\User\EcommerceSettingRepository;
use App\Repositories\User\StorefrontCatalogRepository;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\BusinessCalendar;
use App\Support\ReviewHeldWords;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Product reviews on a storefront (Doc 19 section 19.34 - Phase I4a), while
 * Settings → eCommerce takes them - else there are none to see or write:
 *
 * - a product's published reviews, the newest first, a page at a time, on
 *   every storefront that shows it;
 * - one written by a customer signed in to their account, its e-mail
 *   verified - one each: its rating (1 to 5), an optional title and their
 *   words, kept by the account's name and e-mail. It waits for moderation
 *   while Settings says so; published at once otherwise, unless it holds a
 *   link or one of the business's held words, which hold it back (held_for)
 *   - noted either way, for the business to see. In the Activity Log, put
 *   down to the customer;
 * - from Phase I4b, reported ones shown still, and a review reported by a
 *   signed-in customer, once each.
 */
class StorefrontReviews
{
    /** How many reviews a page of a product's shows. */
    private const PER_PAGE = 10;

    public function __construct(
        protected StorefrontCatalogService $stores,
        protected StorefrontCatalogRepository $catalog,
        protected EcommerceReviewRepository $reviews,
        protected EcommerceSettingRepository $settings,
        protected BusinessCalendar $calendar,
        protected StoreVisitor $visitor,
    ) {}

    /**
     * The reviews the product at $slug shows, a page at a time - to its team
     * previewing the store too (Phase C4a) - with the business's timezone,
     * where each was written on its day, and (Phase I4b) the customer signed
     * in, if any: which of them they wrote or reported.
     *
     * @return array{reviews: LengthAwarePaginator, timezone: string, customer: ?StorefrontCustomer}
     */
    public function published(string $code, string $slug, ?User $previewer = null): array
    {
        ['storefront' => $storefront, 'product' => $product] = $this->reviewed($code, $slug, $previewer);
        $customer = $this->visitor->customer();

        return ['reviews' => $this->reviews->publishedOf($product, self::PER_PAGE, $customer), 'timezone' => $this->calendar->timezone($storefront->workspace), 'customer' => $customer];
    }

    /**
     * Phase I4b: a review the product at $slug shows ($id), reported by
     * $customer - signed in to their verified account, not its writer, once -
     * with why and their comments ($data as ReportStoreReviewRequest takes
     * it). A published one becomes Reported, still shown until the business
     * answers it; one reported already stays so. In the Activity Log, put down
     * to the customer.
     *
     * @return array{review: EcommerceReview, timezone: string, customer: StorefrontCustomer}
     */
    public function report(string $code, string $slug, int $id, StorefrontCustomer $customer, array $data): array
    {
        ['storefront' => $storefront, 'product' => $product] = $this->reviewed($code, $slug);

        if (! $customer->isVerified()) {
            throw ValidationException::withMessages(['report' => 'Verify your e-mail address to report a review.']);
        }

        $review = DB::transaction(function () use ($product, $id, $customer, $data) {
            $review = $this->reviews->shownToReport($product, $id) ?? abort(404, 'There is no such review of this product.');

            if ($review->storefront_customer_id === $customer->id) {
                throw ValidationException::withMessages(['report' => 'This is your own review.']);
            }

            $this->reviews->report($review, $customer, ['reason' => $data['reason'], 'comments' => trim((string) ($data['comments'] ?? '')) ?: null])
                ?? throw ValidationException::withMessages(['report' => 'You have reported this review already.']);

            if ($review->status === EcommerceReview::PUBLISHED) {
                $this->reviews->update($review, ['status' => EcommerceReview::REPORTED]);
            }

            return $review;
        });

        ActivityLogService::recordCustomer($storefront->workspace, 'updated', "{$customer->name} reported the review by {$review->customer_name} of {$product->title}: ".EcommerceReviewReport::REASON_WORDS[$data['reason']], $review);

        return ['review' => $this->reviews->oneShown($product, $id, $customer), 'timezone' => $this->calendar->timezone($storefront->workspace), 'customer' => $customer];
    }

    /** $customer's review of the product at $slug - $data as SubmitStoreReviewRequest takes it. */
    public function write(string $code, string $slug, StorefrontCustomer $customer, array $data): EcommerceReview
    {
        ['storefront' => $storefront, 'product' => $product, 'settings' => $settings] = $this->reviewed($code, $slug);

        if (! $customer->isVerified()) {
            throw ValidationException::withMessages(['review' => 'Verify your e-mail address to write a review.']);
        }

        $title = trim((string) ($data['title'] ?? '')) ?: null;
        $body  = trim($data['body']);
        $held  = $this->heldFor("{$title}\n{$body}", $settings);

        $review = $this->reviews->create($storefront, $product, [
            'storefront_customer_id' => $customer->id,
            'customer_name'          => $customer->name,
            'customer_email'         => $customer->email,
            'rating'                 => (int) $data['rating'],
            'title'                  => $title,
            'body'                   => $body,
            'status'                 => $settings->product_reviews === EcommerceSetting::REVIEWS_IMMEDIATE && $held === null ? EcommerceReview::PUBLISHED : EcommerceReview::PENDING,
            'held_for'               => $held,
        ]) ?? throw ValidationException::withMessages(['review' => 'You have reviewed this product already.']);

        ActivityLogService::recordCustomer($storefront->workspace, 'created', "{$customer->name} reviewed {$product->title} on {$storefront->name}: {$review->rating} of 5", $review);

        return $review;
    }

    /**
     * The open store at $code - else not found - its product at $slug as its
     * visitor may reach it, and its settings: while they take reviews.
     *
     * @return array{storefront: Storefront, product: CatalogProduct, settings: EcommerceSetting}
     */
    private function reviewed(string $code, string $slug, ?User $previewer = null): array
    {
        ['storefront' => $storefront, 'today' => $today] = $this->stores->openStore($code, $previewer);
        $settings = $this->settings->forWorkspace($storefront->workspace);

        if ($settings->product_reviews === EcommerceSetting::REVIEWS_OFF) {
            abort(404, 'This store takes no reviews.');
        }

        return [
            'storefront' => $storefront,
            'product'    => $this->catalog->product($storefront, $slug, $today) ?? abort(404, 'There is no such product in this store.'),
            'settings'   => $settings,
        ];
    }

    /** What in $text the business looks at before it is published: a link, else one of its held words - or nothing. */
    private function heldFor(string $text, EcommerceSetting $settings): ?string
    {
        return match (true) {
            ReviewHeldWords::hasLink($text)                              => EcommerceReview::HELD_FOR_LINK,
            ReviewHeldWords::found($text, $settings->review_held_words) => EcommerceReview::HELD_FOR_WORDS,
            default                                                      => null,
        };
    }
}
