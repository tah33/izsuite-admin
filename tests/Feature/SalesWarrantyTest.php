<?php

namespace Tests\Feature;

use App\Models\Shared\ActivityLog;
use App\Models\User\User;
use App\Services\User\Workspaces\SetUpNewWorkspace;
use App\Support\Permissions;
use Carbon\Carbon;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\MakesSalesDocuments;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * A warranty on an invoice (Doc 04 section 15): its length, when it starts
 * and its terms, as the item had them when the invoice was issued - and the
 * day it is activated, where its item leaves that to be entered.
 */
class SalesWarrantyTest extends TestCase
{
    use MakesSalesDocuments;
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->offerSalesLite();

        $this->user = $this->signIn();
        $this->travelTo(Carbon::parse('2026-10-28 10:00:00', 'UTC'));
        app(SetUpNewWorkspace::class)->addRoles($this->businessOf($this->user), $this->user, 'api');
        $this->setUpSales();

        Http::preventStrayRequests();
        Http::fake(['*/forms/chromium/convert/html' => fn () => Http::response('%PDF-1.7 fake', 200, ['Content-Type' => 'application/pdf'])]);
    }

    /** An issued invoice of one chair with $warranty, and its line. @return array{0: int, 1: int} */
    private function sold(array $warranty): array
    {
        $this->chair->update(['warranty_available' => true, 'warranty_period' => 12, 'warranty_unit' => 'months', ...$warranty]);

        $id = $this->issuedInvoice(['lines' => [['item_id' => $this->chair->id, 'name' => 'Office Chair', 'quantity' => '1', 'unit_price' => '100.00']]]);

        return [$id, $this->getJson("/api/v1/sales/invoices/{$id}")->json('data.lines.0.id')];
    }

    private function start(array $sold, ?string $date, array $fields = []): TestResponse
    {
        return $this->putJson("/api/v1/sales/invoices/{$sold[0]}/lines/{$sold[1]}/warranty", ['activated_on' => $date, ...$fields]);
    }

    /** The words of the invoice's PDF, as they were last sent to be drawn. */
    private function pdf(int $id): string
    {
        $this->get("/api/v1/sales/invoices/{$id}/pdf", ['Accept' => 'application/json'])->assertOk();

        return html_entity_decode(strip_tags((string) Http::recorded()->map(fn (array $pair) => $pair[0])->last(fn (Request $request) => true)->body()));
    }

    public function test_an_invoice_says_when_a_warranty_starts_and_its_terms(): void
    {
        [$id] = $this->sold(['warranty_start_rule' => 'invoice_date', 'warranty_terms' => 'Frame and gas lift only.']);

        // The item changed afterwards: what was sold stays as it was.
        $this->chair->update(['warranty_period' => 6, 'warranty_terms' => 'None.']);

        $pdf = $this->pdf($id);
        $this->assertStringContainsString('Warranty: 12 months from the invoice date', $pdf);
        $this->assertStringContainsString('Warranty terms: Frame and gas lift only.', $pdf);

        [$other] = $this->sold(['warranty_period' => 1, 'warranty_unit' => 'years', 'warranty_start_rule' => 'delivery_date', 'warranty_terms' => null]);
        $pdf     = $this->pdf($other);
        $this->assertStringContainsString('Warranty: 1 year from the delivery date', $pdf);
        $this->assertStringNotContainsString('Warranty terms', $pdf);
    }

    public function test_a_warranty_started_by_hand_takes_the_day_it_was_activated(): void
    {
        $sold = $this->sold(['warranty_start_rule' => 'manual_activation']);
        $this->assertContains('start_warranty', $this->getJson("/api/v1/sales/invoices/{$sold[0]}")->json('data.actions'));
        $this->assertStringContainsString('Warranty: 12 months from the day it is activated', $this->pdf($sold[0]));

        $this->start($sold, '2026-10-27')->assertJsonValidationErrors(['activated_on' => 'A warranty cannot start before its invoice, dated 2026-10-28.']);
        $this->start($sold, 'soon')->assertJsonValidationErrors('activated_on');

        $this->start($sold, '2026-11-02')->assertOk()
            ->assertJsonPath('message', 'Activation date saved.')
            ->assertJsonPath('data.lines.0.warranty.activated_on', '2026-11-02')
            ->assertJsonPath('data.lines.0.warranty.period', 12);
        $this->assertStringContainsString('Warranty: 12 months from 02 Nov 2026', $this->pdf($sold[0]));
        $this->assertTrue(ActivityLog::where('description', 'Set the warranty of Office Chair on invoice INV-00001 to start on 2026-11-02')->exists());

        $this->start($sold, null)->assertOk()->assertJsonPath('message', 'Activation date removed.');
        $this->assertStringContainsString('from the day it is activated', $this->pdf($sold[0]));
    }

    public function test_only_an_issued_invoice_s_own_hand_started_warranty_takes_a_day(): void
    {
        $byInvoice = $this->sold(['warranty_start_rule' => 'invoice_date']);
        $this->assertNotContains('start_warranty', $this->getJson("/api/v1/sales/invoices/{$byInvoice[0]}")->json('data.actions'));
        $this->start($byInvoice, '2026-11-02')->assertConflict();

        $byHand = $this->sold(['warranty_start_rule' => 'manual_activation']);
        $this->start([$byHand[0], $byInvoice[1]], '2026-11-02')->assertNotFound();

        $draft = $this->draft('invoices', ['lines' => [['item_id' => $this->chair->id, 'name' => 'Office Chair', 'quantity' => '1', 'unit_price' => '100.00']]]);
        $line  = $this->getJson("/api/v1/sales/invoices/{$draft}")->json('data.lines.0.id');
        $this->start([$draft, $line], '2026-11-02')->assertConflict()->assertJsonPath('message', 'A warranty starts once its invoice is issued.');

        $business = $this->businessOf($this->user);
        $member   = User::factory()->create();
        $role     = $business->roles()->create(['name' => 'Viewer', 'permissions' => Permissions::expand(['sales.invoices.view'])]);
        $business->members()->create(['user_id' => $member->id, 'role_id' => $role->id, 'name' => $member->name, 'email' => $member->email]);
        Sanctum::actingAs($member);
        $this->withHeaders($this->pick($business));
        $this->start($byHand, '2026-11-02')->assertForbidden();
    }

    public function test_each_component_of_a_combo_has_its_own_start(): void
    {
        $business = $this->businessOf($this->user);
        $part     = fn (string $name, string $rule) => $business->items()->create(['type' => 'physical', 'usage' => 'both', 'name' => $name, 'sale_price' => '10', 'warranty_available' => true, 'warranty_period' => 6, 'warranty_unit' => 'months', 'warranty_start_rule' => $rule]);
        $combo    = $business->items()->create(['type' => 'combo', 'usage' => 'sell', 'name' => 'Desk Set', 'combo_pricing' => 'fixed', 'sale_price' => '20']);
        $combo->components()->createMany([
            ['component_id' => $part('Desk', 'invoice_date')->id, 'quantity' => 1, 'position' => 1],
            ['component_id' => $part('Lamp', 'manual_activation')->id, 'quantity' => 1, 'position' => 2],
        ]);

        $id   = $this->issuedInvoice(['lines' => [['item_id' => $combo->id, 'name' => 'Desk Set', 'quantity' => '1', 'unit_price' => '20.00']]]);
        $line = $this->getJson("/api/v1/sales/invoices/{$id}")->json('data.lines.0.id');

        $this->start([$id, $line], '2026-11-02', ['part' => 0])->assertConflict();
        $this->start([$id, $line], '2026-11-02', ['part' => 5])->assertConflict();
        $this->start([$id, $line], '2026-11-02', ['part' => 1])->assertOk()
            ->assertJsonPath('data.lines.0.warranty.1.activated_on', '2026-11-02')
            ->assertJsonMissingPath('data.lines.0.warranty.0.activated_on');

        $pdf = $this->pdf($id);
        $this->assertStringContainsString('Warranty: Desk, 6 months from the invoice date', $pdf);
        $this->assertStringContainsString('Warranty: Lamp, 6 months from 02 Nov 2026', $pdf);
    }
}
