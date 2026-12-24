<?php

namespace Tests\Feature;

use App\Models\Shared\ActivityLog;
use App\Models\User\SalesDocument;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Services\Documents\DocumentRenderer;
use App\Services\User\Workspaces\SetUpNewWorkspace;
use App\Support\Permissions;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\MakesSalesDocuments;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * The sales lists' Export (Doc 08 section 23, Doc 16 section 16.27): each
 * kind's list as a CSV file, with its search and filters, for a role that
 * holds the permission of its own - and a revised quotation's version on its
 * document (Doc 08 section 12).
 */
class SalesDataExportTest extends TestCase
{
    use MakesSalesDocuments;
    use OffersSalesLite;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private User $user;

    private Workspace $business;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        $this->offerSalesLite();

        $this->travelTo(Carbon::parse('2026-10-28 10:00:00', 'UTC'));
        $this->user     = $this->signIn();
        $this->business = $this->businessOf($this->user);
        app(SetUpNewWorkspace::class)->addRoles($this->business, $this->user, 'api');
        $this->setUpSales();
    }

    /** @return list<string> the file's lines, without the mark a spreadsheet reads it by */
    private function csv(string $path): array
    {
        return array_values(array_filter(explode("\n", preg_replace('/^\x{FEFF}/u', '', $this->get("/api/v1/sales/{$path}")->assertOk()->streamedContent()))));
    }

    public function test_each_list_is_exported_as_it_is_filtered_and_the_export_logged(): void
    {
        $invoice = $this->issuedInvoice();
        $this->pay($invoice, $this->account(), '100.00')->assertCreated();
        $this->draft('invoices');
        $quote = $this->draft('quotations');
        $this->postJson("/api/v1/sales/quotations/{$quote}/send")->assertOk();

        $all = $this->csv('invoices/export');
        $this->assertCount(3, $all);
        $this->assertSame('Date,Number,Customer,Reference,Status,"Payment Status",Overdue,"Due Date",Currency,Total,"Amount Paid","Balance Due",Location', $all[0]);

        $issued = $this->csv('invoices/export?status=issued&payment_status=outstanding');
        $this->assertCount(2, $issued);
        $this->assertStringContainsString(',INV-00001,', $issued[1]);
        $this->assertStringContainsString(',Issued,"Partially Paid",,', $issued[1]);
        $this->assertStringContainsString(',USD,335.50,100.00,235.50,', $issued[1]);

        // One customer's alone (Doc 08 section 6).
        $this->assertCount(3, $this->csv("invoices/export?contact_id={$this->customer->id}"));
        $this->assertCount(1, $this->csv('invoices/export?contact_id=999999'));

        $quotes = $this->csv('quotations/export');
        $this->assertSame('Date,Number,Revision,Customer,Reference,Status,Expires,Currency,Total,Location', $quotes[0]);
        $this->assertStringContainsString(',QUO-00001,,', $quotes[1]);

        $this->assertStringStartsWith('Date,Number,Invoice,Customer,Reference,Status,"Credit Status",Currency,Total,"Credit Left"', $this->csv('credit-notes/export')[0]);

        $this->assertSame(['Exported credit notes', 'Exported invoices', 'Exported quotations'], ActivityLog::where('action', 'exported')->distinct()->orderBy('description')->pluck('description')->all());
        $this->getJson('/api/v1/sales/invoices/export?status=nonsense')->assertUnprocessable();
    }

    public function test_exporting_takes_its_own_permission_and_the_kinds_view(): void
    {
        $this->issuedInvoice();

        $as = function (array $permissions) {
            $member = User::factory()->create();
            $role   = $this->business->roles()->create(['name' => 'Role '.$member->id, 'permissions' => Permissions::expand($permissions)]);
            $this->business->members()->create(['user_id' => $member->id, 'role_id' => $role->id, 'name' => $member->name, 'email' => $member->email]);
            Sanctum::actingAs($member);

            return $this->pick($this->business);
        };

        $viewer = $as(['sales.invoices.view', 'sales.values.view', 'documents.export']);
        $this->getJson('/api/v1/sales/invoices', $viewer)->assertOk();
        $this->getJson('/api/v1/sales/invoices/export', $viewer)->assertForbidden();

        $exporter = $as(['sales.invoices.view', 'sales.data.export']);
        $this->get('/api/v1/sales/invoices/export', $exporter)->assertOk();
        $this->getJson('/api/v1/sales/quotations/export', $exporter)->assertForbidden();

        // It writes down amounts, so it brings their View with it.
        $this->assertSame(['sales.values.view'], Permissions::requires('sales.data.export'));
        $this->assertContains('sales.data.export', $this->business->roles()->where('name', 'Manager')->sole()->permissions);
        $this->assertNotContains('sales.data.export', $this->business->roles()->where('name', 'Sales User')->sole()->permissions);
    }

    public function test_a_role_that_exported_sales_documents_keeps_doing_so(): void
    {
        $make = fn (string $name, array $permissions) => $this->business->roles()->create(['name' => $name, 'permissions' => $permissions]);
        $kept = $make('Exports Documents', ['documents.view', 'documents.export', 'sales.values.view', 'sales.invoices.view']);
        $none = $make('No Amounts', ['documents.view', 'documents.export', 'sales.invoices.view']);
        $buys = $make('Buys Only', ['documents.view', 'documents.export', 'sales.values.view', 'purchases.purchases.view']);

        $migration = require database_path('migrations/2025_01_01_000341_add_sales_export_permission_to_roles.php');
        $migration->up();
        $migration->up();

        $holds = fn ($role) => array_count_values($role->fresh()->permissions)['sales.data.export'] ?? 0;
        $this->assertSame([1, 0, 0], [$holds($kept), $holds($none), $holds($buys)]);

        $migration->down();
        $this->assertSame(['documents.view', 'documents.export', 'sales.values.view', 'sales.invoices.view'], $kept->fresh()->permissions);
    }

    public function test_a_revised_quotation_says_which_version_it_is_and_since_when(): void
    {
        $quote = $this->draft('quotations');
        $this->postJson("/api/v1/sales/quotations/{$quote}/send")->assertOk();

        $html = fn () => preg_replace('/\s+/', ' ', app(DocumentRenderer::class)->sales($this->business->fresh(), SalesDocument::findOrFail($quote))->html);
        $this->assertStringNotContainsString('Revision', $html());

        // Late in the evening in Dhaka it is the next day already.
        $this->business->businessSetting()->updateOrCreate([], [
            'user_id' => $this->user->id, 'business_name' => 'Rahman Shop', 'language' => 'en', 'country' => 'BD', 'state' => 'Dhaka', 'email' => 'hello@rahman.test',
            'city'    => 'Dhaka', 'zip_code' => '1207', 'address_line_1' => 'Road 1', 'timezone' => 'Asia/Dhaka', 'stock_accounting_method' => 'fifo',
        ]);
        $this->travelTo(Carbon::parse('2026-10-30 20:00:00', 'UTC'));
        $this->putJson("/api/v1/sales/quotations/{$quote}", $this->invoice(['expiry_date' => '2026-11-30', 'notes' => 'A better price']))->assertOk()->assertJsonPath('data.revision', 1);

        $this->assertStringContainsString('Revision 1, 31 Oct 2026', $html());
    }
}
