<?php

namespace Tests\Concerns;

use App\Models\User\EcommerceOrder;
use App\Models\User\User;
use App\Models\User\WorkspaceMember;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/**
 * Product reviews' tests (Doc 19 section 19.34 - Phase I4a): Rahman Shop
 * selling the Ceramic Mug ($8) and the Tea Towel ($3) on 1 December 2026,
 * ready for checkout, e-mails faked; Settings → eCommerce's reviews as a test
 * asks; a review written by a customer's sign-in; an order of a mug placed
 * signed in and confirmed; and a member of the business with chosen
 * permissions at chosen locations. With ChecksOutAStore, RunsAStorefront,
 * SignsInStoreCustomers and SignsIntoBusinesses.
 */
trait WritesReviews
{
    protected const REVIEWS = '/api/v1/ecommerce/reviews';

    protected const SETTINGS = '/api/v1/business-settings/ecommerce';

    protected const TODAY = '2026-12-01';

    protected function openReviewsStore(): void
    {
        Mail::fake();
        $this->travelTo(self::TODAY.' 10:00:00');
        $this->openStorefront([
            'Ceramic Mug' => ['sale_price' => '8.00'],
            'Tea Towel'   => ['sale_price' => '3.00'],
        ]);
        $this->listed('Ceramic Mug');
        $this->listed('Tea Towel');
        $this->setUpCheckout();
    }

    /** Settings → eCommerce's reviews: off, moderated or immediate - the words that hold one back, and any $other settings. */
    protected function reviewsAre(string $reviews, ?string $words = null, array $other = []): TestResponse
    {
        Sanctum::actingAs($this->user);

        return $this->putJson(self::SETTINGS, [
            'guest_checkout' => true, 'verify_customer_email' => true, 'price_display' => 'with_tax', 'order_prefix' => 'EC-', 'product_reviews' => $reviews, 'review_held_words' => $words, ...$other,
        ])->assertOk();
    }

    /** A review of the product at $slug, written by $token's account - four stars and a few words, unless $fields say otherwise. */
    protected function review(?string $token, string $slug = 'ceramic-mug', array $fields = []): TestResponse
    {
        return $this->asCustomer($token)->postJson(self::STORE."/products/{$slug}/reviews", ['rating' => 4, 'title' => 'Lovely mug', 'body' => 'Holds a big cup of tea and keeps it warm.', ...$fields]);
    }

    /** The product's page at $slug, as $token's account - or a visitor - sees it. */
    protected function productPage(?string $token, string $slug = 'ceramic-mug'): TestResponse
    {
        return $this->asCustomer($token)->getJson(self::STORE."/products/{$slug}")->assertOk();
    }

    /** The published reviews of the product at $slug, as the store lists them. */
    protected function published(string $slug = 'ceramic-mug', string $query = ''): TestResponse
    {
        return $this->asCustomer(null)->getJson(self::STORE."/products/{$slug}/reviews{$query}");
    }

    /** A mug ordered by $token's account - its cart its own - paid on delivery, and confirmed by the business. */
    protected function boughtMug(string $token): EcommerceOrder
    {
        $cart = $this->asCustomer($token)->cartWith(['ceramic-mug' => 1]);
        $this->withHeaders(['X-Cart-Token' => $cart])->postJson(self::STORE.'/checkout', $this->order('13.00', ['payment_method_id' => $this->ids['Cash on Delivery']]))->assertCreated();
        $this->flushHeaders();
        Sanctum::actingAs($this->user);
        $order = EcommerceOrder::query()->latest('id')->firstOrFail();
        $this->postJson("/api/v1/ecommerce/orders/{$order->id}/confirm")->assertOk();

        return $order;
    }

    protected function member(array $permissions, ?array $locations = null): User
    {
        $user   = User::factory()->create();
        $role   = $this->business->roles()->create(['name' => 'Role '.$user->id, 'permissions' => $permissions]);
        $member = $this->business->members()->create([
            'user_id' => $user->id, 'status' => 'active', 'role_id' => $role->id,
            'location_access' => $locations === null ? WorkspaceMember::ALL_LOCATIONS : WorkspaceMember::SELECTED_LOCATIONS,
        ]);
        $member->locations()->sync($locations ?? []);

        return $user;
    }
}
