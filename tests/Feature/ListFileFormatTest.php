<?php

namespace Tests\Feature;

use App\Models\Shared\ActivityLog;
use App\Models\User\User;
use App\Services\User\Workspaces\SetUpNewWorkspace;
use App\Support\Xlsx;
use Carbon\Carbon;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MakesSalesDocuments;
use Tests\Concerns\OffersSalesLite;
use Tests\Concerns\ReadsWorkbooks;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * A list's export in the file format chosen for it (Doc 03 section 15): CSV
 * as before when none is, or an Excel workbook with the same rows, its dates
 * and amounts as dates and numbers.
 */
class ListFileFormatTest extends TestCase
{
    use MakesSalesDocuments;
    use OffersSalesLite;
    use ReadsWorkbooks;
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
    }

    public function test_contacts_and_items_come_as_excel_with_the_same_rows_as_csv(): void
    {
        $this->businessOf($this->user)->contacts()->create(['contact_type' => 'business', 'role' => 'customer', 'name' => '=1+1 Traders', 'phone' => '+880 1711-000000', 'notes' => "Line one\nLine two\x0B"]);

        $sheet = $this->workbook($this->get('/api/v1/contacts/export?search=1711-000000&format=xlsx')->assertOk()->assertDownload('contacts-2026-10-28.xlsx'));
        $row   = array_combine($sheet[0], array_pad($sheet[1], count($sheet[0]), ''));

        $this->assertCount(2, $sheet);
        // Text, never a formula, and without the apostrophe a CSV needs.
        $this->assertSame(['=1+1 Traders', '+880 1711-000000', "Line one\nLine two"], [$row['Name'], $row['Phone'], $row['Notes']]);

        $csv = str_getcsv(explode("\n", substr($this->get('/api/v1/contacts/export')->assertDownload('contacts-2026-10-28.csv')->streamedContent(), 3))[0], ',', '"', '');
        $this->assertSame($csv, $sheet[0]);

        $items = $this->workbook($this->get('/api/v1/items/export?format=xlsx')->assertOk()->assertDownload('items-2026-10-28.xlsx'));
        $this->assertContains('Sales Price', $items[0]);
        $this->assertGreaterThan(1, count($items));

        $this->assertSame('xlsx', ActivityLog::where('description', 'Exported 1 contact')->firstOrFail()->properties['filters']['format']);
        $this->getJson('/api/v1/contacts/export?format=pdf')->assertJsonValidationErrors('format');
    }

    public function test_documents_accounts_and_users_come_as_excel_with_dates_and_amounts_as_numbers(): void
    {
        $invoice = $this->issuedInvoice();
        $account = $this->account();
        $this->pay($invoice, $account, '100.00')->assertCreated();

        // 28 October 2026, as a spreadsheet counts days.
        $day   = '46323';
        $sales = $this->workbook($this->get('/api/v1/sales/invoices/export?format=xlsx')->assertOk()->assertDownload('invoices-2026-10-28.xlsx'));
        $row   = array_combine($sales[0], array_pad($sales[1], count($sales[0]), ''));
        $this->assertSame([$day, 'INV-00001', '335.50', '100.00', '235.50'], [$row['Date'], $row['Number'], $row['Total'], $row['Amount Paid'], $row['Balance Due']]);

        $documents = $this->workbook($this->get('/api/v1/documents/export?format=xlsx')->assertOk()->assertDownload('documents-2026-10-28.xlsx'));
        $this->assertSame(['Date', 'Number', 'Type'], array_slice($documents[0], 0, 3));
        $this->assertSame($day, $documents[1][0]);

        $history = $this->workbook($this->get("/api/v1/payment-accounts/{$account->id}/transactions/export?format=xlsx")->assertOk());
        $line    = array_combine($history[0], array_pad($history[1], count($history[0]), ''));
        $this->assertSame([$day, '100.00', '', '100.00'], [$line['Date'], $line['Money In'], $line['Money Out'], $line['Running Balance']]);

        $users = $this->workbook($this->get('/api/v1/members/export?format=xlsx')->assertOk()->assertDownload('users-2026-10-28.xlsx'));
        $this->assertSame($this->user->email, $users[1][1]);
        $this->getJson('/api/v1/members/export?format=doc')->assertJsonValidationErrors('format');
    }

    public function test_a_long_list_is_written_as_it_is_read(): void
    {
        $rows = (function () {
            for ($number = 1; $number <= 3000; $number++) {
                yield [$number === 3000 ? str_repeat('x', 40) : "Row {$number}"];
            }
        })();

        $path = Xlsx::file('Long list', [['key' => 0, 'label' => 'Name', 'type' => 'text']], $rows);
        $zip  = new \ZipArchive;
        $this->assertTrue($zip->open($path));
        $sheet = simplexml_load_string((string) $zip->getFromName('xl/worksheets/sheet1.xml'));
        $zip->close();
        unlink($path);

        $this->assertCount(3001, $sheet->sheetData->row);
        $this->assertSame('A3001', (string) $sheet->sheetData->row[3000]->c['r']);
        // Wide enough for the longest value, wherever it stands.
        $this->assertSame('42', (string) $sheet->cols->col['width']);
    }
}
