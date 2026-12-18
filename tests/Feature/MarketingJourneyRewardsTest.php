<?php

namespace Tests\Feature;

use App\Models\Admin\Language;
use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\User\Contact;
use App\Models\User\LoyaltyCoupon;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\LoyaltyCouponRepository;
use App\Services\Documents\DocumentFormat;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\SentMessage;
use Tests\Concerns\OffersLoyalty;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 21 Phase G4c: journeys' coupon or reward step (21.19) - a code of the
 * contact's own on the terms of one of the business's coupons, shown in the
 * journey's later e-mails while it runs; bonus points to active members
 * alone; each the business's own, and given only while Loyalty is on.
 */
class MarketingJourneyRewardsTest extends TestCase
{
    use OffersLoyalty;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private const JOURNEYS = '/api/v1/marketing/journeys';

    private User $user;

    private Workspace $business;

    private int $newsletters;

    private int $template;

    private int $programme;

    private int $mug;

    private LoyaltyCoupon $coupon;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->offerLoyalty();
        Application::create(['app_key' => 'marketing', 'name' => 'Marketing', 'family_key' => 'marketing', 'edition' => 'full', 'category_id' => Application::query()->value('category_id'), 'sort_order' => 60, 'is_active' => true])
            ->packages()->attach(Package::pluck('id'));
        Language::create(['name' => 'English', 'code' => 'en', 'native_name' => 'English', 'is_default' => true, 'is_active' => true]);

        // 06:00 in UTC is noon in Dhaka: the business's today is 20 Nov 2026.
        $this->travelTo(Carbon::parse('2026-11-20 06:00:00', 'UTC'));
        $this->user     = $this->signIn(User::factory()->create(['first_name' => 'Nadia', 'last_name' => 'Karim', 'email' => 'nadia@main.test']));
        $this->business = $this->businessOf($this->user);
        $this->business->forceFill(['base_currency' => 'USD'])->save();
        $this->business->businessSetting()->create([
            'user_id' => $this->user->id, 'business_name' => 'Main Business', 'language' => 'en', 'country' => 'BD', 'state' => 'Dhaka', 'email' => 'hello@main.test',
            'city'    => 'Dhaka', 'zip_code' => '1207', 'address_line_1' => 'Road 1', 'timezone' => 'Asia/Dhaka', 'stock_accounting_method' => 'fifo',
        ]);
        $this->postJson('/api/v1/apps/marketing/activate')->assertOk();
        $this->postJson('/api/v1/apps/loyalty/activate')->assertOk();
        $this->newsletters = collect($this->getJson('/api/v1/marketing/campaigns/options')->assertOk()->json('data.purposes'))->firstWhere('name', 'Newsletters')['id'];
        $this->template    = $this->postJson('/api/v1/marketing/templates', [
            'name' => 'Gift Letter', 'default_language' => 'en', 'status' => 'active', 'subject' => 'A gift for you, {{first_name}}', 'content' => '<p>Hello {{first_name}}, here is a gift.</p>',
        ])->assertCreated()->json('data.id');

        // Welcome Ten: 10% off the mug, at most $20.00, on sales of $50.00 or more - a draft, its terms for journeys.
        $this->mug    = $this->business->items()->create(['type' => 'physical', 'usage' => 'sales', 'name' => 'Mug', 'unit' => 'Piece', 'sale_price' => '8.00'])->id;
        $this->coupon = $this->coupon('Welcome Ten', 'WELCOME10', 'draft');
        app(LoyaltyCouponRepository::class)->replaceItems($this->coupon, [['item_id' => $this->mug, 'item_category_id' => null, 'item_brand_id' => null]]);
        $this->programme = $this->postJson('/api/v1/loyalty/programmes', [
            'name' => 'Rewards Club', 'points_name' => 'Stars', 'earn_points' => 1, 'earn_per' => 10, 'starts_on' => '2026-11-01', 'channels' => ['sales'],
        ])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/loyalty/programmes/{$this->programme}/activate")->assertOk();
    }

    private function coupon(string $name, string $code, string $status): LoyaltyCoupon
    {
        return LoyaltyCoupon::query()->create([
            'workspace_id' => $this->business->id, 'name' => $name, 'code' => $code, 'discount_type' => 'percentage', 'discount_value' => '10.00', 'max_discount' => '20.00',
            'channels'     => ['sales'], 'all_customers' => true, 'all_items' => false, 'minimum' => '50.00', 'combines' => false, 'status' => $status,
        ]);
    }

    private function email(): array
    {
        return ['kind' => 'email', 'template_id' => $this->template, 'consent_purpose_id' => $this->newsletters];
    }

    private function gift(int $days = 30, ?int $coupon = null): array
    {
        return ['kind' => 'reward', 'offer' => 'coupon', 'coupon_id' => $coupon ?? $this->coupon->id, 'valid_days' => $days];
    }

    private function bonus(int $points, ?int $programme = null): array
    {
        return ['kind' => 'reward', 'offer' => 'points', 'programme_id' => $programme ?? $this->programme, 'points' => $points];
    }

    /** Journey $name on new contacts, made active now. */
    private function journey(string $name, array $steps): int
    {
        $id = $this->postJson(self::JOURNEYS, ['name' => $name, 'trigger' => 'new_contact', 'steps' => $steps])->assertCreated()->json('data.id');
        $this->postJson(self::JOURNEYS."/{$id}/activate")->assertOk();

        return $id;
    }

    /** A contact of the business, agreed to Newsletters by e-mail. */
    private function contact(string $name, string $email): int
    {
        $id = Contact::query()->create(['workspace_id' => $this->business->id, 'contact_type' => 'individual', 'role' => 'customer', 'name' => $name, 'email' => $email, 'is_active' => true])->id;
        DB::table('marketing_consents')->insert([
            'workspace_id' => $this->business->id, 'contact_id' => $id, 'purpose_id' => $this->newsletters, 'channel' => 'email', 'status' => 'given',
            'source'       => 'web_form', 'recorded_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function member(int $contact): int
    {
        return $this->postJson('/api/v1/loyalty/members', ['programme_id' => $this->programme, 'contact_id' => $contact])->assertCreated()->json('data.id');
    }

    /** The scheduler's run, a quarter of an hour on: the e-mails it sent, by address. @return array<string, string> */
    private function runJourneys(): array
    {
        $this->travel(15)->minutes();
        Mail::mailer('array')->getSymfonyTransport()->flush();
        $this->artisan('marketing:run-journeys')->assertSuccessful();

        return Mail::mailer('array')->getSymfonyTransport()->messages()->mapWithKeys(fn (SentMessage $mail) => [
            $mail->getOriginalMessage()->getTo()[0]->getAddress() => $mail->getOriginalMessage()->getHtmlBody(),
        ])->all();
    }

    public function test_a_coupon_step_gives_a_code_of_their_own_which_its_e_mails_show(): void
    {
        $id = $this->journey('Welcome Gift', [$this->gift(), $this->email()]);
        $this->travel(4)->minutes();
        $asha = $this->contact('Asha Rahman', 'asha@example.test');

        // Her code: Welcome Ten's terms - its items too - hers alone, used once, for 30 days from the business's today.
        $sent = $this->runJourneys();
        $code = LoyaltyCoupon::query()->where('contact_id', $asha)->sole();
        $this->assertMatchesRegularExpression('/^WELCOME10-[A-HJ-NP-Z2-9]{8}$/', $code->code);
        $this->assertSame(
            ['Welcome Ten', 'percentage', '10.00', '20.00', '50.00', ['sales'], false, false, 1, 1, false, 'active', '2026-11-20', '2026-12-19'],
            [$code->name, $code->discount_type, (string) $code->discount_value, (string) $code->max_discount, (string) $code->minimum, $code->channels, (bool) $code->all_customers,
                (bool) $code->all_items, (int) $code->usage_limit, (int) $code->per_customer_limit, (bool) $code->combines, $code->status, $code->starts_on->toDateString(), $code->ends_on->toDateString()],
        );
        $this->assertSame([$this->mug], $code->items()->pluck('item_id')->map(fn ($item) => (int) $item)->all());
        $this->assertSame($code->id, (int) DB::table('marketing_journey_enrolments')->where('contact_id', $asha)->value('coupon_id'));

        // Its e-mail shows it after the message: what it takes off, its least sale and its last day.
        $business = $this->business->fresh();
        $format   = new DocumentFormat($business->date_format ?? 'd M Y', $business->number_format ?? 'comma_dot');
        $this->assertStringContainsString($code->code, $sent['asha@example.test']);
        $this->assertStringContainsString('10% off, at most '.$format->money('20.00', 'USD').', on orders of '.$format->money('50.00', 'USD').' or more.', $sent['asha@example.test']);
        $this->assertStringContainsString('Use it once, by '.$format->date('2026-12-19').'.', $sent['asha@example.test']);

        // Given once: the next run gives none; the coupon list leaves it off; the journey's contacts show it.
        $this->runJourneys();
        $this->assertSame(1, LoyaltyCoupon::query()->whereNotNull('contact_id')->count());
        $this->assertSame(['WELCOME10'], collect($this->getJson('/api/v1/loyalty/coupons')->assertOk()->json('data'))->pluck('code')->all());
        $this->getJson(self::JOURNEYS."/{$id}/enrolments")->assertOk()
            ->assertJsonPath('data.0.code', ['id' => $code->id, 'code' => $code->code])
            ->assertJsonPath('data.0.status', 'completed');
    }

    public function test_an_ended_code_is_not_shown_and_loyalty_off_gives_none(): void
    {
        $this->journey('Short Gift', [$this->gift(1), ['kind' => 'wait', 'wait_amount' => 2, 'wait_unit' => 'days'], $this->email()]);
        $this->travel(4)->minutes();
        $asha = $this->contact('Asha Rahman', 'asha@example.test');

        // A day's code, its last day today; two days on, the e-mail goes without it.
        $this->assertSame([], $this->runJourneys());
        $code = LoyaltyCoupon::query()->where('contact_id', $asha)->sole();
        $this->assertSame(['2026-11-20', '2026-11-20'], [$code->starts_on->toDateString(), $code->ends_on->toDateString()]);
        $this->travel(2)->days();
        $sent = $this->runJourneys();
        $this->assertArrayHasKey('asha@example.test', $sent);
        $this->assertStringNotContainsString('Your code', $sent['asha@example.test']);

        // Loyalty turned off: a contact entering goes on through the step with no code.
        $this->postJson('/api/v1/apps/loyalty/deactivate')->assertOk();
        $bina = $this->contact('Bina Roy', 'bina@example.test');
        $this->runJourneys();
        $this->travel(2)->days();
        $sent = $this->runJourneys();
        $this->assertArrayHasKey('bina@example.test', $sent);
        $this->assertSame(0, LoyaltyCoupon::query()->where('contact_id', $bina)->count());
        $this->assertSame('completed', DB::table('marketing_journey_enrolments')->where('contact_id', $bina)->value('status'));

        // And no journey is given such a step - nor made active with one - until it is on again.
        $this->postJson(self::JOURNEYS, ['name' => 'Gift', 'trigger' => 'new_contact', 'steps' => [$this->gift(), $this->email()]])->assertUnprocessable()
            ->assertJsonPath('errors', ['steps.0.kind' => ['Giving a coupon or reward needs the Loyalty app: turn it on first.']]);
        $this->getJson(self::JOURNEYS.'/options')->assertOk()->assertJsonPath('data.coupons', [])->assertJsonPath('data.programmes', []);
    }

    public function test_a_reward_step_gives_bonus_points_to_active_members_alone(): void
    {
        $id = $this->journey('Joining Bonus', [$this->bonus(150), $this->email()]);
        $this->travel(4)->minutes();
        $asha  = $this->contact('Asha Rahman', 'asha@example.test');
        $bina  = $this->contact('Bina Roy', 'bina@example.test');
        $this->contact('Cara Das', 'cara@example.test');
        $ashas = $this->member($asha);
        $binas = $this->member($bina);
        DB::table('loyalty_memberships')->where('id', $binas)->update(['status' => 'suspended']);

        // Asha's 150 Stars, by the journey; Bina's membership suspended and Cara with none: they go on without.
        $sent = $this->runJourneys();
        $this->assertEqualsCanonicalizing(['asha@example.test', 'bina@example.test', 'cara@example.test'], array_keys($sent));
        $this->assertSame(
            [['adjustment', 150, 'Journey bonus: Joining Bonus', 'journey', null]],
            DB::table('loyalty_point_entries')->where('membership_id', $ashas)->get()->map(fn ($entry) => [$entry->type, (int) $entry->points, $entry->reason, $entry->source, $entry->user_id])->all(),
        );
        $this->assertSame(0, DB::table('loyalty_point_entries')->where('membership_id', $binas)->count());
        $this->getJson("/api/v1/loyalty/members/{$ashas}")->assertOk()->assertJsonPath('data.available_points', 150);
        $this->assertStringNotContainsString('Your code', $sent['asha@example.test']);
        $this->assertSame(['completed', 'completed', 'completed'], DB::table('marketing_journey_enrolments')->where('journey_id', $id)->orderBy('contact_id')->pluck('status')->all());
    }

    public function test_what_it_gives_is_the_business_own_not_disabled_or_ended(): void
    {
        $save = fn (array $reward) => $this->postJson(self::JOURNEYS, ['name' => 'Gift', 'trigger' => 'new_contact', 'steps' => [$reward, $this->email()]]);

        // Refused saying why: no offer; a code without its coupon or days; no points; a coupon disabled; a programme ended.
        $save(['kind' => 'reward'])->assertUnprocessable()->assertJsonPath('errors', ['steps.0.offer' => ['Choose a code of their own or bonus points.']]);
        $save(['kind' => 'reward', 'offer' => 'coupon'])->assertUnprocessable()->assertJsonPath('errors', [
            'steps.0.coupon_id' => ['Choose the coupon whose terms it gives.'], 'steps.0.valid_days' => ['Say how many days its code lasts.'],
        ]);
        $save($this->bonus(0))->assertUnprocessable()->assertJsonPath('errors', ['steps.0.points' => ['Give at least 1.']]);
        $save($this->gift(coupon: $this->coupon('Old Five', 'OLD5', 'disabled')->id))->assertUnprocessable()
            ->assertJsonPath('errors', ['steps.0.coupon_id' => ['Choose one of your coupons that is not disabled.']]);
        $ended = $this->postJson('/api/v1/loyalty/programmes', [
            'name' => 'Old Club', 'points_name' => 'Points', 'earn_points' => 1, 'earn_per' => 10, 'starts_on' => '2026-11-01', 'channels' => ['sales'],
        ])->assertCreated()->json('data.id');
        DB::table('loyalty_programmes')->where('id', $ended)->update(['status' => 'ended']);
        $save($this->bonus(10, $ended))->assertUnprocessable()->assertJsonPath('errors', ['steps.0.programme_id' => ['Choose one of your loyalty programmes that has not ended.']]);

        // The options: the coupons and programmes it may give.
        $this->getJson(self::JOURNEYS.'/options')->assertOk()
            ->assertJsonPath('data.coupons', [['id' => $this->coupon->id, 'name' => 'Welcome Ten', 'code' => 'WELCOME10']])
            ->assertJsonPath('data.programmes', [['id' => $this->programme, 'name' => 'Rewards Club', 'points_name' => 'Stars']]);

        // Saved as drafts; then the coupon disabled, deleted, and the programme ended: made active, each refused saying why.
        $gift = $save($this->gift())->assertCreated()
            ->assertJsonPath('data.steps.0.coupon', ['name' => 'Welcome Ten', 'code' => 'WELCOME10', 'status' => 'draft'])
            ->assertJsonPath('data.steps.0.valid_days', 30)->json('data.id');
        $bonus = $save($this->bonus(25))->assertCreated()
            ->assertJsonPath('data.steps.0.programme', ['name' => 'Rewards Club', 'points_name' => 'Stars', 'status' => 'active'])
            ->assertJsonPath('data.steps.0.points', 25)->json('data.id');
        $this->coupon->update(['status' => 'disabled']);
        $this->postJson(self::JOURNEYS."/{$gift}/activate")->assertUnprocessable()->assertJsonPath('errors', ['steps.0.coupon_id' => ['Its coupon, Welcome Ten, is disabled: choose another.']]);
        $this->coupon->delete();
        $this->postJson(self::JOURNEYS."/{$gift}/activate")->assertUnprocessable()->assertJsonPath('errors', ['steps.0.coupon_id' => ['Its coupon was deleted: choose another.']]);
        DB::table('loyalty_programmes')->where('id', $this->programme)->update(['status' => 'ended']);
        $this->postJson(self::JOURNEYS."/{$bonus}/activate")->assertUnprocessable()->assertJsonPath('errors', ['steps.0.programme_id' => ['Its loyalty programme, Rewards Club, has ended: choose another.']]);
    }
}
