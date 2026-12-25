<?php

namespace Tests\Feature;

use App\Enums\Edition;
use App\Models\Frontend\Application;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\AppOpenItemsRepository;
use App\Services\User\Apps\AppResumes;
use App\Services\User\Apps\AppStops;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FillsEveryTable;
use Tests\TestCase;

/**
 * What is said before an app is turned off (Doc 13 section 8): the work its
 * records still hold, and what it does on its own and stops doing - read from
 * a business with a row in every table.
 */
class AppsUnfinishedWorkTest extends TestCase
{
    use FillsEveryTable, RefreshDatabase;

    /** Every record still being worked on. */
    private const UNFINISHED = [
        'pos_sessions'             => ['status' => 'suspended'],
        'pos_held_orders'          => ['status' => 'held'],
        'pos_orders'               => ['status' => 'payment_pending'],
        'pos_returns'              => ['refund_status' => 'pending'],
        'pos_registers'            => ['status' => 'active'],
        'ecommerce_orders'         => ['status' => 'on_hold'],
        'ecommerce_returns'        => ['status' => 'requested'],
        'ecommerce_quote_requests' => ['kind' => 'quote'],
        'ecommerce_reviews'        => ['status' => 'reported'],
        'storefronts'              => ['status' => 'live'],
        'ecommerce_carts'          => ['status' => 'active', 'customer_email' => 'karim@example.test', 'expires_at' => '2027-01-20 00:00:00'],
        'crm_leads'                => ['status' => 'contacted'],
        'crm_opportunities'        => ['status' => 'open'],
        'crm_activities'           => ['status' => 'planned', 'remind_at' => '2026-12-26 09:00:00'],
        'crm_scoring_rules'        => ['is_active' => true],
        'sales_documents'          => ['type' => 'sales_order', 'status' => 'on_hold'],
        'sales_deliveries'         => ['status' => 'ready'],
        'sales_returns'            => ['status' => 'authorised'],
        'marketing_campaigns'      => ['status' => 'awaiting_approval'],
        'feedback_answers'         => ['mood' => 'negative'],
        'loyalty_referrals'        => ['status' => 'qualified'],
    ];

    /** Each done with, or never one to finish. */
    private const FINISHED = [
        'pos_sessions'             => ['status' => 'closed'],
        'pos_held_orders'          => ['status' => 'expired'],
        'pos_orders'               => ['status' => 'completed'],
        'pos_returns'              => ['refund_status' => 'completed'],
        'pos_registers'            => ['status' => 'maintenance'],
        'ecommerce_orders'         => ['status' => 'completed'],
        'ecommerce_returns'        => ['status' => 'rejected'],
        'ecommerce_quote_requests' => ['kind' => 'message'],
        'ecommerce_reviews'        => ['status' => 'published'],
        'storefronts'              => ['status' => 'draft'],
        'ecommerce_carts'          => ['status' => 'converted', 'customer_email' => 'karim@example.test', 'expires_at' => '2027-01-20 00:00:00'],
        'crm_leads'                => ['status' => 'converted'],
        'crm_opportunities'        => ['status' => 'won'],
        'crm_activities'           => ['status' => 'completed', 'remind_at' => '2026-12-26 09:00:00'],
        'crm_scoring_rules'        => ['is_active' => 0],
        'sales_documents'          => ['type' => 'sales_order', 'status' => 'completed'],
        'sales_deliveries'         => ['status' => 'delivered'],
        'sales_returns'            => ['status' => 'completed'],
        'marketing_campaigns'      => ['status' => 'sent'],
        'feedback_answers'         => ['mood' => 'positive'],
        'loyalty_referrals'        => ['status' => 'rewarded'],
    ];

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->travelTo(Carbon::parse('2026-12-25 10:00:00', 'UTC'));

        Application::create(['name' => 'Sales Lite', 'family_key' => 'sales', 'edition' => 'lite', 'is_active' => true]);
        $this->owner = User::factory()->create();
    }

    /** A business with one row in every table, each in the state $fields give it. */
    private function businessWith(array $fields): Workspace
    {
        $id = $this->businessWithEverything($this->owner, $fields)['workspaces']['id'];

        // Every link is filled in: the request has no quotation yet, and the campaign is no journey's own.
        DB::table('ecommerce_quote_requests')->where('workspace_id', $id)->update(['sales_document_id' => null]);
        DB::table('marketing_campaigns')->where('workspace_id', $id)->update(['journey_id' => null]);

        return Workspace::findOrFail($id);
    }

    /** @return array<string, int> label => count */
    private function unfinished(Workspace $business, string $family, ?Edition $remaining = null): array
    {
        return array_column(app(AppOpenItemsRepository::class)->for($business, $family, $remaining), 'count', 'label');
    }

    /** @return list<string> */
    private function stops(Workspace $business, string $family, Edition $edition = Edition::Full, ?Edition $remaining = null): array
    {
        return app(AppStops::class)->for($business, $family, $edition, $remaining);
    }

    public function test_each_app_says_what_its_records_still_hold(): void
    {
        $business = $this->businessWith(self::UNFINISHED);

        $this->assertSame(['Register sessions not closed' => 1, 'Held sales' => 1, 'Sales waiting for payment' => 1, 'Refunds waiting' => 1], $this->unfinished($business, 'pos'));
        $this->assertSame(['Online orders to finish' => 1, 'Online returns to settle' => 1, 'Quote requests without a quotation' => 1, 'Reviews to check' => 1], $this->unfinished($business, 'ecommerce'));
        $this->assertSame(['Open leads' => 1, 'Open opportunities' => 1, 'Planned activities' => 1], $this->unfinished($business, 'crm'));
        $this->assertSame(['Campaigns waiting for approval' => 1, 'Feedback to follow up' => 1], $this->unfinished($business, 'marketing'));
        $this->assertSame(['Referrals not settled yet' => 1], $this->unfinished($business, 'loyalty'));
        $this->assertSame(['Sales orders to finish' => 1, 'Deliveries to finish' => 1, 'Returns to finish' => 1], $this->unfinished($business, 'sales'));

        $this->assertSame(['Registers in use: 1. None can be opened, and nothing sold at them, until it is on again.'], $this->stops($business, 'pos'));
        $this->assertSame([
            'Live storefronts: 1. Visitors find them closed until it is on again: no order is placed, and customers cannot open their accounts and orders there.',
            'Carts in use: 1. They are kept until their days are over; none is marked abandoned until it is on again.',
        ], $this->stops($business, 'ecommerce'));
        $this->assertSame([
            'Reminders of planned activities: 1. None is sent until it is on again, and one whose time passes meanwhile is not sent later.',
            'Lead scores: they stay as they are until it is on again.',
        ], $this->stops($business, 'crm'));
    }

    public function test_before_an_app_comes_back_it_says_what_goes_on_by_itself(): void
    {
        $resumes  = fn (Workspace $business, string $family) => app(AppResumes::class)->for($business, new Application(['name' => $family, 'family_key' => $family, 'edition' => 'full']))['resumes'];
        $business = $this->businessWith(self::UNFINISHED);

        $this->assertSame([
            'Reminders of planned activities: 1. They are sent as their time comes.',
            'Lead scores: they are worked out again within the hour.',
        ], $resumes($business, 'crm'));
        $this->assertSame([
            'Live storefronts: 1. They open to visitors again at once.',
            'Carts in use: 1. Those not touched for long enough are marked abandoned within the hour.',
        ], $resumes($business, 'ecommerce'));

        // Nothing at work in them: nothing to say.
        $business = $this->businessWith(self::FINISHED);
        $this->assertSame([[], [], []], [$resumes($business, 'crm'), $resumes($business, 'ecommerce'), $resumes($business, 'pos')]);
    }

    public function test_what_is_finished_is_not_counted(): void
    {
        $business = $this->businessWith(self::FINISHED);

        foreach (['pos', 'ecommerce', 'crm', 'marketing', 'loyalty', 'sales'] as $family) {
            $this->assertSame([], $this->unfinished($business, $family), $family);
        }

        foreach (['pos', 'ecommerce', 'crm', 'sales'] as $family) {
            $this->assertSame([], $this->stops($business, $family), $family);
        }
    }

    public function test_back_to_sales_lite_only_what_lite_cannot_finish_counts(): void
    {
        // A draft order: one of Sales' drafts as it goes altogether, an order only the full app can finish as Lite comes back.
        $business = $this->businessWith([...self::FINISHED, 'sales_documents' => ['type' => 'sales_order', 'status' => 'draft']]);
        $this->assertSame(['Drafts not yet issued' => 1], $this->unfinished($business, 'sales'));
        $this->assertSame(['Sales orders to finish' => 1], $this->unfinished($business, 'sales', Edition::Lite));

        // Customers answer a quotation by its link on the full app only: Lite has nothing to stop.
        $business = $this->businessWith([...self::FINISHED, 'sales_documents' => ['type' => 'quotation', 'status' => 'sent']]);
        $this->assertSame([], $this->unfinished($business, 'sales', Edition::Lite));
        $this->assertSame(
            ['Quotations waiting for an answer: 1. Customers can still read them by their links; accepting or rejecting them there stops until it is on again.'],
            $this->stops($business, 'sales', Edition::Full, Edition::Lite),
        );
        $this->assertSame([], $this->stops($business, 'sales', Edition::Lite));

        // Expired, it can be answered no more; on its last day it can.
        $sent = fn (string $expires) => $this->businessWith([...self::FINISHED, 'sales_documents' => ['type' => 'quotation', 'status' => 'sent', 'expiry_date' => $expires]]);
        $this->assertSame([], $this->stops($sent(now()->subDays(2)->toDateString()), 'sales', Edition::Full, Edition::Lite));
        $this->assertCount(1, $this->stops($sent(now()->addDays(2)->toDateString()), 'sales', Edition::Full, Edition::Lite));
    }
}
