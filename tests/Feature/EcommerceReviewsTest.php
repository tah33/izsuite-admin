<?php

namespace Tests\Feature;

use App\Models\Shared\ActivityLog;
use App\Models\User\EcommerceReview;
use App\Support\FeatureCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\ChecksOutAStore;
use Tests\Concerns\HoldsFeaturesBack;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\RunsAStorefront;
use Tests\Concerns\SignsInStoreCustomers;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\Concerns\WritesReviews;
use Tests\TestCase;

/**
 * Product reviews on a storefront (Doc 19 section 19.34 - Phase I4a): off to
 * start; on, a customer signed in to their verified account rates a product
 * and says what they think of it, once each - waiting for moderation, or
 * published at once unless a link or a held word holds it back - and the
 * product's published reviews are listed newest first, ten a page, each with
 * its writer's first name and initial and its Verified Purchase, read as it
 * is shown.
 */
class EcommerceReviewsTest extends TestCase
{
    use ChecksOutAStore;
    use HoldsFeaturesBack;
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
    }

    public function test_reviews_are_off_to_start_then_a_verified_customers_review_waits_for_moderation_once_each(): void
    {
        $karim = $this->verifiedCustomer();

        // Off to start: none to see or write.
        $this->productPage($karim)->assertJsonPath('data.reviews', null);
        $this->published()->assertNotFound()->assertJsonPath('message', 'This store takes no reviews.');
        $this->review($karim)->assertNotFound();

        $settings = ['guest_checkout' => true, 'verify_customer_email' => true, 'price_display' => 'with_tax', 'order_prefix' => 'EC-'];
        Sanctum::actingAs($this->user);
        $this->putJson(self::SETTINGS, [...$settings, 'product_reviews' => 'always'])->assertUnprocessable()->assertJsonValidationErrors(['product_reviews' => 'Choose whether reviews are off, moderated or published at once.']);
        $this->putJson(self::SETTINGS, [...$settings, 'review_held_words' => str_repeat('a', 1001)])->assertJsonValidationErrors(['review_held_words' => 'Keep the words to 1000 characters.']);
        $this->reviewsAre('moderated')->assertJsonPath('data.product_reviews', 'moderated')->assertJsonPath('data.review_held_words', null);
        $this->productPage(null)->assertJsonPath('data.reviews', ['mine' => null, 'average' => null, 'count' => 0]);
        $this->productPage($karim)->assertJsonPath('data.reviews', ['mine' => null, 'average' => null, 'count' => 0]);

        // Signed in, with a rating and a few words.
        $this->review(null)->assertUnauthorized()->assertJsonPath('message', 'Sign in to your account.');
        $this->review($karim, 'ceramic-mug', ['rating' => null])->assertUnprocessable()->assertJsonValidationErrors(['rating' => 'Choose a rating from 1 to 5 stars.']);
        $this->review($karim, 'ceramic-mug', ['rating' => 6])->assertJsonValidationErrors(['rating' => 'Choose a rating from 1 to 5 stars.']);
        $this->review($karim, 'ceramic-mug', ['body' => 'Nice mug'])->assertJsonValidationErrors(['body' => 'Tell us a little more: 10 characters at least.']);
        $this->review($karim, 'ceramic-mug', ['body' => str_repeat('a', 2001)])->assertJsonValidationErrors(['body' => 'Keep your review to 2000 characters.']);
        $this->review($karim, 'ceramic-mug', ['title' => str_repeat('a', 101)])->assertJsonValidationErrors(['title' => 'Keep the title to 100 characters.']);
        $this->review($karim, 'no-such-mug')->assertNotFound();
        $this->assertDatabaseCount('ecommerce_reviews', 0);

        $this->review($karim)->assertCreated()->assertExactJson([
            'message' => 'Thank you: your review will show here once the store has looked at it.',
            'data'    => ['rating' => 4, 'title' => 'Lovely mug', 'body' => 'Holds a big cup of tea and keeps it warm.', 'status' => 'pending', 'rejection' => null],
        ]);
        $this->assertDatabaseHas('ecommerce_reviews', [
            'workspace_id' => $this->business->id, 'storefront_id' => $this->store->id, 'customer_name' => 'Karim Rahman', 'customer_email' => 'karim@example.test',
            'rating' => 4, 'status' => 'pending', 'held_for' => null, 'moderated_at' => null,
        ]);
        $log = ActivityLog::query()->where('description', 'Karim Rahman reviewed Ceramic Mug on Rahman Shop: 4 of 5')->sole();
        $this->assertNull($log->user_id);
        $this->assertTrue($log->properties['customer']);

        // Once each - another product is its own. (A minute later: ten a minute are taken from one address.)
        $this->travel(1)->minutes();
        $this->review($karim, 'ceramic-mug', ['rating' => 1])->assertUnprocessable()->assertJsonValidationErrors(['review' => 'You have reviewed this product already.']);
        $this->review($karim, 'tea-towel', ['title' => '', 'body' => 'Dries the dishes in no time.'])->assertCreated()->assertJsonPath('data.title', null);
        $this->assertDatabaseCount('ecommerce_reviews', 2);

        // Waiting, it shows to its writer alone.
        $this->productPage($karim)->assertJsonPath('data.reviews.mine.status', 'pending')->assertJsonPath('data.reviews.mine.rating', 4);
        $this->productPage(null)->assertJsonPath('data.reviews', ['mine' => null, 'average' => null, 'count' => 0]);
        $this->published()->assertOk()->assertJsonPath('data', [])->assertJsonPath('pagination.total', 0);

        // An account whose e-mail is not verified yet writes none.
        $this->reviewsAre('moderated', null, ['verify_customer_email' => false]);
        $nadia = $this->signUpCustomer('nadia@example.test', 'Nadia Islam')->json('data.token');
        $this->assertNotNull($nadia);
        $this->review($nadia)->assertUnprocessable()->assertJsonValidationErrors(['review' => 'Verify your e-mail address to write a review.']);
    }

    public function test_held_back_by_izsuite_the_store_shows_and_takes_none_and_they_are_all_back_with_it(): void
    {
        $this->reviewsAre('immediate');
        $karim = $this->verifiedCustomer();
        $this->review($karim)->assertCreated();
        $this->getJson(self::STORE)->assertOk()->assertJsonPath('data.reviews', true);

        $this->holdBack(FeatureCatalog::REVIEWS);
        $this->getJson(self::STORE)->assertOk()->assertJsonPath('data.reviews', false);
        $this->productPage($karim)->assertOk()->assertJsonPath('data.reviews', null);
        $this->published()->assertNotFound()->assertJsonPath('message', 'This store takes no reviews.');
        $this->review($karim, 'tea-towel')->assertNotFound();
        Sanctum::actingAs($this->user);
        $this->getJson('/api/v1/ecommerce/reviews')->assertForbidden()->assertJsonPath('message', FeatureCatalog::CLOSED);
        // The business's own choice stays as it set it.
        $this->getJson(self::SETTINGS)->assertOk()->assertJsonPath('data.product_reviews', 'immediate');

        $this->giveBack(FeatureCatalog::REVIEWS);
        $this->getJson('/api/v1/ecommerce/reviews')->assertOk()->assertJsonCount(1, 'data');
        $this->published()->assertOk()->assertJsonPath('pagination.total', 1);
    }

    public function test_published_at_once_unless_a_link_or_a_held_word_holds_it_and_listed_with_verified_purchase(): void
    {
        $this->reviewsAre('immediate', ' Rubbish,  SCAM ,rubbish,, ')->assertJsonPath('data.review_held_words', 'rubbish, scam');
        $karim = $this->verifiedCustomer();
        $nadia = $this->verifiedCustomer('nadia@example.test', 'Nadia Islam');
        $rafi  = $this->verifiedCustomer('rafi@example.test', 'Rafi Ahmed Chowdhury');
        $order = $this->boughtMug($karim);

        $this->review($karim)->assertCreated()->assertJsonPath('message', 'Thank you: your review is published.')->assertJsonPath('data.status', 'published');

        // A link in its words or title, or a held word whole whatever its capitals, holds it back.
        $this->review($nadia, 'ceramic-mug', ['body' => 'Cheaper at https://example.test/mugs, have a look.'])->assertCreated()
            ->assertJsonPath('message', 'Thank you: your review will show here once the store has looked at it.')->assertJsonPath('data.status', 'pending');
        $this->review($nadia, 'tea-towel', ['title' => 'What a Scam', 'body' => 'It tore the first time I used it.'])->assertJsonPath('data.status', 'pending');
        $this->review($rafi, 'tea-towel', ['title' => 'See www.example.test', 'body' => 'It is a fine towel, really.'])->assertJsonPath('data.status', 'pending');
        $this->travel(2)->minutes();
        $this->review($rafi, 'ceramic-mug', ['rating' => 5, 'title' => null, 'body' => 'Great for scampi nights and rubbishy weather.'])->assertJsonPath('data.status', 'published');

        $this->assertSame(
            [['Nadia Islam', 'Ceramic Mug', 'link'], ['Nadia Islam', 'Tea Towel', 'words'], ['Rafi Ahmed Chowdhury', 'Tea Towel', 'link']],
            EcommerceReview::query()->where('status', 'pending')->with('product:id,title')->orderBy('id')->get()->map(fn (EcommerceReview $review) => [$review->customer_name, $review->product->title, $review->held_for])->all(),
        );

        // Listed newest first, by first name and initial, Karim's bought and confirmed - each on its day where the business is.
        $karimsId = EcommerceReview::query()->where('customer_name', 'Karim Rahman')->value('id');
        $rafisId  = EcommerceReview::query()->where('customer_name', 'Rafi Ahmed Chowdhury')->where('status', 'published')->value('id');
        $this->published()->assertOk()->assertJsonPath('data', [
            ['id' => $rafisId, 'rating' => 5, 'title' => null, 'body' => 'Great for scampi nights and rubbishy weather.', 'name' => 'Rafi C.', 'verified' => false, 'on' => '2026-12-01', 'own' => false, 'reported' => false],
            ['id' => $karimsId, 'rating' => 4, 'title' => 'Lovely mug', 'body' => 'Holds a big cup of tea and keeps it warm.', 'name' => 'Karim R.', 'verified' => true, 'on' => '2026-12-01', 'own' => false, 'reported' => false],
        ])->assertJsonPath('pagination.total', 2);
        $this->published('tea-towel')->assertJsonPath('data', []);
        $this->productPage($karim)->assertJsonPath('data.reviews.mine.status', 'published');

        // A business in Dhaka - one with no regional settings of its own keeps izSuite's display timezone, set for each request
        // (SetUserTimezone) - where it is half past two on 2 December.
        config(['app.default_display_timezone' => 'Asia/Dhaka']);
        $this->travelTo('2026-12-01 20:30:00');
        $this->published()->assertJsonPath('data.0.on', '2026-12-01');
        $this->review($karim, 'tea-towel', ['body' => 'Late at night, and a fine towel.'])->assertCreated();
        $this->published('tea-towel')->assertJsonPath('data.0.on', '2026-12-02');

        // Read as it is shown: the order cancelled, it is no longer a verified purchase.
        Sanctum::actingAs($this->user);
        $this->postJson("/api/v1/ecommerce/orders/{$order->id}/cancel", ['reason' => 'The customer asked us to.'])->assertOk();
        $this->published()->assertJsonPath('data.1.verified', false);

        // Ten a page.
        foreach (range(1, 9) as $n) {
            $review = new EcommerceReview(['storefront_id' => $this->store->id, 'catalog_product_id' => $this->items['Ceramic Mug']->catalogProduct->id, 'customer_name' => "Guest {$n}", 'customer_email' => "guest{$n}@example.test", 'rating' => 3, 'body' => 'Kept for the list.', 'status' => 'published']);
            $review->workspace_id = $this->business->id;
            $review->save();
        }
        $this->published()->assertJsonCount(10, 'data')->assertJsonPath('pagination.total', 11)->assertJsonPath('pagination.last_page', 2);
        $this->published('ceramic-mug', '?page=2')->assertJsonCount(1, 'data');
    }
}
