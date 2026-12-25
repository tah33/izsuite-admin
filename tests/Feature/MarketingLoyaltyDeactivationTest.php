<?php

namespace Tests\Feature;

use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
use App\Models\User\FeedbackLink;
use App\Models\User\FeedbackTemplate;
use App\Models\User\LoyaltyCoupon;
use App\Models\User\MarketingCampaign;
use App\Models\User\MarketingJourney;
use App\Models\User\MarketingSuppression;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Services\User\Workspaces\PackageChangeImpact;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\OffersLoyalty;
use Tests\Concerns\SignsInMembers;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 21 Phase J5a (21.37): Loyalty or Marketing turned off - what it stops,
 * said beforehand, and Loyalty's coupons disabled with it when asked; its
 * records and reports kept; and, before it is turned on again, what works at
 * once and what waits to be resumed by hand.
 */
class MarketingLoyaltyDeactivationTest extends TestCase
{
    use OffersLoyalty;
    use RefreshDatabase;
    use SignsInMembers;
    use SignsIntoBusinesses;

    private const COUPONS = '/api/v1/loyalty/coupons';

    /** What Loyalty stops, as setUpLoyalty() leaves it. */
    private const STOPS = [
        'Active programmes: 1. They issue no points - for sales, joining or birthdays - until it is on again.',
        'Active and scheduled coupons: 3. None can be used until it is on again.',
        'Codes given to one customer each, not used yet: 1. None can be used until it is on again; their last days stay as they are.',
        'Gift cards with a balance: 1. None can be sold or spent until it is on again; their balances are kept.',
        'Members: 1, holding 40 points available and 0 pending. Their balances are kept, and can still be seen; no points are earned, adjusted or redeemed, and none expire, until it is on again. Crediting or voiding a sale still takes back the points it gave, and gives back those spent on it.',
    ];

    private User $user;

    private Workspace $business;

    /** The code given to Amina for her reward. */
    private string $hers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->offerLoyalty();
        Application::create(['app_key' => 'marketing', 'name' => 'Marketing', 'family_key' => 'marketing', 'edition' => 'full', 'category_id' => Application::query()->value('category_id'), 'sort_order' => 60, 'is_active' => true, 'status' => 'available'])
            ->packages()->attach(Package::pluck('id'));

        // 06:00 in UTC is noon in Dhaka: the business's today is 20 Nov 2026.
        $this->travelTo(Carbon::parse('2026-11-20 06:00:00', 'UTC'));
        $this->user     = $this->signIn(User::factory()->create(['first_name' => 'Nadia', 'last_name' => 'Karim']));
        $this->business = $this->businessOf($this->user);
        $this->business->forceFill(['base_currency' => 'USD', 'package_id' => Package::query()->where('key', 'premium')->value('id')])->save();
        $this->business->businessSetting()->create([
            'user_id' => $this->user->id, 'business_name' => 'Main Business', 'language' => 'en', 'country' => 'BD', 'state' => 'Dhaka', 'email' => 'hello@main.test',
            'city'    => 'Dhaka', 'zip_code' => '1207', 'address_line_1' => 'Road 1', 'timezone' => 'Asia/Dhaka', 'stock_accounting_method' => 'fifo',
        ]);
    }

    /**
     * Loyalty on: a programme giving 100 points for joining, for a month;
     * Amina, who joined and took 60 of them as a code of her own; a gift card
     * for 50.00; and coupons - two running, one of them until 30 November,
     * and one from December; and one past its day, a draft and one disabled.
     */
    private function setUpLoyalty(): void
    {
        $this->postJson('/api/v1/apps/loyalty/activate')->assertOk();

        $club = $this->postJson('/api/v1/loyalty/programmes', ['name' => 'Rewards Club', 'points_name' => 'Stars', 'earn_points' => 1, 'earn_per' => 10, 'starts_on' => '2026-11-01', 'expiry_months' => 1, 'rules' => [['kind' => 'joining', 'points' => 100]]])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/loyalty/programmes/{$club}/activate")->assertOk();
        $reward = $this->postJson("/api/v1/loyalty/programmes/{$club}/rewards", ['name' => 'Five Off', 'points' => 60, 'kind' => 'amount', 'value' => 5, 'valid_days' => 90, 'status' => 'active'])->assertCreated()->json('data.id');
        $amina  = $this->business->contacts()->create(['name' => 'Amina Rahman', 'contact_type' => 'individual', 'role' => 'customer'])->id;
        $member = $this->postJson('/api/v1/loyalty/members', ['programme_id' => $club, 'contact_id' => $amina])->assertCreated()->json('data.id');
        $this->hers = $this->postJson("/api/v1/loyalty/members/{$member}/rewards", ['reward_id' => $reward])->assertCreated()->json('data.code.code');

        $this->postJson('/api/v1/loyalty/gift-cards', ['value' => 50, 'status' => 'active'])->assertCreated();

        $this->coupon('AUTUMN-10');
        $this->coupon('NOVEMBER', ['ends_on' => '2026-11-30']);
        $this->coupon('DECEMBER', ['starts_on' => '2026-12-01']);
        LoyaltyCoupon::find($this->coupon('OCTOBER'))->update(['ends_on' => '2026-10-31']);
        $this->coupon('LATER', ['status' => 'draft']);
        LoyaltyCoupon::find($this->coupon('OLD'))->update(['status' => LoyaltyCoupon::DISABLED]);
    }

    private function coupon(string $code, array $more = []): int
    {
        return $this->postJson(self::COUPONS, [
            'name' => ucfirst(strtolower($code)), 'code' => $code, 'discount_type' => 'percentage', 'discount_value' => 10, 'channels' => ['sales'],
            'all_customers' => true, 'all_items' => true, 'status' => 'active', ...$more,
        ])->assertCreated()->json('data.id');
    }

    /** The codes of the business's coupons with $status, the first made first. */
    private function codes(string $status): array
    {
        return LoyaltyCoupon::query()->where('workspace_id', $this->business->id)->where('status', $status)->orderBy('id')->pluck('code')->all();
    }

    public function test_turning_loyalty_off_says_what_it_stops_and_disables_its_coupons_when_asked(): void
    {
        $this->setUpLoyalty();

        // What stops, and no report leaving the Reports page: they stay, with its records.
        $impact = $this->getJson('/api/v1/apps/loyalty/deactivation')->assertOk()->json('data');
        $this->assertSame([self::STOPS, 3, [], []], [$impact['stops'], $impact['coupons'], $impact['reports'], $impact['dependents']]);

        // Sales, which it needs, takes it along: the same is said, under its name.
        $sales = $this->getJson('/api/v1/apps/sales_lite/deactivation')->assertOk()->json('data');
        $this->assertSame([array_map(fn (string $line) => "Loyalty - {$line}", self::STOPS), 3, ['Loyalty']], [$sales['stops'], $sales['coupons'], $sales['dependents']]);

        // A role that turns apps on and off, but does not manage coupons, is not offered to disable them - and is refused it.
        $this->asMember(['settings.apps']);
        $this->getJson('/api/v1/apps/loyalty/deactivation')->assertOk()->assertJsonPath('data.coupons', 0)->assertJsonPath('data.stops', self::STOPS);
        $this->postJson('/api/v1/apps/loyalty/deactivate', ['disable_coupons' => true])->assertForbidden();
        Sanctum::actingAs($this->user);
        $this->getJson(self::COUPONS)->assertOk();
        $this->assertSame(['OLD'], $this->codes('disabled'));

        // Disabled with it, each logged. What a customer was given stays theirs.
        $this->postJson('/api/v1/apps/loyalty/deactivate', ['disable_coupons' => true])->assertOk()->assertJsonPath('message', 'Loyalty is off. Its records are kept. Coupons disabled: 3.');
        $this->assertSame(['AUTUMN-10', 'NOVEMBER', 'DECEMBER', 'OLD'], $this->codes('disabled'));
        $this->assertSame([$this->hers, 'OCTOBER'], $this->codes('active'));
        $this->assertSame(
            ['Disabled coupon Autumn-10 (AUTUMN-10): Loyalty was turned off', 'Disabled coupon November (NOVEMBER): Loyalty was turned off', 'Disabled coupon December (DECEMBER): Loyalty was turned off'],
            ActivityLog::query()->where('description', 'like', 'Disabled coupon %')->where('user_id', $this->user->id)->orderBy('id')->pluck('description')->all(),
        );

        // Its records are read, and nothing changes: not even a coupon made active again.
        $this->getJson(self::COUPONS)->assertOk()->assertJsonPath('pagination.total', 6);
        $this->getJson('/api/v1/loyalty/members')->assertOk()->assertJsonPath('data.0.available_points', 40);
        $this->postJson(self::COUPONS, [])->assertForbidden();
        $this->assertContains('Outstanding Loyalty Points', array_column($this->getJson('/api/v1/reports')->json('data'), 'name'));

        // On again: the coupons disabled stay so.
        $this->getJson('/api/v1/apps/loyalty/activation')->assertOk()
            ->assertJsonPath('data.resumes', ['Active programmes: 1. Sales give points again from then on; those made while it was off give none.'])
            ->assertJsonPath('data.waits', []);
        $this->postJson('/api/v1/apps/loyalty/activate')->assertOk();
        $this->assertCount(4, $this->codes('disabled'));
    }

    public function test_sales_turned_off_takes_loyalty_with_it_and_disables_its_coupons_when_asked(): void
    {
        $this->setUpLoyalty();

        $this->postJson('/api/v1/apps/sales_lite/deactivate', ['with_dependents' => true, 'disable_coupons' => true])->assertOk()
            ->assertJsonPath('message', 'Sales Lite is off. Its records are kept. Also off: Loyalty. Coupons disabled: 3.');
        $this->assertSame(['AUTUMN-10', 'NOVEMBER', 'DECEMBER', 'OLD'], $this->codes('disabled'));
        $this->assertSame([$this->hers, 'OCTOBER'], $this->codes('active'));
    }

    public function test_left_as_they_are_its_coupons_work_again_and_the_points_past_their_day_expire(): void
    {
        $this->setUpLoyalty();

        // Off with Sales, no coupon touched - nor when Sales goes and Loyalty was off before it.
        $this->postJson('/api/v1/apps/sales_lite/deactivate', ['with_dependents' => true])->assertOk()->assertJsonPath('message', 'Sales Lite is off. Its records are kept. Also off: Loyalty.');
        $this->postJson('/api/v1/apps/sales_lite/activate')->assertOk();
        $this->postJson('/api/v1/apps/sales_lite/deactivate', ['disable_coupons' => true])->assertOk()->assertJsonPath('message', 'Sales Lite is off. Its records are kept.');
        $this->postJson('/api/v1/apps/sales_lite/activate')->assertOk();
        $this->assertSame([$this->hers, 'AUTUMN-10', 'NOVEMBER', 'DECEMBER', 'OCTOBER'], $this->codes('active'));

        // 21 December: November's coupon ended meanwhile, and the points' last day was the 20th.
        $this->travelTo(Carbon::parse('2026-12-21 06:00:00', 'UTC'));
        $this->getJson('/api/v1/apps/loyalty/activation')->assertOk()->assertExactJson(['data' => [
            'resumes' => [
                'Active programmes: 1. Sales give points again from then on; those made while it was off give none.',
                'Active and scheduled coupons: 2. They work again.',
                'Points whose last day passed meanwhile: 40, of 1 member. Within the hour they expire.',
            ],
            'waits' => [], 'missed' => [], 'missed_count' => 0, 'catch_up' => null, 'setup' => [], 'over' => null,
        ]]);
        $this->postJson('/api/v1/apps/loyalty/activate')->assertOk();
        $this->artisan('loyalty:expire-points')->expectsOutput('Expired 1 lot of loyalty points.')->assertSuccessful();

        // On, nothing more is said.
        $this->getJson('/api/v1/apps/loyalty/activation')->assertOk()->assertJsonPath('data.resumes', []);
    }

    public function test_marketing_turned_off_pauses_its_campaigns_and_journeys_which_wait_once_it_is_on_again(): void
    {
        $this->postJson('/api/v1/apps/marketing/activate')->assertOk();
        // Nothing at work yet: nothing is said to stop - and no provider connection, as a business has none of its own.
        $this->getJson('/api/v1/apps/marketing/deactivation')->assertOk()->assertJsonPath('data.stops', [])->assertJsonPath('data.reports', [])->assertJsonPath('data.coupons', 0);

        $people    = array_map(fn (string $name) => $this->business->contacts()->create(['name' => $name, 'contact_type' => 'individual', 'role' => 'customer'])->id, ['Asha', 'Bina', 'Cara']);
        $campaign  = fn (string $name, string $status, array $more = []) => MarketingCampaign::query()->create(['workspace_id' => $this->business->id, 'name' => $name, 'channel' => 'email', 'status' => $status, ...$more])->id;
        $journey   = fn (string $name, string $status) => MarketingJourney::query()->create(['workspace_id' => $this->business->id, 'name' => $name, 'trigger' => 'new_contact', 'status' => $status])->id;
        [$welcome, $birthdays] = [$journey('Welcome', 'active'), $journey('Birthdays', 'active')];
        $journey('Win Back', 'draft');
        $scheduled = [$campaign('Winter', 'scheduled', ['scheduled_for' => now()->addDays(3)]), $campaign('Each Month', 'scheduled', ['send_method' => 'recurring'])];
        $campaign('Autumn', 'sending');
        $campaign('Spring', 'draft');
        $campaign('Welcome: E-mail 1', 'draft', ['journey_id' => $welcome]);
        // Asha is on her way in both journeys, Bina in one; Cara has finished.
        foreach ([[$welcome, 0, 'active'], [$birthdays, 0, 'active'], [$welcome, 1, 'active'], [$welcome, 2, 'completed']] as [$in, $who, $status]) {
            DB::table('marketing_journey_enrolments')->insert(['workspace_id' => $this->business->id, 'journey_id' => $in, 'contact_id' => $people[$who], 'event_key' => "c{$who}", 'status' => $status, 'entered_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        }
        $form = fn (bool $active) => FeedbackTemplate::query()->create(['workspace_id' => $this->business->id, 'name' => 'After a Sale', 'subject' => 'How was it?', 'message' => 'Tell us', 'questions' => ['rating'], 'valid_days' => 30, 'is_active' => $active])->id;
        foreach ([[$form(true), true], [$form(true), false], [$form(false), true]] as $at => [$template, $active]) {
            FeedbackLink::query()->create(['workspace_id' => $this->business->id, 'template_id' => $template, 'name' => "Counter {$at}", 'code' => str_repeat((string) $at, 16), 'is_active' => $active]);
        }
        MarketingSuppression::query()->create(['workspace_id' => $this->business->id, 'channel' => 'email', 'address' => 'asha@shop.test', 'reason' => 'complaint']);

        $stops = [
            'Scheduled campaigns: 2. They are paused: once it is on again, resume or cancel each yourself.',
            'Campaigns going out: 1. They are paused too, and the contacts not reached yet wait.',
            'Active journeys: 2, with 2 customers on their way. They are paused: once it is on again, resume each yourself. What happens meanwhile starts none.',
            'Feedback links: 1. They take no answers until it is on again; the requests already sent still do.',
        ];
        $this->getJson('/api/v1/apps/marketing/deactivation')->assertOk()->assertJsonPath('data.stops', $stops);

        // A plan without it says the same before the move.
        $starter = Package::query()->where('key', 'starter')->sole();
        Application::query()->where('app_key', 'marketing')->sole()->packages()->detach($starter->id);
        $this->assertSame($stops, collect(app(PackageChangeImpact::class)->apps($this->business->fresh(), $starter->fresh()))->firstWhere('name', 'Marketing')['stops']);

        $this->postJson('/api/v1/apps/marketing/deactivate')->assertOk()->assertJsonPath('message', 'Marketing is off. Its records are kept.');
        $this->assertSame(['paused' => 3, 'draft' => 2], MarketingCampaign::query()->selectRaw('status, count(*) as n')->groupBy('status')->orderByDesc('n')->pluck('n', 'status')->all());
        $this->assertSame(['Marketing was turned off.'], MarketingCampaign::query()->whereKey($scheduled)->distinct()->pluck('failure_reason')->all());
        $this->assertSame(['paused', 'paused', 'draft'], MarketingJourney::query()->orderBy('id')->pluck('status')->all());
        // Who may not be written to is kept, as are the customers on their way; it is all read, and nothing is sent.
        $this->assertSame([1, 3], [MarketingSuppression::query()->whereNull('removed_at')->count(), DB::table('marketing_journey_enrolments')->where('status', 'active')->count()]);
        $this->getJson('/api/v1/marketing/campaigns')->assertOk()->assertJsonPath('pagination.total', 4);
        $this->getJson('/api/v1/marketing/journeys')->assertOk();
        $this->postJson("/api/v1/marketing/campaigns/{$scheduled[0]}/resume")->assertForbidden();

        // Before it is on again: each stays paused until it is resumed by hand.
        $this->getJson('/api/v1/apps/marketing/activation')->assertOk()->assertJsonPath('data.resumes', [])->assertJsonPath('data.waits', [
            'Paused campaigns: 3. Each stays paused until you resume or cancel it, on its page; one resumed after its time goes out at once.',
            'Paused journeys: 2. Each stays paused until you resume it, on its page; the customers on their way go on from where they were.',
        ]);
        $this->postJson('/api/v1/apps/marketing/activate')->assertOk();
        $this->assertSame(3, MarketingCampaign::query()->where('status', 'paused')->count());
        $this->getJson('/api/v1/apps/marketing/activation')->assertOk()->assertJsonPath('data.waits', []);
    }
}
