<?php

namespace Tests\Feature;

use App\Models\Billing\Package;
use App\Models\Frontend\Application;
use App\Models\User\Contact;
use App\Models\User\CrmLead;
use App\Models\User\CrmOpportunity;
use App\Models\User\MarketingCampaign;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Models\User\WorkspaceMember;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * Doc 21 Phase D3a: a lead's and an opportunity's Marketing campaign (Doc 17
 * sections 17.6 and 17.12) - one of the business's that went out, chosen
 * while Marketing is on and kept on conversion - and Campaign-to-Opportunity
 * Results on the Reports page (17.29).
 */
class CrmCampaignTest extends TestCase
{
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private User $user;

    private Workspace $business;

    private Contact $contact;

    /** @var array<string, int> */
    private array $stages;

    private int $source;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->offerSalesLite();
        $category = Application::sole()->category_id;
        Application::create(['app_key' => 'marketing', 'name' => 'Marketing', 'family_key' => 'marketing', 'edition' => 'full', 'category_id' => $category, 'sort_order' => 60, 'is_active' => true])
            ->packages()->attach(Package::pluck('id'));
        Application::create(['app_key' => 'crm', 'name' => 'CRM', 'family_key' => 'crm', 'edition' => 'full', 'category_id' => $category, 'sort_order' => 20, 'is_active' => true, 'status' => 'available'])
            ->packages()->attach(Package::pluck('id'));

        $this->travelTo(Carbon::parse('2026-11-18 06:00:00', 'UTC'));
        $this->user     = $this->signIn(User::factory()->create(['first_name' => 'Nadia', 'last_name' => 'Karim']));
        $this->business = $this->businessOf($this->user);
        $this->business->businessSetting()->create([
            'user_id' => $this->user->id, 'business_name' => 'Main Business', 'language' => 'en', 'country' => 'BD', 'state' => 'Dhaka',
            'city'    => 'Dhaka', 'zip_code' => '1207', 'address_line_1' => 'Road 1', 'timezone' => 'Asia/Dhaka', 'stock_accounting_method' => 'fifo',
        ]);
        $this->postJson('/api/v1/apps/marketing/activate')->assertOk();
        $this->postJson('/api/v1/apps/crm/activate')->assertOk();

        $this->contact = Contact::query()->create(['workspace_id' => $this->business->id, 'contact_type' => 'individual', 'role' => 'customer', 'name' => 'Rahim Uddin', 'email' => 'rahim@uddin.test', 'is_active' => true]);
        $this->stages  = collect($this->getJson('/api/v1/business-settings/crm')->json('data.pipelines.0.stages'))->pluck('id', 'name')->all();
        $this->source  = $this->getJson('/api/v1/crm/leads/options')->json('data.sources.0.id');
    }

    /** A campaign of $business's - this one's unless given - that went out, unless $sent is false. */
    private function campaign(string $name, bool $sent = true, ?Workspace $business = null): int
    {
        return MarketingCampaign::query()->forceCreate([
            'workspace_id' => ($business ?? $this->business)->id, 'name' => $name, 'channel' => 'email', 'status' => $sent ? 'sent' : 'draft', 'started_at' => $sent ? now() : null,
        ])->id;
    }

    private function lead(string $name, array $fields = []): TestResponse
    {
        return $this->postJson('/api/v1/crm/leads', ['name' => $name, 'phone' => '+880 1711-000000', 'source_id' => $this->source, ...$fields]);
    }

    private function opportunity(string $name, string $value, array $fields = []): int
    {
        return $this->postJson('/api/v1/crm/opportunities', [
            'name' => $name, 'contact_id' => $this->contact->id, 'stage_id' => $this->stages['Proposal'], 'expected_value' => $value, 'currency' => $this->business->base_currency, 'expected_close_date' => '2027-01-31', ...$fields,
        ])->assertCreated()->json('data.id');
    }

    /** Lead $id qualified and converted into an opportunity of $value for the contact: its id. */
    private function converted(int $id, string $value): int
    {
        CrmLead::query()->whereKey($id)->update(['customer_need' => 'Racking for the warehouse']);
        $this->postJson("/api/v1/crm/leads/{$id}/qualify")->assertOk();
        $this->postJson("/api/v1/crm/leads/{$id}/convert", ['contact_id' => $this->contact->id, 'opportunity' => [
            'name' => 'Racking', 'stage_id' => $this->stages['Qualified'], 'expected_value' => $value, 'currency' => $this->business->base_currency, 'expected_close_date' => '2026-12-20',
        ]])->assertOk();

        return CrmOpportunity::query()->where('lead_id', $id)->sole()->id;
    }

    private function member(array $permissions, array $fields = []): User
    {
        $user = User::factory()->create($fields);
        $role = $this->business->roles()->create(['name' => 'Role '.$user->id, 'permissions' => $permissions]);
        $this->business->members()->create(['user_id' => $user->id, 'status' => 'active', 'role_id' => $role->id, 'location_access' => WorkspaceMember::ALL_LOCATIONS]);

        return $user;
    }

    public function test_a_lead_and_an_opportunity_name_the_campaign_they_came_from_kept_on_conversion(): void
    {
        $draft  = $this->campaign('Autumn Draft', false);
        $spring = $this->campaign('Spring Sale');
        $this->travel(1)->hours();
        $summer = $this->campaign('Summer Sale');
        $theirs = $this->campaign('Their Sale', true, $this->businessOf(User::factory()->create()));

        // The forms offer the business's that went out, the latest first.
        $offered = [['id' => $summer, 'name' => 'Summer Sale'], ['id' => $spring, 'name' => 'Spring Sale']];
        $this->assertSame($offered, $this->getJson('/api/v1/crm/leads/options')->json('data.campaigns'));
        $this->assertSame($offered, $this->getJson('/api/v1/crm/opportunities/options')->json('data.campaigns'));

        // One that never went out, another business's or none such: refused.
        foreach ([$draft, $theirs, 999] as $refused) {
            $this->lead('Rahim Uddin', ['marketing_campaign_id' => $refused])->assertUnprocessable()
                ->assertJsonValidationErrors(['marketing_campaign_id' => 'Choose one of your campaigns that went out.']);
        }
        $this->lead('Rahim Uddin', ['marketing_campaign_id' => 'spring'])->assertUnprocessable()->assertJsonValidationErrors(['marketing_campaign_id' => 'Choose one of the campaigns listed.']);

        // A lead from Spring Sale names it; converted, its opportunity does too.
        $lead = $this->lead('Rahim Uddin', ['marketing_campaign_id' => $spring])->assertCreated()->assertJsonPath('data.campaign', ['id' => $spring, 'name' => 'Spring Sale'])->json('data.id');
        $converted = $this->converted($lead, '1500');
        $this->getJson("/api/v1/crm/opportunities/{$converted}")->assertOk()->assertJsonPath('data.campaign', ['id' => $spring, 'name' => 'Spring Sale']);

        // An opportunity of its own: chosen, then taken off.
        $direct = $this->opportunity('Shelving', '800', ['marketing_campaign_id' => $summer]);
        $this->getJson("/api/v1/crm/opportunities/{$direct}")->assertJsonPath('data.campaign.name', 'Summer Sale');
        $form = ['name' => 'Shelving', 'contact_id' => $this->contact->id, 'expected_value' => '800', 'currency' => $this->business->base_currency, 'expected_close_date' => '2027-01-31'];
        $this->putJson("/api/v1/crm/opportunities/{$direct}", [...$form, 'marketing_campaign_id' => null])->assertOk()->assertJsonPath('data.campaign', null);
        $this->putJson("/api/v1/crm/opportunities/{$direct}", [...$form, 'marketing_campaign_id' => $summer])->assertOk()->assertJsonPath('data.campaign.name', 'Summer Sale');

        // Marketing off: none offered nor newly chosen - one named already stays.
        $this->postJson('/api/v1/apps/marketing/deactivate')->assertOk();
        $this->assertSame([], $this->getJson('/api/v1/crm/leads/options')->json('data.campaigns'));
        $this->lead('Karim Ali', ['marketing_campaign_id' => $summer])->assertUnprocessable()->assertJsonValidationErrors(['marketing_campaign_id']);
        $this->putJson("/api/v1/crm/opportunities/{$direct}", [...$form, 'name' => 'Shelving, two bays', 'marketing_campaign_id' => $summer])->assertOk()->assertJsonPath('data.campaign.name', 'Summer Sale');
    }

    public function test_campaign_to_opportunity_results(): void
    {
        $spring = $this->campaign('Spring Sale');
        $summer = $this->campaign('Summer Sale');
        $seller = $this->member(['crm.leads.view', 'crm.opportunities.view', 'contacts.view'], ['first_name' => 'Karim', 'last_name' => 'Ali']);
        $reason = $this->getJson('/api/v1/crm/opportunities/options')->json('data.lost_reasons.0.id');

        // Spring Sale: two leads, one converted and won. Summer Sale: Karim's lead, his open opportunity and a lost one. Others name none.
        $asha = $this->lead('Asha', ['marketing_campaign_id' => $spring])->assertCreated()->json('data.id');
        $this->lead('Bina', ['marketing_campaign_id' => $spring])->assertCreated();
        $this->lead('Cara', ['marketing_campaign_id' => $summer, 'owner_id' => $seller->id])->assertCreated();
        $this->lead('Dina')->assertCreated();
        $this->postJson('/api/v1/crm/opportunities/'.$this->converted($asha, '1000').'/win', ['closed_on' => '2026-11-18'])->assertOk();
        $this->opportunity('Summer racking', '500', ['marketing_campaign_id' => $summer, 'owner_id' => $seller->id]);
        $this->postJson('/api/v1/crm/opportunities/'.$this->opportunity('Summer shelving', '300', ['marketing_campaign_id' => $summer]).'/lose', ['closed_on' => '2026-11-18', 'lost_reason_id' => $reason])->assertOk();
        $this->postJson('/api/v1/crm/opportunities/'.$this->opportunity('Walk-in', '700').'/win', ['closed_on' => '2026-11-18'])->assertOk();

        // Listed in CRM's group.
        $entry = collect($this->getJson('/api/v1/reports')->assertOk()->json('data'))->firstWhere('key', 'campaign-opportunity-results');
        $this->assertSame(['Campaign-to-Opportunity Results', 'CRM', ['period', 'location', 'sales_team', 'owner']], [$entry['name'], $entry['category'], $entry['filters']]);

        // By campaign, the most won first: only the records naming one.
        $report = $this->getJson('/api/v1/reports/campaign-opportunity-results')->assertOk()->json('data');
        $this->assertSame(['group', 'leads', 'converted', 'opportunities', 'won', 'lost', 'rate', 'won_value', 'pipeline'], array_column($report['columns'], 'key'));
        $this->assertSame([
            ['group' => 'Spring Sale', 'leads' => 2, 'converted' => 1, 'opportunities' => 1, 'won' => 1, 'lost' => 0, 'rate' => '100.0', 'won_value' => '1000.00', 'pipeline' => '0.00', 'link' => null],
            ['group' => 'Summer Sale', 'leads' => 1, 'converted' => 0, 'opportunities' => 2, 'won' => 0, 'lost' => 1, 'rate' => '0.0', 'won_value' => '0.00', 'pipeline' => '500.00', 'link' => null],
        ], $report['rows']);
        $this->assertSame(['group' => 'Total', 'leads' => 3, 'converted' => 1, 'opportunities' => 3, 'won' => 1, 'lost' => 1, 'rate' => '50.0', 'won_value' => '1000.00', 'pipeline' => '500.00'], $report['totals']);

        // Karim's only, by the owner filter.
        $this->getJson('/api/v1/reports/campaign-opportunity-results?owner_id='.$seller->id)->assertOk()->assertJsonPath('data.rows', [
            ['group' => 'Summer Sale', 'leads' => 1, 'converted' => 0, 'opportunities' => 1, 'won' => 0, 'lost' => 0, 'rate' => null, 'won_value' => '0.00', 'pipeline' => '500.00', 'link' => null],
        ]);

        // Without the leads' view, their columns go; without View CRM Reports, the report.
        Sanctum::actingAs($this->member(['reports.view', 'crm.reports.view', 'crm.opportunities.view', 'crm.records.all']));
        $this->assertSame(['group', 'opportunities', 'won', 'lost', 'rate', 'won_value', 'pipeline'], array_column($this->getJson('/api/v1/reports/campaign-opportunity-results')->assertOk()->json('data.columns'), 'key'));
        Sanctum::actingAs($this->member(['reports.view', 'crm.opportunities.view', 'crm.records.all']));
        $this->assertNotContains('campaign-opportunity-results', array_column($this->getJson('/api/v1/reports')->assertOk()->json('data'), 'key'));
        $this->getJson('/api/v1/reports/campaign-opportunity-results')->assertNotFound();

        // Marketing off, it stays: its campaigns' records do.
        Sanctum::actingAs($this->user);
        $this->postJson('/api/v1/apps/marketing/deactivate')->assertOk();
        $this->getJson('/api/v1/reports/campaign-opportunity-results')->assertOk()->assertJsonCount(2, 'data.rows');
    }
}
