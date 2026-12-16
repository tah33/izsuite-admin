<?php

namespace Tests\Feature;

use App\Mail\MarketingOptInConfirmationMail;
use App\Mail\StoreCartRecoveryMail;
use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
use App\Models\User\Contact;
use App\Models\User\CrmOption;
use App\Models\User\EcommerceCart;
use App\Models\User\EcommerceOrder;
use App\Models\User\MarketingConsent;
use App\Models\User\StorefrontCustomer;
use App\Services\Api\Marketing\MarketingOptInConfirmations;
use App\Services\Api\Marketing\MarketingUnsubscribeLinks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\ChecksOutAStore;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\RunsAStorefront;
use Tests\Concerns\SignsInStoreCustomers;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 21 Phase A2c: confirmed opt-in. With Settings' Marketing Contact rules
 * asking for it, while Marketing is on, consent to marketing by e-mail given
 * online - the box at a store's checkout, or in a store account - waits as
 * Pending Confirmation, counted and shown so, until the customer confirms it
 * through the link e-mailed to them; until then nothing goes to them on it,
 * the cart recovery e-mail included.
 */
class MarketingOptInTest extends TestCase
{
    use ChecksOutAStore;
    use OffersSalesLite;
    use RefreshDatabase;
    use RunsAStorefront;
    use SignsInStoreCustomers;
    use SignsIntoBusinesses;

    private const SETTINGS = '/api/v1/business-settings/marketing';

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->travelTo('2026-11-28 10:00:00');
        $this->openStorefront(['Ceramic Mug' => ['sale_price' => '8.00']]);
        $this->listed('Ceramic Mug');
        $this->setUpCheckout();
        Application::create(['app_key' => 'marketing', 'name' => 'Marketing', 'family_key' => 'marketing', 'edition' => 'full', 'category_id' => Application::where('app_key', 'ecommerce')->value('category_id'), 'sort_order' => 60, 'is_active' => true, 'status' => 'available'])
            ->packages()->attach(Package::pluck('id'));
        $this->postJson('/api/v1/apps/marketing/activate')->assertOk();
        $this->rule(true);
    }

    /** Settings' Marketing Contact rules: confirmed opt-in $on, under the sender Rahman Shop News. */
    private function rule(bool $on): void
    {
        $this->asOwner()->putJson(self::SETTINGS, ['sender_name' => 'Rahman Shop News', 'reply_to' => 'news@rahman.test', 'default_language' => null, 'confirm_opt_in' => $on])
            ->assertOk()->assertJsonPath('data.confirm_opt_in', $on);
    }

    /** The calls that follow, as the business's owner. */
    private function asOwner(): static
    {
        Sanctum::actingAs($this->user);

        return $this->asCustomer(null);
    }

    /** The path of the link in the e-mail last sent to $email asking to confirm. */
    private function linkSentTo(string $email): string
    {
        return (string) parse_url(Mail::sent(MarketingOptInConfirmationMail::class, fn (MarketingOptInConfirmationMail $mail) => $mail->hasTo($email))->last()->ask['link'], PHP_URL_PATH);
    }

    /** Contact $id's status on e-mail, as their card shows it. */
    private function emailStatus(int $id): string
    {
        return collect($this->asOwner()->getJson("/api/v1/marketing/contacts/{$id}/consents")->assertOk()->json('data.statuses'))->firstWhere('channel', 'email')['status'];
    }

    public function test_a_checkout_s_consent_waits_until_the_customer_confirms_it_through_the_e_mail(): void
    {
        // Saved without it, the rule stays as it is; its change is logged.
        $this->asOwner()->putJson(self::SETTINGS, ['sender_name' => 'Rahman Shop News', 'reply_to' => 'news@rahman.test', 'default_language' => null])->assertOk()->assertJsonPath('data.confirm_opt_in', true);
        $this->assertContains(['setting' => 'confirm_opt_in', 'from' => false, 'to' => true], ActivityLog::query()->where('description', 'Updated the Marketing, Loyalty and Engagement settings')->orderBy('id')->first()->properties['changes']);

        // The box ticked at checkout: pending, and the customer asked by e-mail - under Marketing's sender.
        $this->asCustomer(null)->place($this->cartWith(['ceramic-mug' => 2]), $this->order('21.00', ['marketing' => true]))->assertCreated();
        $consent = MarketingConsent::query()->sole();
        $number  = EcommerceOrder::query()->sole()->number;
        $this->assertSame([MarketingConsent::PENDING, 'email', 'web_form', "Online order {$number} on Rahman Shop"], [$consent->status, $consent->channel, $consent->source, $consent->evidence]);
        $this->assertNotNull($consent->confirm_sent_at);
        Mail::assertSent(MarketingOptInConfirmationMail::class, function (MarketingOptInConfirmationMail $mail) {
            $mail->assertSeeInText('You asked for news and offers by e-mail from Rahman Shop News.');
            $mail->assertSeeInHtml('Confirm Subscription');
            $mail->assertDontSeeInText('unsubscribe');

            return $mail->hasTo('Karim@Example.test') && $mail->envelope()->from->name === 'Rahman Shop News' && $mail->hasReplyTo('news@rahman.test')
                && $mail->hasSubject('Confirm you want e-mails from Rahman Shop News') && $mail->ask['name'] === 'Karim Rahman'
                && preg_match('~/email/confirm/[A-Za-z0-9]{48}$~', $mail->ask['link']) === 1;
        });
        $this->assertTrue(ActivityLog::query()->where('description', "Recorded marketing consent pending confirmation for Promotions and Offers by e-mail, at the online order {$number}: asked to confirm by e-mail, at karim@example.test")->exists());
        $this->assertSame('pending', $this->emailStatus($consent->contact_id));
        $email = collect($this->asOwner()->getJson('/api/v1/marketing/overview')->assertOk()->json('data.channels'))->firstWhere('channel', 'email');
        $this->assertSame([0, 1, 0], [$email['subscribed'], $email['pending'], $email['unsubscribed']]);
        $this->asOwner()->getJson("/api/v1/marketing/contacts/{$consent->contact_id}/consents")->assertJsonPath('data.consents.0.status', 'pending')->assertJsonMissingPath('data.consents.0.confirm_token_hash');

        // Their cart left since, the box ticked: not e-mailed until they confirm.
        $this->asCustomer(null)->quote($cart = $this->cartWith(['ceramic-mug' => 1]), ['name' => 'Karim Rahman', 'email' => 'karim@example.test', 'marketing' => true])->assertOk();
        $this->travel(25)->hours();
        $this->artisan('ecommerce:abandon-carts')->assertSuccessful();
        $abandoned = EcommerceCart::query()->where('token_hash', hash('sha256', $cart))->sole();
        $this->asOwner()->postJson("/api/v1/ecommerce/abandoned-carts/{$abandoned->id}/recovery")->assertUnprocessable()
            ->assertJsonPath('errors.cart.0', 'Its customer has not confirmed they want marketing by e-mail, so it is not e-mailed.');

        // The link: its page asks, and changes nothing.
        $link = $this->linkSentTo('Karim@Example.test');
        $this->asCustomer(null)->get($link)->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSee("Get Rahman Shop News's news and offers?", false)->assertSee('k••••@example.test')->assertSee('name="_token"', false);
        $this->assertSame(MarketingConsent::PENDING, $consent->fresh()->status);

        // Confirmed: given, with when - subscribed, logged - and once only.
        $this->post($link)->assertOk()->assertSee('You are subscribed');
        $this->assertSame([MarketingConsent::GIVEN, '2026-11-29 11:00:00'], [$consent->fresh()->status, $consent->fresh()->confirmed_at->toDateTimeString()]);
        $this->assertSame('subscribed', $this->emailStatus($consent->contact_id));
        $this->assertTrue(ActivityLog::query()->where('description', 'Recorded marketing consent confirmed for Promotions and Offers by e-mail: Karim Rahman confirmed it through the link in the e-mail from Rahman Shop News')->exists());
        $this->asCustomer(null)->post($link)->assertOk()->assertSee('You confirmed it already');
        $this->get($link)->assertOk()->assertSee('You are subscribed')->assertDontSee('<form', false);

        // Confirmed, their cart is e-mailed; another order's box ticked records nothing more.
        $this->asOwner()->postJson("/api/v1/ecommerce/abandoned-carts/{$abandoned->id}/recovery")->assertOk();
        Mail::assertSent(StoreCartRecoveryMail::class, 1);
        $this->asCustomer(null)->place($this->cartWith(['ceramic-mug' => 1]), $this->order('13.00', ['marketing' => true]))->assertCreated();
        $this->assertSame(1, MarketingConsent::query()->count());
        Mail::assertSent(MarketingOptInConfirmationMail::class, 1);

        // Unknown, or of another shape.
        $this->get('/email/confirm/'.str_repeat('a', 48))->assertStatus(410)->assertSee('This page is no longer available');
        $this->get('/email/confirm/short')->assertNotFound();
    }

    public function test_an_account_asked_again_withdrawn_replaced_suppressed_and_the_rule_off(): void
    {
        $token   = $this->verifiedCustomer();
        $contact = StorefrontCustomer::query()->sole()->contact_id;
        $save    = fn (bool $marketing) => $this->asCustomer($token)->putJson(self::STORE.'/account', ['name' => 'Karim Rahman', 'marketing' => $marketing]);
        $logged  = fn () => ActivityLog::query()->where('model_type', Contact::class)->where('model_id', $contact)->count();

        // Ticked: shown chosen, waiting; ticked again at once - saved with their name - nothing more.
        $save(true)->assertOk()->assertJsonPath('data.marketing', true)->assertJsonPath('data.marketing_pending', true);
        $first = $this->linkSentTo('karim@example.test');
        $count = $logged();
        $save(true)->assertOk()->assertJsonPath('data.marketing_pending', true);
        $this->assertSame([1, $count], [MarketingConsent::query()->count(), $logged()]);
        Mail::assertSent(MarketingOptInConfirmationMail::class, 1);

        // Ten minutes on, asked again: a new link, the first one no longer working.
        $this->travel(11)->minutes();
        $save(true)->assertOk();
        Mail::assertSent(MarketingOptInConfirmationMail::class, 2);
        $second = $this->linkSentTo('karim@example.test');
        $this->get($first)->assertStatus(410);
        $this->get($second)->assertOk();
        $this->assertTrue(ActivityLog::query()->where('description', 'Marketing consent for Promotions and Offers by e-mail agreed to again from the store account on Rahman Shop, still pending confirmation: asked to confirm by e-mail, at karim@example.test')->exists());

        // Replaced by an answer the business recorded: the link no longer works.
        $purpose = CrmOption::query()->where('kind', 'consent_purpose')->where('key', 'promotions')->value('id');
        $this->asOwner()->postJson("/api/v1/marketing/contacts/{$contact}/consents", ['purpose_id' => $purpose, 'channel' => 'email', 'status' => 'refused', 'source' => 'phone'])->assertCreated();
        $this->post($second)->assertStatus(410);
        $this->assertSame(['refused', 'pending'], MarketingConsent::query()->orderByDesc('id')->pluck('status')->all());

        // Ticked again, then unticked: withdrawn, its link with it.
        $save(true)->assertOk()->assertJsonPath('data.marketing_pending', true);
        $third = $this->linkSentTo('karim@example.test');
        $save(false)->assertOk()->assertJsonPath('data.marketing', false)->assertJsonPath('data.marketing_pending', false);
        $this->get($third)->assertStatus(410);

        // On the suppression list: it waits, unasked.
        $this->asOwner()->postJson(self::SETTINGS.'/suppressions', ['channel' => 'email', 'address' => 'karim@example.test', 'reason' => 'complaint'])->assertCreated();
        $save(true)->assertOk()->assertJsonPath('data.marketing_pending', true);
        Mail::assertSent(MarketingOptInConfirmationMail::class, 3);
        $this->assertTrue(ActivityLog::query()->where('description', 'like', '%from the store account on Rahman Shop: not asked to confirm: karim@example.test is on the suppression list')->exists());

        // Unsubscribed through a link in another e-mail: the one waiting is withdrawn too.
        $unsubscribe = app(MarketingUnsubscribeLinks::class)->make($this->business, 'karim@example.test', $contact, 'Rahman Shop', 'cart_recovery');
        $this->asCustomer(null)->post((string) parse_url($unsubscribe, PHP_URL_PATH))->assertOk();
        $this->assertSame(MarketingConsent::WITHDRAWN, MarketingConsent::query()->latest('id')->first()->status);

        // The rule off: ticked, it is given at once - no e-mail.
        $this->rule(false);
        $save(true)->assertOk()->assertJsonPath('data.marketing', true)->assertJsonPath('data.marketing_pending', false);
        $this->assertSame(MarketingConsent::GIVEN, MarketingConsent::query()->latest('id')->first()->status);
        Mail::assertSent(MarketingOptInConfirmationMail::class, 3);

        // On, with Marketing turned off: not asked for.
        $this->rule(true);
        $this->assertTrue(app(MarketingOptInConfirmations::class)->asked($this->business->refresh()));
        $this->asOwner()->postJson('/api/v1/apps/marketing/deactivate')->assertOk();
        $this->assertFalse(app(MarketingOptInConfirmations::class)->asked($this->business->refresh()));
    }
}
