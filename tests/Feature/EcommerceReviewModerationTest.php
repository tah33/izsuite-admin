<?php

namespace Tests\Feature;

use App\Models\Shared\ActivityLog;
use App\Models\User\EcommerceReview;
use App\Models\User\Location;
use App\Support\Permissions;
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
 * The business's product reviews (Doc 19 section 19.34 - Phase I4a): the
 * Reviews page under Moderate Reviews, at the member's locations, newest
 * first - searched and narrowed - and one review whole; each published,
 * rejected with why (kept, and shown to its writer alone) or, once
 * published, archived - never its words changed - and logged.
 */
class EcommerceReviewModerationTest extends TestCase
{
    use ChecksOutAStore;
    use OffersSalesLite;
    use RefreshDatabase;
    use RunsAStorefront;
    use SignsInStoreCustomers;
    use SignsIntoBusinesses;
    use WritesReviews;

    private string $karim;

    private string $nadia;

    /** The reviews' ids as they were written: Karim's mug, Nadia's mug, Karim's towel. */
    private array $written = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->openReviewsStore();
        $this->reviewsAre('moderated', 'scam');
        $this->karim = $this->verifiedCustomer();
        $this->nadia = $this->verifiedCustomer('nadia@example.test', 'Nadia Islam');
        $this->boughtMug($this->karim);

        $this->review($this->karim)->assertCreated();
        $this->travel(1)->minutes();
        $this->review($this->nadia, 'ceramic-mug', ['rating' => 2, 'title' => 'Chipped', 'body' => 'Mine came chipped: see www.example.test/photo of it.'])->assertCreated();
        $this->travel(1)->minutes();
        $this->review($this->karim, 'tea-towel', ['rating' => 5, 'title' => null, 'body' => 'Soaks up everything and dries fast.'])->assertCreated();

        $this->written = EcommerceReview::query()->orderBy('id')->pluck('id')->all();
        Sanctum::actingAs($this->user);
    }

    public function test_the_reviews_page_lists_finds_and_shows_reviews_whole(): void
    {
        [$karimsMug, $nadiasMug, $karimsTowel] = $this->written;

        $this->getJson(self::REVIEWS)->assertOk()
            ->assertJsonPath('pagination.total', 3)
            ->assertJsonPath('data.0', [
                'id' => $karimsTowel, 'product' => 'Tea Towel', 'rating' => 5, 'title' => null, 'excerpt' => 'Soaks up everything and dries fast.',
                'customer' => ['name' => 'Karim Rahman', 'email' => 'karim@example.test'], 'verified' => false, 'storefront' => 'Rahman Shop', 'held_for' => null,
                'status' => 'pending', 'reports' => 0, 'at' => '2026-12-01T10:02:00+00:00',
            ])
            ->assertJsonPath('data.1.held_for', 'link')
            ->assertJsonPath('data.2.verified', true);

        $ids = fn (string $query) => collect($this->getJson(self::REVIEWS.$query)->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$nadiasMug], $ids('?search=NADIA'));
        $this->assertSame([$karimsTowel], $ids('?search=towel'));
        $this->assertSame([$karimsMug], $ids('?search=keeps it warm'));
        $this->assertSame([$nadiasMug, $karimsMug], $ids('?search=ceramic'));
        $this->assertSame([$nadiasMug], $ids('?rating=2'));
        $this->assertSame([], $ids('?status=published'));
        $this->assertSame([$karimsTowel, $nadiasMug, $karimsMug], $ids('?status=pending&storefront_id='.$this->store->id));
        $this->assertSame([], $ids('?status=reported'));
        $this->getJson(self::REVIEWS.'?status=hidden')->assertUnprocessable();

        $this->getJson(self::REVIEWS."/{$nadiasMug}")->assertOk()->assertExactJson(['data' => [
            'id'         => $nadiasMug,
            'product'    => ['title' => 'Ceramic Mug', 'item_id' => $this->items['Ceramic Mug']->id],
            'storefront' => 'Rahman Shop',
            'rating'     => 2,
            'title'      => 'Chipped',
            'body'       => 'Mine came chipped: see www.example.test/photo of it.',
            'customer'   => ['name' => 'Nadia Islam', 'email' => 'nadia@example.test'],
            'verified'   => false,
            'at'         => '2026-12-01T10:01:00+00:00',
            'status'     => 'pending',
            'held_for'   => 'link',
            'rejection'  => null,
            'moderated'  => null,
            'reports'    => [],
        ]]);
        $this->getJson(self::REVIEWS.'/9999')->assertNotFound();
    }

    public function test_a_review_is_published_rejected_with_why_or_archived_its_words_never_changed(): void
    {
        [$karimsMug, $nadiasMug] = $this->written;
        $me = trim("{$this->user->first_name} {$this->user->last_name}");

        // Archived only once published.
        $this->postJson(self::REVIEWS."/{$karimsMug}/archive")->assertUnprocessable()->assertJsonValidationErrors(['status' => 'Only a published review is archived: publish or reject this one.']);

        $this->postJson(self::REVIEWS."/{$karimsMug}/publish")->assertOk()
            ->assertJsonPath('message', "Review published: it shows on the product's page.")
            ->assertJsonPath('data.status', 'published')
            ->assertJsonPath('data.body', 'Holds a big cup of tea and keeps it warm.')
            ->assertJsonPath('data.moderated', ['at' => '2026-12-01T10:02:00+00:00', 'by' => $me]);
        $this->postJson(self::REVIEWS."/{$karimsMug}/publish")->assertUnprocessable()->assertJsonValidationErrors(['status' => 'This review is published already.']);
        $this->assertTrue(ActivityLog::query()->where('description', 'Published the review by Karim Rahman of Ceramic Mug')->where('user_id', $this->user->id)->exists());
        $this->published()->assertJsonPath('pagination.total', 1)->assertJsonPath('data.0.id', $karimsMug);

        // Rejected with why: kept, and shown to its writer alone.
        $this->postJson(self::REVIEWS."/{$nadiasMug}/reject", ['reason' => ''])->assertUnprocessable()->assertJsonValidationErrors(['reason' => 'Say why: it is kept with the review, and its writer is shown it.']);
        $this->postJson(self::REVIEWS."/{$nadiasMug}/reject", ['reason' => 'Links to other shops are not allowed.'])->assertOk()
            ->assertJsonPath('message', "Review rejected: its writer sees why on the product's page.")
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.rejection', 'Links to other shops are not allowed.');
        $this->assertTrue(ActivityLog::query()->where('description', 'Rejected the review by Nadia Islam of Ceramic Mug: Links to other shops are not allowed.')->exists());
        $this->productPage($this->nadia)->assertJsonPath('data.reviews.mine', [
            'rating' => 2, 'title' => 'Chipped', 'body' => 'Mine came chipped: see www.example.test/photo of it.', 'status' => 'rejected', 'rejection' => 'Links to other shops are not allowed.',
        ]);
        $this->productPage($this->karim)->assertJsonPath('data.reviews.mine.rejection', null);
        $this->published()->assertJsonPath('pagination.total', 1);

        // Archived: off the product's page and kept - then published again.
        $this->postJson(self::REVIEWS."/{$karimsMug}/archive")->assertOk()
            ->assertJsonPath('message', "Review archived: it no longer shows on the product's page.")
            ->assertJsonPath('data.status', 'archived');
        $this->postJson(self::REVIEWS."/{$karimsMug}/archive")->assertJsonValidationErrors(['status' => 'This review is archived already.']);
        $this->published()->assertJsonPath('pagination.total', 0);
        $this->productPage($this->karim)->assertJsonPath('data.reviews.mine.status', 'archived');
        $this->postJson(self::REVIEWS."/{$karimsMug}/publish")->assertOk();

        // A rejected one published after all: its reason no longer stands.
        $this->postJson(self::REVIEWS."/{$nadiasMug}/publish")->assertOk()->assertJsonPath('data.rejection', null);
        $this->assertNull(EcommerceReview::query()->find($nadiasMug)->rejection_reason);
        $this->published()->assertJsonPath('pagination.total', 2);

        // Its words stay the customer's: nothing changes them.
        $this->putJson(self::REVIEWS."/{$karimsMug}", ['body' => 'Changed by the business.'])->assertStatus(405);
        $this->assertSame('Holds a big cup of tea and keeps it warm.', EcommerceReview::query()->find($karimsMug)->body);
    }

    public function test_moderate_reviews_is_a_permission_of_its_own_at_the_storefronts_location(): void
    {
        [$karimsMug] = $this->written;

        // The Manager template has it, and it needs View eCommerce.
        $this->assertContains('ecommerce.reviews.moderate', Permissions::forTemplate('manager', ['ecommerce']));
        $this->assertSame(['ecommerce.store.view'], Permissions::requires('ecommerce.reviews.moderate'));

        Sanctum::actingAs($this->member(['ecommerce.store.view', 'ecommerce.orders.view']));
        $this->getJson(self::REVIEWS)->assertForbidden();
        $this->getJson(self::REVIEWS."/{$karimsMug}")->assertForbidden();
        $this->postJson(self::REVIEWS."/{$karimsMug}/publish")->assertForbidden();

        // Only those written on a storefront at the member's locations.
        $elsewhere = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'Chattogram', 'code' => 'CTG']);
        Sanctum::actingAs($this->member(['ecommerce.reviews.moderate'], [$elsewhere->id]));
        $this->getJson(self::REVIEWS)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::REVIEWS."/{$karimsMug}")->assertNotFound();
        $this->postJson(self::REVIEWS."/{$karimsMug}/publish")->assertNotFound();

        Sanctum::actingAs($this->member(['ecommerce.reviews.moderate'], [Location::query()->where('code', 'DHK')->value('id')]));
        $this->getJson(self::REVIEWS)->assertOk()->assertJsonCount(3, 'data');
        $this->postJson(self::REVIEWS."/{$karimsMug}/publish")->assertOk()->assertJsonPath('data.status', 'published');
    }
}
