<?php

namespace Tests\Concerns;

use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\User\Audience;
use App\Models\User\Contact;
use App\Models\User\EcommerceOrder;
use App\Models\User\MarketingCampaign;
use App\Models\User\MarketingCampaignMessage;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\SentMessage;

/**
 * Campaigns sent to a store's customers, and what they buy (Doc 21 Phases D
 * and I3), on RunsAStorefront's and ChecksOutAStore's, from noon in Dhaka on
 * 20 Nov 2026: the Ceramic Mug at $8 and $5 to deliver, the store at its own
 * domain too, and Marketing on.
 */
trait SendsCampaigns
{
    protected const CAMPAIGNS = '/api/v1/marketing/campaigns';

    protected const LETTER = '<p>Hello {{first_name}}. <a href="https://izsuite.test/store/rahman-shop/products/ceramic-mug?size=m#reviews">The mug</a>, '
        .'<a href="https://rahman-shop.store.izsuite.test/">the shop</a>, <a href="https://shop.rahman.test/sale">the sale</a>, '
        .'<a href="https://izsuite.test/store/no-such-shop">a closed shop</a> or <a href="https://news.example.test/spring">the news</a>.</p>';

    protected int $newsletters;

    /** The season's campaigns, its journey, and the location one campaign is for. */
    protected int $autumn;

    protected int $winter;

    protected int $journey;

    /** The tracking tokens of the first campaign's e-mails, by address. */
    protected array $tokens;

    /** The season's contacts by first name. */
    protected array $people;

    protected int $north;

    protected function openCampaigns(): void
    {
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

    /**
     * From 21 November: Autumn to Asha, Bina, Cara and Dina - Omar's refused
     * for good - then Winter to Dina, for the location North, and a journey's
     * e-mail to Bina. Asha clicked, and Bina opened hers. They brought, on 22
     * November, Asha's order by its link, $13; on 24 November Cara's by her
     * address, $13, her invoice of $100 and Dina's of $50, at North; and on
     * 25 November Bina's of $40, the journey's. Cara's first, of $30, came
     * before any e-mail, and one her subscription billed is no campaign's.
     */
    protected function campaignSeason(): void
    {
        $this->north  = $this->business->locations()->create(['user_id' => $this->user->id, 'name' => 'North', 'code' => 'NTH'])->id;
        $this->people = collect(['asha', 'bina', 'cara', 'dina', 'omar'])->mapWithKeys(fn (string $first) => [$first => $this->contact($first)])->all();
        $this->invoiced($this->people['cara'], '30.00');

        $this->travel(1)->days();   // 21 November
        [$this->autumn, $this->tokens] = $this->sent('Autumn', Arr::except($this->people, 'omar'));
        $this->message($this->autumn, 'omar', MarketingCampaignMessage::FAILED);
        $this->get("/m/c/{$this->tokens['asha@shop.test']}/0")->assertRedirect();
        $this->get("/m/o/{$this->tokens['bina@shop.test']}")->assertOk();

        $this->travel(1)->days();   // 22 November
        $this->confirmed($this->ordered('asha', ['izc' => $this->tokens['asha@shop.test']]));
        $this->billedBySubscription($this->invoiced($this->people['cara'], '20.00'));

        $this->travel(1)->days();   // 23 November
        [$this->winter] = $this->sent('Winter', [$this->people['dina']], ['location_id' => $this->north]);
        $this->journey  = DB::table('marketing_journeys')->insertGetId([
            'workspace_id' => $this->business->id, 'name' => 'Welcome', 'trigger' => 'new_contact', 'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->message(MarketingCampaign::query()->create(['workspace_id' => $this->business->id, 'journey_id' => $this->journey, 'name' => 'Welcome: E-mail 1', 'channel' => 'email', 'status' => 'draft'])->id, 'bina', MarketingCampaignMessage::SENT);

        $this->travel(1)->days();   // 24 November
        $this->confirmed($this->ordered('cara'));
        $this->invoiced($this->people['cara'], '100.00');
        $this->invoiced($this->people['dina'], '50.00', ['location_id' => $this->north]);

        $this->travel(1)->days();   // 25 November
        $this->invoiced($this->people['bina'], '40.00');
    }

    /** Campaign $campaign's e-mail to $first, now, with $status. */
    protected function message(int $campaign, string $first, string $status): void
    {
        MarketingCampaignMessage::query()->create([
            'workspace_id' => $this->business->id, 'campaign_id' => $campaign, 'contact_id' => $this->people[$first], 'channel' => 'email', 'address' => "{$first}@shop.test",
            'status'       => $status, 'sent_at' => $status === MarketingCampaignMessage::SENT ? now() : null, 'attempts' => 1,
        ]);
    }

    /** A contact who agreed to Newsletters: {First} Khan at {first}@shop.test - its id. */
    protected function contact(string $first): int
    {
        $id = Contact::query()->create(['workspace_id' => $this->business->id, 'contact_type' => 'individual', 'role' => 'customer', 'name' => ucfirst($first).' Khan', 'email' => "{$first}@shop.test", 'is_active' => true])->id;
        DB::table('marketing_consents')->insert([
            'workspace_id' => $this->business->id, 'contact_id' => $id, 'purpose_id' => $this->newsletters, 'channel' => 'email', 'status' => 'given',
            'source'       => 'web_form', 'recorded_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    /** Campaign $name, with the letter and $more, sent now to $contacts: its id and its e-mails' tracking tokens by address. */
    protected function sent(string $name, array $contacts, array $more = []): array
    {
        $audience = Audience::query()->create(['workspace_id' => $this->business->id, 'name' => "{$name} List", 'type' => Audience::STATIC])->id;
        DB::table('audience_contacts')->insert(array_map(fn (int $contact) => ['audience_id' => $audience, 'contact_id' => $contact, 'added_at' => now()], $contacts));
        $template = $this->postJson('/api/v1/marketing/templates', ['name' => "{$name} Letter", 'default_language' => 'en', 'status' => 'active', 'subject' => 'News for {{first_name}}', 'content' => self::LETTER])
            ->assertCreated()->json('data.id');
        $id = $this->postJson(self::CAMPAIGNS, ['name' => $name, 'audience_id' => $audience, 'consent_purpose_id' => $this->newsletters, 'template_id' => $template, ...$more])->assertCreated()->json('data.id');

        Mail::mailer('array')->getSymfonyTransport()->flush();
        $this->postJson(self::CAMPAIGNS."/{$id}/send")->assertOk()->assertJsonPath('data.status', 'sent');

        return [$id, Mail::mailer('array')->getSymfonyTransport()->messages()->mapWithKeys(function (SentMessage $mail) {
            $this->assertSame(1, preg_match('#/m/[co]/([A-Za-z0-9]{40})#', $mail->getOriginalMessage()->getHtmlBody(), $match));

            return [$mail->getOriginalMessage()->getTo()[0]->getAddress() => $match[1]];
        })->all()];
    }

    /** One mug ordered now as a guest by {First} Khan at {First}@Shop.test, with $campaign: the order's id. */
    protected function ordered(string $first, array $campaign = []): int
    {
        $this->place($this->cartWith(['ceramic-mug' => 1]), $this->order('13.00', [
            'customer' => ['name' => ucfirst($first).' Khan', 'email' => ucfirst($first).'@Shop.test', 'phone' => '+8801700000009'],
            'campaign' => $campaign,
        ]))->assertCreated();

        return EcommerceOrder::query()->latest('id')->value('id');
    }

    /** Order $id confirmed: its invoice's id. */
    protected function confirmed(int $id): int
    {
        $this->postJson("/api/v1/ecommerce/orders/{$id}/confirm")->assertOk();

        return (int) EcommerceOrder::query()->whereKey($id)->value('sales_document_id');
    }

    /** An invoice to contact $contact for $price, with $more, issued now in Sales: its id. */
    protected function invoiced(int $contact, string $price, array $more = []): int
    {
        $id = $this->postJson('/api/v1/sales/invoices', [
            'contact_id' => $contact, 'location_id' => $this->store->location_id, 'document_date' => now()->toDateString(), 'currency' => 'USD',
            'lines'      => [['name' => 'Gift Box', 'quantity' => '1', 'unit_price' => $price]],
            ...$more,
        ])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/sales/invoices/{$id}/issue")->assertOk();

        return $id;
    }

    /** Invoice $id as a customer subscription's billing period - billed without the customer acting. */
    protected function billedBySubscription(int $id): void
    {
        DB::statement('PRAGMA defer_foreign_keys = ON'); // no subscription itself: the test's transaction never commits
        DB::table('customer_subscription_periods')->insert([
            'workspace_id' => $this->business->id, 'customer_subscription_id' => 1, 'sequence' => 0, 'starts_on' => now()->toDateString(), 'ends_on' => now()->addMonth()->toDateString(),
            'bill_on'      => now()->toDateString(), 'status' => 'invoiced', 'sales_document_id' => $id, 'invoiced_on' => now()->toDateString(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
