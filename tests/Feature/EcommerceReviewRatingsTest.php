<?php

namespace Tests\Feature;

use App\Models\User\EcommerceReview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ChecksOutAStore;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\RunsAStorefront;
use Tests\Concerns\SignsInStoreCustomers;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\Concerns\WritesReviews;
use Tests\TestCase;

/**
 * A product's rating (Doc 19 sections 19.34 and 19.11 - Phase I4b): the
 * average and count of the reviews it shows - published, and reported ones
 * still - on its page, on its card in the store's lists and its home, and the
 * shop narrowed to those rated so many stars or more; none of it while the
 * store takes no reviews.
 */
class EcommerceReviewRatingsTest extends TestCase
{
    use ChecksOutAStore;
    use OffersSalesLite;
    use RefreshDatabase;
    use RunsAStorefront;
    use SignsInStoreCustomers;
    use SignsIntoBusinesses;
    use WritesReviews;

    protected function setUp(): void
    {
        parent::setUp();

        $this->openReviewsStore();
        $this->items['Tea Pot'] = $this->business->items()->create(['type' => 'physical', 'unit' => 'Piece', 'usage' => 'sales', 'name' => 'Tea Pot', 'sale_price' => '20.00']);
        $this->listed('Tea Pot');

        // The mug: five, four and a reported two shown - three - besides one waiting, one rejected and one archived; the towel a three.
        foreach (['Ceramic Mug' => [5 => 'published', 4 => 'published', 2 => 'reported', 1 => 'pending', 3 => 'rejected'], 'Tea Towel' => [3 => 'published']] as $name => $reviews) {
            foreach ($reviews as $rating => $status) {
                $this->rated($name, $rating, $status);
            }
        }
        $this->rated('Ceramic Mug', 1, 'archived');
    }

    private function rated(string $name, int $rating, string $status): void
    {
        $review = new EcommerceReview([
            'storefront_id' => $this->store->id, 'catalog_product_id' => $this->items[$name]->catalogProduct->id, 'customer_name' => "Guest {$rating}",
            'customer_email' => "guest{$rating}@example.test", 'rating' => $rating, 'body' => 'Kept for the rating.', 'status' => $status,
        ]);
        $review->workspace_id = $this->business->id;
        $review->save();
    }

    /** The store's cards by title: each one's rating. */
    private function ratings(string $query = ''): array
    {
        return collect($this->getJson(self::STORE.'/products'.$query)->assertOk()->json('data'))->pluck('rating', 'title')->all();
    }

    public function test_a_products_rating_shows_on_its_page_its_cards_and_the_home_while_reviews_are_on(): void
    {
        // Off to start: no rating anywhere, and a rating asked for is let go.
        $this->asCustomer(null)->getJson(self::STORE)->assertJsonPath('data.reviews', false);
        $this->productPage(null)->assertJsonPath('data.reviews', null);
        $this->assertSame(['Tea Pot' => null, 'Tea Towel' => null, 'Ceramic Mug' => null], $this->ratings());
        $this->assertSame(['Tea Pot', 'Tea Towel', 'Ceramic Mug'], $this->shown('?rating=4'));

        $this->reviewsAre('immediate');
        $this->asCustomer(null)->getJson(self::STORE)->assertJsonPath('data.reviews', true);
        $this->productPage(null)->assertJsonPath('data.reviews', ['mine' => null, 'average' => '3.7', 'count' => 3]);
        $this->productPage(null, 'tea-pot')->assertJsonPath('data.reviews', ['mine' => null, 'average' => null, 'count' => 0]);
        $this->assertSame(['Tea Pot' => null, 'Tea Towel' => ['average' => '3.0', 'count' => 1], 'Ceramic Mug' => ['average' => '3.7', 'count' => 3]], $this->ratings());

        // The home's newest products, likewise.
        $home = collect($this->asCustomer(null)->getJson(self::STORE.'/home')->assertOk()->json('data.sections'))->firstWhere('type', 'products');
        $this->assertSame(['average' => '3.7', 'count' => 3], collect($home['products'])->firstWhere('title', 'Ceramic Mug')['rating']);

        // Rated so many stars or more: one never rated is left out.
        $this->assertSame([], $this->shown('?rating=4'));
        $this->assertSame(['Tea Towel', 'Ceramic Mug'], $this->shown('?rating=3'));
        $this->assertSame(['Tea Towel', 'Ceramic Mug'], $this->shown('?rating=1&search=a'));
        $this->getJson(self::STORE.'/products?rating=6')->assertUnprocessable()->assertJsonValidationErrors('rating');

        // The reported one answered by archiving it: the mug's rating is its two published.
        EcommerceReview::query()->where('status', 'reported')->update(['status' => 'archived']);
        $this->productPage(null)->assertJsonPath('data.reviews.average', '4.5')->assertJsonPath('data.reviews.count', 2);
        $this->assertSame(['Ceramic Mug'], $this->shown('?rating=4'));
    }
}
