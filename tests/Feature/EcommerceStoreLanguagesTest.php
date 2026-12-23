<?php

namespace Tests\Feature;

use App\Mail\StoreCartRecoveryMail;
use App\Mail\StoreCustomerCodeMail;
use App\Mail\StoreOrderMail;
use App\Models\Admin\Currency;
use App\Models\User\Contact;
use App\Models\User\EcommerceCart;
use App\Models\User\EcommerceOrder;
use App\Models\User\StorefrontCustomer;
use App\Support\FeatureCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\ChecksOutAStore;
use Tests\Concerns\HoldsFeaturesBack;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\RunsAStorefront;
use Tests\Concerns\SignsInStoreCustomers;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * A storefront's languages (Doc 19 section 19.4): those its visitors read it
 * in, what it answers them then, and the e-mails it writes to them - while
 * the business reads its dashboard in English. StoreWordsTest has the words.
 */
class EcommerceStoreLanguagesTest extends TestCase
{
    use ChecksOutAStore;
    use HoldsFeaturesBack;
    use OffersSalesLite;
    use RefreshDatabase;
    use RunsAStorefront;
    use SignsInStoreCustomers;
    use SignsIntoBusinesses;

    private const FRENCH = ['X-Store-Language' => 'fr'];

    private const ARABIC = ['X-Store-Language' => 'ar'];

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->travelTo('2026-12-24 10:00:00');
        config(['app.frontend_url' => 'https://app.izsuite.test']);
        $this->openStorefront(['Ceramic Mug' => ['sale_price' => '8.00']]);
        $this->listed('Ceramic Mug');
        $this->setUpCheckout();
        $this->store->update(['languages' => ['en', 'fr', 'ar', 'de']]);
    }

    public function test_a_visitor_reads_the_store_in_a_language_it_speaks(): void
    {
        // Those it lists that izSuite has words in - no German, that is - and its default one for a visitor who chose none.
        $this->getJson(self::STORE)->assertOk()->assertJsonPath('data.language', 'en')->assertJsonPath('data.languages', ['en', 'fr', 'ar']);
        $this->withHeaders(self::FRENCH)->getJson(self::STORE)->assertJsonPath('data.language', 'fr')->assertJsonPath('data.languages', ['en', 'fr', 'ar']);

        // One it does not speak, or none at all, changes nothing.
        foreach (['es', 'de', 'french'] as $other) {
            $this->withHeaders(['X-Store-Language' => $other])->getJson(self::STORE)->assertOk()->assertJsonPath('data.language', 'en');
        }

        // Its default one first, whichever it is - English where izSuite has no words in it.
        $this->store->update(['default_language' => 'ar']);
        $this->flushHeaders()->getJson(self::STORE)->assertJsonPath('data.language', 'ar')->assertJsonPath('data.languages', ['ar', 'en', 'fr']);
        $this->store->update(['default_language' => 'de']);
        $this->getJson(self::STORE)->assertJsonPath('data.language', 'en')->assertJsonPath('data.languages', ['en', 'fr', 'ar']);

        // Closed, it still says so in the visitor's own.
        $this->store->update(['status' => 'draft']);
        $this->withHeaders(self::FRENCH)->getJson(self::STORE)->assertOk()->assertJsonPath('data.open', false)->assertJsonPath('data.language', 'fr');

        // Held back, it speaks its default one alone.
        $this->store->update(['status' => 'live', 'default_language' => 'en']);
        $this->holdBack(FeatureCatalog::STORE_LANGUAGES);
        $this->getJson(self::STORE)->assertJsonPath('data.language', 'en')->assertJsonPath('data.languages', ['en']);
        $this->store->update(['default_language' => 'fr']);
        $this->flushHeaders()->getJson(self::STORE)->assertJsonPath('data.language', 'fr')->assertJsonPath('data.languages', ['fr']);
    }

    public function test_what_it_answers_is_in_the_visitors_language(): void
    {
        $signUp = ['name' => '', 'email' => 'karim', 'password' => 'Secret#2026a', 'password_confirmation' => 'Secret#2026a'];

        $this->withHeaders(self::FRENCH)->postJson(self::STORE.'/cart/lines', ['product' => 'no-such', 'quantity' => 1])->assertUnprocessable()
            ->assertJsonPath('message', 'Ce produit n\'est pas vendu dans cette boutique.');
        // What it says of a field: izSuite's own words, and Laravel's where it has none.
        $this->postJson(self::STORE.'/account', [...$signUp, 'name' => 'Karim', 'email' => 'karim@example.test', 'password' => 'secret#2026a', 'password_confirmation' => 'secret#2026a'])->assertUnprocessable()
            ->assertJsonPath('errors.password.0', 'Le champ mot de passe doit contenir au moins une majuscule et une minuscule.');
        $this->postJson(self::STORE.'/account', $signUp)->assertUnprocessable()
            ->assertJsonPath('errors.name.0', 'Indiquez votre nom.')
            ->assertJsonPath('errors.email.0', 'Indiquez une adresse e-mail valide.')
            ->assertJsonPath('message', 'Indiquez votre nom. (et 1 autre erreur)');
        $this->getJson(self::STORE.'/orders/'.str_repeat('a', 64))->assertNotFound()->assertJsonPath('message', 'Cette commande n\'existe pas. Vérifiez le lien que vous avez reçu.');

        // The countries it delivers to, by their names in it.
        $token = $this->cartWith(['ceramic-mug' => 1]);
        $this->quote($token)->assertOk()->assertJsonPath('data.countries', [['code' => 'BD', 'name' => 'Bangladesh']]);
        $this->withHeaders(self::ARABIC)->quote($token)->assertOk()->assertJsonPath('data.countries', [['code' => 'BD', 'name' => 'بنغلاديش']]);

        // From right to left, and one visitor's language is not the next one's.
        $this->postJson(self::STORE.'/account', $signUp)->assertUnprocessable()->assertJsonPath('message', 'أدخل اسمك. (وخطأ آخر)');
        $this->flushHeaders()->postJson(self::STORE.'/account', $signUp)->assertUnprocessable()->assertJsonPath('message', 'Give your name. (and 1 more error)');
    }

    public function test_what_izsuite_starts_a_store_with_is_in_the_visitors_language_until_the_business_changes_it(): void
    {
        $pages = "/api/v1/ecommerce/storefronts/{$this->store->id}/pages";
        $this->putJson("{$pages}/about", ['title' => 'Our Story', 'body' => '<p>Since 1990.</p>', 'status' => 'published', 'in_footer' => true])->assertOk();
        $this->putJson("{$pages}/privacy", ['title' => 'Privacy Policy', 'body' => '<p>What we keep.</p>', 'status' => 'published', 'in_footer' => true])->assertOk();

        $this->withHeaders(self::FRENCH)->getJson(self::STORE)->assertOk()
            ->assertJsonPath('data.pages', [['title' => 'Our Story', 'slug' => 'about'], ['title' => 'Politique de confidentialité', 'slug' => 'privacy-policy']]);
        $this->getJson(self::STORE.'/pages/privacy-policy')->assertOk()
            ->assertJsonPath('data.title', 'Politique de confidentialité')
            ->assertJsonPath('data.seo.title', 'Politique de confidentialité')
            ->assertJsonPath('data.body', '<p>What we keep.</p>');

        $home = collect($this->getJson(self::STORE.'/home')->assertOk()->json('data.sections'));
        $this->assertSame(['Tous les produits', 'Nouveautés'], [$home->firstWhere('type', 'banner')['button'], $home->firstWhere('type', 'products')['heading']]);
        $this->store->forceFill(['theme' => ['home' => [['type' => 'products', 'heading' => 'Fresh Today', 'source' => 'newest', 'collection' => null, 'count' => 4]]]])->save();
        $this->getJson(self::STORE.'/home')->assertJsonPath('data.sections.0.heading', 'Fresh Today');
    }

    public function test_the_business_reads_its_dashboard_in_english_whatever_its_platform_speaks(): void
    {
        $this->app->setLocale('ar');

        $this->postJson('/api/v1/ecommerce/storefronts', [])->assertUnprocessable()->assertJsonPath('errors.name.0', 'The name field is required.');

        // A store speaks its own language then, not the platform's - and leaves the platform's as it was.
        $this->postJson(self::STORE.'/cart/lines', ['product' => 'no-such', 'quantity' => 1])->assertUnprocessable()->assertJsonPath('message', 'This product is not sold in this store.');
        $this->assertSame('ar', $this->app->getLocale());
    }

    public function test_an_order_and_its_emails_keep_the_language_it_was_placed_in(): void
    {
        $token = $this->withHeaders(self::FRENCH)->cartWith(['ceramic-mug' => 2]);
        $this->assertSame('fr', EcommerceCart::sole()->language);

        // The total agreed to is said in French too.
        $this->place($token, $this->order('20.00'))->assertStatus(409)->assertJsonPath('message', "Le total est maintenant de USD 21.00\u{A0}: vérifiez votre commande, puis passez-la de nouveau.");
        $key   = $this->place($token, $this->order('21.00', ['payment_reference' => 'TRX-1001']))->assertCreated()->json('data.key');
        $order = EcommerceOrder::sole();
        $this->assertSame(['fr', 'fr'], [$order->language, Contact::sole()->preferred_language]);

        Mail::assertSent(StoreOrderMail::class, function (StoreOrderMail $mail) use ($key) {
            $mail->assertSeeInOrderInHtml(['<html lang="fr" dir="ltr">', 'Bonjour Karim Rahman,', 'Voir votre commande', 'Envoyé avec izSuite'], false);
            $mail->assertSeeInText("Merci pour votre commande EC-00001, passée le 24 déc. 2026. En voici le détail\u{A0}:");
            $mail->assertSeeInText("Total\u{A0}: USD 21.00");
            $mail->assertSeeInText('2 × Ceramic Mug');
            $mail->assertSeeInText('Nous retrouverons votre paiement, référence TRX-1001, et le confirmerons.');
            // The business's own words are as it wrote them.
            $mail->assertSeeInText('Pay into City Bank 0123456789.');
            $mail->assertSeeInText("https://app.izsuite.test/store/rahman-shop/orders/{$key}?lang=fr");

            return $mail->mailSubject === 'Votre commande EC-00001 chez Rahman Shop';
        });

        // Confirmed by the business in English, it is confirmed to its customer in French.
        $this->flushHeaders();
        Sanctum::actingAs($this->user);
        $this->postJson("/api/v1/ecommerce/orders/{$order->id}/confirm")->assertOk()->assertJsonPath('message', 'Order EC-00001 confirmed. Invoice INV-00001 issued.');
        $this->assertSame('Votre commande EC-00001 chez Rahman Shop est confirmée', Mail::sent(StoreOrderMail::class)->last()->mailSubject);

        // Held back, the store writes in its default one.
        $this->holdBack(FeatureCatalog::STORE_LANGUAGES);
        $this->postJson("/api/v1/ecommerce/orders/{$order->id}/cancel", ['reason' => 'Ordered twice.'])->assertOk();
        $this->assertSame('Your order EC-00001 at Rahman Shop is cancelled', Mail::sent(StoreOrderMail::class)->last()->mailSubject);
    }

    public function test_an_arabic_email_keeps_the_order_of_what_reads_from_left_to_right(): void
    {
        Currency::create(['name' => 'US Dollar', 'code' => 'USD', 'symbol' => '$', 'is_default' => true, 'is_active' => true]);
        $this->store->update(['support_phone' => '+8801700000000']);

        $this->withHeaders(self::ARABIC)->place($this->cartWith(['ceramic-mug' => 2]), $this->order('21.00'))->assertCreated();

        // An unseen mark keeps a sign in front of its figures, and an English line's full stop at its end.
        Mail::assertSent(StoreOrderMail::class, function (StoreOrderMail $mail) {
            $mark = "\u{200E}";
            $mail->assertSeeInHtml("ادفع {$mark}\$21.00، مع رقم طلبك EC-00001", false);
            $mail->assertSeeInHtml("{$mark}Pay into City Bank 0123456789.{$mark}</p>", false);
            $mail->assertSeeInHtml('<strong style="white-space:nowrap;">EC-00001</strong>', false);
            $mail->assertSeeInHtml('<span dir="ltr">+8801700000000</span>', false);
            foreach (["الإجمالي: {$mark}\$21.00", "{$mark}Pay into City Bank 0123456789.{$mark}", "{$mark}+8801700000000"] as $said) {
                $mail->assertSeeInText($said);
            }

            return true;
        });

        // What reads from left to right anyway has none.
        $this->flushHeaders()->place($this->cartWith(['ceramic-mug' => 1]), $this->order('13.00'))->assertCreated();
        $html = Mail::sent(StoreOrderMail::class)->last()->render();
        $this->assertStringContainsString('Pay $13.00, with your order number, EC-00002,', $html);
        $this->assertStringNotContainsString("\u{200E}", $html);
    }

    public function test_an_account_is_written_to_in_the_language_it_chose(): void
    {
        // Signed up in Arabic: its code is in it, from right to left, the code itself as it is typed.
        $this->withHeaders(self::ARABIC)->postJson(self::STORE.'/account', [
            'name' => 'Karim Rahman', 'email' => 'karim@example.test', 'password' => self::CUSTOMER_PASSWORD, 'password_confirmation' => self::CUSTOMER_PASSWORD,
        ])->assertCreated()->assertJsonPath('message', 'تم إنشاء حسابك: أكّد بريدك الإلكتروني بالرمز الذي أرسلناه.');
        Mail::assertSent(StoreCustomerCodeMail::class, function (StoreCustomerCodeMail $mail) {
            $mail->assertSeeInHtml('<html lang="ar" dir="rtl">', false);
            $mail->assertSeeInText($mail->code);

            return $mail->locale === 'ar' && $mail->hasSubject('رمز تأكيد بريدك الإلكتروني في Rahman Shop');
        });
        $signedIn = $this->postJson(self::STORE.'/account/verify', ['email' => 'karim@example.test', 'code' => $this->codeSentTo('karim@example.test')])->assertOk()->json('data.token');
        $this->assertSame([null, 'ar'], [StorefrontCustomer::sole()->language, Contact::sole()->preferred_language]);

        // French once chosen on their account, though they read the store in Arabic when they order.
        $this->withHeaders(['X-Customer-Token' => $signedIn])->putJson(self::STORE.'/account', ['name' => 'Karim Rahman', 'language' => 'fr'])->assertOk()->assertJsonPath('message', 'تم حفظ بياناتك.');
        $this->place($this->cartWith(['ceramic-mug' => 1]), $this->order('13.00'))->assertCreated();
        $this->assertSame('ar', EcommerceOrder::sole()->language);
        $this->assertSame('Votre commande EC-00001 chez Rahman Shop', Mail::sent(StoreOrderMail::class)->sole()->mailSubject);
    }

    public function test_an_abandoned_carts_email_is_in_the_language_it_was_filled_in(): void
    {
        $this->withHeaders(self::ARABIC)->quote($this->cartWith(['ceramic-mug' => 1]), ['name' => 'Karim Rahman', 'email' => 'karim@example.test', 'marketing' => true])->assertOk();
        $this->travel(25)->hours();
        $this->artisan('ecommerce:abandon-carts')->assertSuccessful();
        Sanctum::actingAs($this->user);

        $this->flushHeaders()->postJson('/api/v1/ecommerce/abandoned-carts/'.EcommerceCart::sole()->id.'/recovery')->assertOk()->assertJsonPath('message', 'Recovery e-mail sent to karim@example.test.');
        Mail::assertSent(StoreCartRecoveryMail::class, function (StoreCartRecoveryMail $mail) {
            $mail->assertSeeInHtml('<html lang="ar" dir="rtl">', false);

            return $mail->mailSubject === 'سلتك لدى Rahman Shop في انتظارك' && str_ends_with($mail->cart['link'], '&lang=ar');
        });
    }
}
