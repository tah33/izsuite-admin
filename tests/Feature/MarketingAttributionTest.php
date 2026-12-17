<?php

namespace Tests\Feature;

use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\User\Audience;
use App\Models\User\Contact;
use App\Models\User\EcommerceOrder;
use App\Models\User\MarketingCampaignMessage;
use App\Models\User\SalesDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\SentMessage;
use Tests\Concerns\ChecksOutAStore;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\RunsAStorefront;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 21 Phase D2a: campaign attribution (21.17) - a campaign link on to the
 * business's own storefront counted as a visit and carrying the campaign to
 * the order it brings within the attribution period; else a recipient's
 * order or invoice within the period after their e-mail put down to the
 * latest campaign e-mail before it; and a campaign's results, worked out
 * from the sales records.
 */
class MarketingAttributionTest extends TestCase
{
    use ChecksOutAStore;
    use OffersSalesLite;
    use RefreshDatabase;
    use RunsAStorefront;
    use SignsIntoBusinesses;

    private const CAMPAIGNS = '/api/v1/marketing/campaigns';

    private const LETTER = '<p>Hello {{first_name}}. <a href="https://izsuite.test/store/rahman-shop/products/ceramic-mug?size=m#reviews">The mug</a>, '
        .'<a href="https://rahman-shop.store.izsuite.test/">the shop</a>, <a href="https://shop.rahman.test/sale">the sale</a>, '
        .'<a href="https://izsuite.test/store/no-such-shop">a closed shop</a> or <a href="https://news.example.test/spring">the news</a>.</p>';

    private int $newsletters;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.frontend_url' => 'https://izsuite.test/', 'ecommerce.storefront_domain' => 'store.izsuite.test']);
        $this->travelTo(Carbon::parse('2026-11-20 06:00:00', 'UTC'));
        $this->openStorefront(['Ceramic Mug' => ['sale_price' => '8.00', 'sku' => 'MUG-1']]);
        $this->listed('Ceramic Mug', ['weight' => '0.5']);
        $this->setUpCheckout();
        DB::table('storefront_domains')->insert([
            'workspace_id' => $this->business->id, 'storefront_id' => $this->store->id, 'host' => 'shop.rahman.test', 'token' => str_repeat('a', 64),
            'verified_at'  => now(), 'is_primary' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        Application::create(['app_key' => 'marketing', 'name' => 'Marketing', 'family_key' => 'marketing', 'edition' => 'full', 'category_id' => Application::first()->category_id, 'sort_order' => 60, 'is_active' => true])
            ->packages()->attach(Package::pluck('id'));
        $this->business->businessSetting()->updateOrCreate([], [
            'user_id' => $this->user->id, 'business_name' => 'Rahman Shop', 'language' => 'en', 'country' => 'BD', 'state' => 'Dhaka', 'email' => 'hello@rahman.test',
            'city'    => 'Dhaka', 'zip_code' => '1207', 'address_line_1' => 'Road 1', 'timezone' => 'Asia/Dhaka', 'stock_accounting_method' => 'fifo',
        ]);
        $this->postJson('/api/v1/apps/marketing/activate')->assertOk();
        $this->newsletters = collect($this->getJson(self::CAMPAIGNS.'/options')->assertOk()->json('data.purposes'))->firstWhere('name', 'Newsletters')['id'];
    }

    /** A contact who agreed to Newsletters: {First} Khan at {first}@shop.test - its id. */
    private function contact(string $first): int
    {
        $id = Contact::query()->create(['workspace_id' => $this->business->id, 'contact_type' => 'individual', 'role' => 'customer', 'name' => ucfirst($first).' Khan', 'email' => "{$first}@shop.test", 'is_active' => true])->id;
        DB::table('marketing_consents')->insert([
            'workspace_id' => $this->business->id, 'contact_id' => $id, 'purpose_id' => $this->newsletters, 'channel' => 'email', 'status' => 'given',
            'source'       => 'web_form', 'recorded_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    /** Campaign $name, with the letter, sent now to $contacts: its id and its e-mails' tracking tokens by address. */
    private function sent(string $name, array $contacts): array
    {
        $audience = Audience::query()->create(['workspace_id' => $this->business->id, 'name' => "{$name} List", 'type' => Audience::STATIC])->id;
        DB::table('audience_contacts')->insert(array_map(fn (int $contact) => ['audience_id' => $audience, 'contact_id' => $contact, 'added_at' => now()], $contacts));
        $template = $this->postJson('/api/v1/marketing/templates', ['name' => "{$name} Letter", 'default_language' => 'en', 'status' => 'active', 'subject' => 'News for {{first_name}}', 'content' => self::LETTER])
            ->assertCreated()->json('data.id');
        $id = $this->postJson(self::CAMPAIGNS, ['name' => $name, 'audience_id' => $audience, 'consent_purpose_id' => $this->newsletters, 'template_id' => $template])->assertCreated()->json('data.id');

        Mail::mailer('array')->getSymfonyTransport()->flush();
        $this->postJson(self::CAMPAIGNS."/{$id}/send")->assertOk()->assertJsonPath('data.status', 'sent');

        return [$id, Mail::mailer('array')->getSymfonyTransport()->messages()->mapWithKeys(function (SentMessage $mail) {
            $this->assertSame(1, preg_match('#/m/[co]/([A-Za-z0-9]{40})#', $mail->getOriginalMessage()->getHtmlBody(), $match));

            return [$mail->getOriginalMessage()->getTo()[0]->getAddress() => $match[1]];
        })->all()];
    }

    /** One mug ordered now as a guest by {First} Khan at {First}@Shop.test, with $campaign: the order's id. */
    private function ordered(string $first, array $campaign = []): int
    {
        $this->place($this->cartWith(['ceramic-mug' => 1]), $this->order('13.00', [
            'customer' => ['name' => ucfirst($first).' Khan', 'email' => ucfirst($first).'@Shop.test', 'phone' => '+8801700000009'],
            'campaign' => $campaign,
        ]))->assertCreated();

        return EcommerceOrder::query()->latest('id')->value('id');
    }

    /** Order $id confirmed: its invoice's id. */
    private function confirmed(int $id): int
    {
        $this->postJson("/api/v1/ecommerce/orders/{$id}/confirm")->assertOk();

        return (int) EcommerceOrder::query()->whereKey($id)->value('sales_document_id');
    }

    /** An invoice to contact $contact for $price, issued now in Sales: its id. */
    private function invoiced(int $contact, string $price): int
    {
        $id = $this->postJson('/api/v1/sales/invoices', [
            'contact_id' => $contact, 'location_id' => $this->store->location_id, 'document_date' => now()->toDateString(), 'currency' => 'USD',
            'lines'      => [['name' => 'Gift Box', 'quantity' => '1', 'unit_price' => $price]],
        ])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/sales/invoices/{$id}/issue")->assertOk();

        return $id;
    }

    /** Invoice $id as a customer subscription's billing period - billed without the customer acting. */
    private function billedBySubscription(int $id): void
    {
        DB::statement('PRAGMA defer_foreign_keys = ON'); // no subscription itself: the test's transaction never commits
        DB::table('customer_subscription_periods')->insert([
            'workspace_id' => $this->business->id, 'customer_subscription_id' => 1, 'sequence' => 0, 'starts_on' => now()->toDateString(), 'ends_on' => now()->addMonth()->toDateString(),
            'bill_on'      => now()->toDateString(), 'status' => 'invoiced', 'sales_document_id' => $id, 'invoiced_on' => now()->toDateString(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function results(int $id): array
    {
        return $this->getJson(self::CAMPAIGNS."/{$id}/results")->assertOk()->json('data');
    }

    public function test_a_link_on_to_the_business_s_storefront_counts_a_visit_and_brings_its_order_by_link(): void
    {
        [$spring, $tokens] = $this->sent('Spring', [$this->contact('asha'), $this->contact('bina')]);
        [$asha, $bina]     = [$tokens['asha@shop.test'], $tokens['bina@shop.test']];

        // On to its storefront - at izSuite's store address, its izSuite subdomain or its own domain - a link carries the campaign; any other not.
        $this->get("/m/c/{$asha}/0")->assertRedirect("https://izsuite.test/store/rahman-shop/products/ceramic-mug?size=m&izc={$asha}#reviews");
        $this->get("/m/c/{$asha}/1")->assertRedirect("https://rahman-shop.store.izsuite.test/?izc={$asha}");
        $this->get("/m/c/{$asha}/2")->assertRedirect("https://shop.rahman.test/sale?izc={$asha}");
        $this->get("/m/c/{$asha}/3")->assertRedirect('https://izsuite.test/store/no-such-shop');
        $this->get("/m/c/{$asha}/4")->assertRedirect('https://news.example.test/spring');
        $this->get("/m/c/{$bina}/0")->assertRedirect("https://izsuite.test/store/rahman-shop/products/ceramic-mug?size=m&izc={$bina}#reviews");
        $this->getJson(self::CAMPAIGNS."/{$spring}/engagement")->assertOk()
            ->assertJsonPath('data.clicks', ['unique' => 2, 'total' => 6, 'rate' => 100])
            ->assertJsonPath('data.visits', ['unique' => 2, 'total' => 4, 'rate' => 100]);

        // Asha's order two days on, with the campaign of her visit: put down to her e-mail, kept apart from its UTM tags.
        $this->travel(2)->days();
        $order = $this->ordered('asha', ['source' => 'newsletter', 'izc' => $asha]);
        $this->assertSame(
            [MarketingCampaignMessage::query()->where('address', 'asha@shop.test')->value('id'), ['source' => 'newsletter']],
            [EcommerceOrder::find($order)->marketing_message_id, EcommerceOrder::find($order)->campaign],
        );

        // Past the attribution period after the visit, an unknown campaign or none: no campaign's - and Bina's e-mail is past its period too.
        $this->travel(6)->days();
        $late    = $this->ordered('bina', ['izc' => $bina]);
        $unknown = $this->ordered('bina', ['izc' => Str::random(40)]);
        $this->assertSame([null, null], EcommerceOrder::query()->whereKey([$late, $unknown])->pluck('marketing_message_id')->all());
        $this->place($this->cartWith(['ceramic-mug' => 1]), $this->order('13.00', ['campaign' => ['izc' => 'not-a-token']]))->assertJsonValidationErrors('campaign.izc');

        // Counted while not invoiced; its sales once its invoice is issued, less a credit note on it.
        $this->assertSame(['orders' => 1, 'invoices' => 0, 'sales' => ['amount' => 0, 'currency' => 'USD']], Arr::only($this->results($spring), ['orders', 'invoices', 'sales']));
        $invoice = $this->confirmed($order);
        $results = $this->results($spring);
        $this->assertSame([
            'sent' => 2, 'days' => 7, 'orders' => 1, 'invoices' => 1, 'sales' => ['amount' => 13, 'currency' => 'USD'], 'new_customers' => 1, 'conversion' => ['converted' => 1, 'rate' => 50],
        ], Arr::except($results, 'latest'));
        $this->assertSame([['kind' => 'order', 'id' => $order, 'number' => 'EC-00001', 'contact' => 'Asha Khan', 'date' => '2026-11-22T06:00:00+00:00', 'value' => 13, 'method' => 'link']], $results['latest']);

        $line = $this->getJson("/api/v1/sales/invoices/{$invoice}")->assertOk()->json('data.lines.0.id');
        $note = $this->postJson("/api/v1/sales/invoices/{$invoice}/credit-notes", ['document_date' => now()->toDateString(), 'reason' => 'Returned', 'lines' => [['source_line_id' => $line, 'quantity' => '1', 'unit_price' => '8.00']]])
            ->assertCreated()->json('data.id');
        $this->postJson("/api/v1/sales/credit-notes/{$note}/issue")->assertOk();
        $this->assertSame(['amount' => 5, 'currency' => 'USD'], $this->results($spring)['sales']);

        $this->getJson(self::CAMPAIGNS.'/999/results')->assertNotFound();
    }

    public function test_a_recipient_s_order_or_invoice_within_the_period_goes_to_the_latest_campaign_e_mail_before_it(): void
    {
        [$cara, $dina, $esha, $omar] = [$this->contact('cara'), $this->contact('dina'), $this->contact('esha'), $this->contact('omar')];
        $this->invoiced($cara, '30.00');                                    // before any e-mail: Cara bought before

        $this->travel(1)->days();
        [$autumn] = $this->sent('Autumn', [$cara, $dina, $esha]);
        $this->travel(1)->days();
        $this->invoiced($omar, '70.00');                                    // no recipient's
        $byCara = $this->invoiced($cara, '100.00');
        $this->billedBySubscription($this->invoiced($cara, '20.00'));       // a subscription's: left out

        $this->travel(1)->days();
        [$winter] = $this->sent('Winter', [$dina]);
        $this->travel(1)->days();
        $byDina = $this->invoiced($dina, '50.00');                          // Winter's: the latest e-mail before it
        $order  = $this->ordered('cara');                                   // a guest's order: Cara's by its e-mail address
        $this->confirmed($order);
        $void = $this->invoiced($esha, '60.00');
        $this->postJson("/api/v1/sales/invoices/{$void}/void", ['reason' => 'Ordered twice'])->assertOk();

        $this->travel(6)->days();
        $byEsha = $this->invoiced($esha, '40.00');                          // nine days after Autumn's e-mail

        $results = $this->results($autumn);
        $this->assertSame([
            'sent' => 3, 'days' => 7, 'orders' => 1, 'invoices' => 2, 'sales' => ['amount' => 113, 'currency' => 'USD'], 'new_customers' => 0, 'conversion' => ['converted' => 1, 'rate' => 33.3],
        ], Arr::except($results, 'latest'));
        $this->assertSame([
            ['kind' => 'order', 'id' => $order, 'number' => 'EC-00001', 'contact' => 'Cara Khan', 'date' => '2026-11-24T06:00:00+00:00', 'value' => 13, 'method' => 'period'],
            ['kind' => 'invoice', 'id' => $byCara, 'number' => SalesDocument::find($byCara)->number, 'contact' => 'Cara Khan', 'date' => '2026-11-22T06:00:00+00:00', 'value' => 100, 'method' => 'period'],
        ], $results['latest']);
        $this->assertSame([1, 1, ['amount' => 50, 'currency' => 'USD'], 1, ['converted' => 1, 'rate' => 100]], array_values(Arr::only($this->results($winter), ['sent', 'invoices', 'sales', 'new_customers', 'conversion'])));
        $this->assertSame($byDina, $this->results($winter)['latest'][0]['id']);

        // A longer attribution period takes in Esha's invoice - her first sale, the void one none.
        $this->putJson('/api/v1/business-settings/marketing', ['sender_name' => null, 'reply_to' => null, 'default_language' => null, 'attribution_days' => 10])->assertOk();
        $this->assertSame(
            ['days' => 10, 'invoices' => 3, 'sales' => ['amount' => 153, 'currency' => 'USD'], 'new_customers' => 1, 'conversion' => ['converted' => 2, 'rate' => 66.7]],
            Arr::only($this->results($autumn), ['days', 'invoices', 'sales', 'new_customers', 'conversion']),
        );
        $this->assertSame($byEsha, $this->results($autumn)['latest'][0]['id']);
    }
}
