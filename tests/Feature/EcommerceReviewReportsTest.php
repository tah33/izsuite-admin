<?php

namespace Tests\Feature;

use App\Models\Shared\ActivityLog;
use App\Models\User\EcommerceReview;
use App\Models\User\EcommerceReviewReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\ChecksOutAStore;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\RunsAStorefront;
use Tests\Concerns\SignsInStoreCustomers;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\Concerns\WritesReviews;
use Tests\TestCase;

/**
 * Reports on product reviews (Doc 19 section 19.34 - Phase I4b): a customer
 * signed in to their verified account reports a review shown on a product's
 * page - not their own, once - with why; it is Reported, still shown, until
 * the business answers it on the Reviews page: kept (Published again),
 * rejected or archived, which answers its open reports.
 */
class EcommerceReviewReportsTest extends TestCase
{
    use ChecksOutAStore;
    use OffersSalesLite;
    use RefreshDatabase;
    use RunsAStorefront;
    use SignsInStoreCustomers;
    use SignsIntoBusinesses;
    use WritesReviews;

    private string $karim;

    private int $karimsMug;

    protected function setUp(): void
    {
        parent::setUp();

        $this->openReviewsStore();
        $this->reviewsAre('immediate');
        $this->karim = $this->verifiedCustomer();
        $this->review($this->karim)->assertCreated();
        $this->karimsMug = EcommerceReview::query()->sole()->id;
    }

    private function report(?string $token, ?int $id = null, array $fields = [], string $slug = 'ceramic-mug')
    {
        return $this->asCustomer($token)->postJson(self::STORE."/products/{$slug}/reviews/".($id ?? $this->karimsMug).'/report', ['reason' => 'spam', 'comments' => 'It is an advert.', ...$fields]);
    }

    public function test_a_signed_in_customer_reports_a_review_once_and_it_stays_shown_reported(): void
    {
        $nadia = $this->verifiedCustomer('nadia@example.test', 'Nadia Islam');
        $rafi  = $this->verifiedCustomer('rafi@example.test', 'Rafi Ahmed');

        // Signed in to a verified account, with why, on a review the product shows - not one's own.
        $this->report(null)->assertUnauthorized();
        $this->report($nadia, null, ['reason' => null])->assertUnprocessable()->assertJsonValidationErrors(['reason' => 'Tell us what is wrong with it.']);
        $this->report($nadia, null, ['reason' => 'other', 'comments' => ''])->assertJsonValidationErrors(['comments' => 'Tell us more in your comments.']);
        $this->report($nadia, null, ['comments' => str_repeat('a', 501)])->assertJsonValidationErrors(['comments' => 'Keep your comments to 500 characters.']);
        $this->report($nadia, null, [], 'tea-towel')->assertNotFound();
        $this->report($this->karim)->assertUnprocessable()->assertJsonValidationErrors(['report' => 'This is your own review.']);
        $this->travel(1)->minutes();
        $this->review($nadia, 'tea-towel', ['body' => 'Waiting for the store to look.'])->assertCreated();
        EcommerceReview::query()->where('customer_name', 'Nadia Islam')->update(['status' => 'pending']);
        $this->report($rafi, EcommerceReview::query()->where('customer_name', 'Nadia Islam')->value('id'), [], 'tea-towel')->assertNotFound();
        $this->assertDatabaseCount('ecommerce_review_reports', 0);

        $this->report($nadia)->assertOk()->assertExactJson([
            'message' => 'Thank you for telling us: the store will look at this review.',
            'data'    => [
                'id' => $this->karimsMug, 'rating' => 4, 'title' => 'Lovely mug', 'body' => 'Holds a big cup of tea and keeps it warm.', 'name' => 'Karim R.',
                'verified' => false, 'on' => '2026-12-01', 'own' => false, 'reported' => true,
            ],
        ]);
        $this->assertSame('reported', EcommerceReview::query()->find($this->karimsMug)->status);
        $this->assertTrue(ActivityLog::query()->where('description', 'Nadia Islam reported the review by Karim Rahman of Ceramic Mug: Spam or advertising')->whereNull('user_id')->exists());
        $this->report($nadia)->assertUnprocessable()->assertJsonValidationErrors(['report' => 'You have reported this review already.']);
        $this->report($rafi, null, ['reason' => 'other', 'comments' => 'Rude to other customers.'])->assertOk()->assertJsonPath('data.reported', true);
        $this->assertSame(2, EcommerceReviewReport::query()->whereNull('answered_at')->count());

        // Still shown, and counted: each customer sees what they wrote or reported; its writer is told it is published.
        $this->published()->assertJsonPath('data.0.id', $this->karimsMug)->assertJsonPath('data.0.own', false)->assertJsonPath('data.0.reported', false);
        $this->asCustomer($nadia)->getJson(self::STORE.'/products/ceramic-mug/reviews')->assertJsonPath('data.0.reported', true);
        $this->asCustomer($this->karim)->getJson(self::STORE.'/products/ceramic-mug/reviews')->assertJsonPath('data.0.own', true)->assertJsonPath('data.0.reported', false);
        $this->productPage($this->karim)->assertJsonPath('data.reviews.mine.status', 'published')->assertJsonPath('data.reviews.count', 1);

        // An account not verified reports none.
        $this->reviewsAre('immediate', null, ['verify_customer_email' => false]);
        $sumon = $this->signUpCustomer('sumon@example.test', 'Sumon Das')->json('data.token');
        $this->report($sumon)->assertUnprocessable()->assertJsonValidationErrors(['report' => 'Verify your e-mail address to report a review.']);
    }

    public function test_the_business_answers_a_reported_review_keeping_rejecting_or_archiving_it(): void
    {
        $nadia = $this->verifiedCustomer('nadia@example.test', 'Nadia Islam');
        $rafi  = $this->verifiedCustomer('rafi@example.test', 'Rafi Ahmed');
        $this->report($nadia)->assertOk();
        $this->travel(1)->minutes();
        $this->report($rafi, null, ['reason' => 'other', 'comments' => 'Rude to other customers.'])->assertOk();
        Sanctum::actingAs($this->user);

        $this->getJson(self::REVIEWS.'?status=reported')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.status', 'reported')->assertJsonPath('data.0.reports', 2);
        $this->getJson(self::REVIEWS."/{$this->karimsMug}")->assertJsonPath('data.reports', [
            ['reason' => 'other', 'comments' => 'Rude to other customers.', 'by' => 'Rafi Ahmed', 'at' => '2026-12-01T10:01:00+00:00'],
            ['reason' => 'spam', 'comments' => 'It is an advert.', 'by' => 'Nadia Islam', 'at' => '2026-12-01T10:00:00+00:00'],
        ]);

        // A reported review is answered: kept, rejected or archived - never published as if waiting.
        $this->postJson(self::REVIEWS."/{$this->karimsMug}/publish")->assertUnprocessable()->assertJsonValidationErrors(['status' => 'This review is reported: keep it, reject it or archive it.']);
        $this->postJson(self::REVIEWS."/{$this->karimsMug}/keep")->assertOk()
            ->assertJsonPath('message', "Review kept: it stays on the product's page, and its reports are answered.")
            ->assertJsonPath('data.status', 'published')
            ->assertJsonPath('data.reports', []);
        $this->assertSame(0, EcommerceReviewReport::query()->whereNull('answered_at')->count());
        $this->assertSame([$this->user->id], EcommerceReviewReport::query()->pluck('answered_by')->unique()->values()->all());
        $this->assertTrue(ActivityLog::query()->where('description', 'Kept the review by Karim Rahman of Ceramic Mug, answering its reports')->exists());
        $this->postJson(self::REVIEWS."/{$this->karimsMug}/keep")->assertUnprocessable()->assertJsonValidationErrors(['status' => 'Only a reported review is kept: this one is published.']);
        $this->getJson(self::REVIEWS)->assertJsonPath('data.0.reports', 0);

        // Those who reported it do not again; another customer does, and archiving answers theirs.
        $this->report($nadia)->assertUnprocessable()->assertJsonValidationErrors(['report' => 'You have reported this review already.']);
        $this->travel(1)->minutes();
        $this->report($this->verifiedCustomer('sumon@example.test', 'Sumon Das'), null, ['reason' => 'offensive', 'comments' => ''])->assertOk();
        Sanctum::actingAs($this->user);
        $this->getJson(self::REVIEWS."/{$this->karimsMug}")->assertJsonPath('data.status', 'reported')->assertJsonCount(1, 'data.reports');
        $this->postJson(self::REVIEWS."/{$this->karimsMug}/archive")->assertOk()->assertJsonPath('data.status', 'archived')->assertJsonPath('data.reports', []);
        $this->assertTrue(ActivityLog::query()->where('description', 'Archived the review by Karim Rahman of Ceramic Mug, answering its reports')->exists());
        $this->published()->assertJsonPath('pagination.total', 0);

        // Answering is moderating: a member without Moderate Reviews may not.
        Sanctum::actingAs($this->member(['ecommerce.store.view', 'ecommerce.orders.view']));
        $this->postJson(self::REVIEWS."/{$this->karimsMug}/keep")->assertForbidden();
    }
}
