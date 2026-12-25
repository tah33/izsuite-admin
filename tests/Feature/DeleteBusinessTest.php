<?php

namespace Tests\Feature;

use App\Models\Frontend\Application;
use App\Models\Shared\ActivityLog;
use App\Models\User\Import;
use App\Models\User\User;
use App\Repositories\User\WorkspaceRepository;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\FillsEveryTable;
use Tests\TestCase;

/**
 * Deleting a business deletes all it has, whichever apps it used. Many of its
 * records are held in place by others - a location by its registers, a
 * customer by its orders - so that nobody deletes them alone; the business
 * itself goes nevertheless.
 */
class DeleteBusinessTest extends TestCase
{
    use FillsEveryTable, RefreshDatabase;

    /** What izSuite keeps, no longer tied to a business: its log, legal holds once released, requests about its data and support cases. */
    private const KEPT = ['activity_logs', 'legal_holds', 'privacy_requests', 'ticket_messages', 'tickets'];

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        Storage::fake('public');
        Storage::fake(Import::DISK);

        Application::create(['name' => 'Sales Lite', 'family_key' => 'sales', 'edition' => 'lite', 'is_active' => true]);
        $this->owner = User::factory()->create();
        Sanctum::actingAs($this->owner);
    }

    /** A business with a row in every table, a logo and an import waiting to be matched: both stored under $name. */
    private function business(string $name): array
    {
        Storage::disk('public')->put("{$name}/logo.png", 'logo');
        Storage::disk(Import::DISK)->put("{$name}/contacts.csv", 'Name');

        return $this->businessWithEverything($this->owner, [
            'workspaces'      => ['name' => $name],
            'workspace_files' => ['disk' => 'public', 'path' => "{$name}/logo.png"],
            'imports'         => ['file_path' => "{$name}/contacts.csv"],
            'legal_holds'     => ['released_at' => '2026-01-02 00:00:00'],
        ]);
    }

    public function test_it_goes_with_a_row_in_every_table_and_another_keeps_its_own(): void
    {
        $leaving = $this->business('leaving');
        $staying = $this->business('staying');
        $this->assertGreaterThan(200, count($leaving));

        $this->deleteJson("/api/v1/workspaces/{$leaving['workspaces']['id']}")->assertOk()->assertExactJson(['message' => 'Workspace deleted successfully.']);

        $this->assertSame(self::KEPT, $this->stillThere($leaving));
        $this->assertDatabaseHas('activity_logs', [...$leaving['activity_logs'], 'workspace_id' => null]);
        $this->assertCount(count($staying), $this->stillThere($staying));

        // Its files with it: a logo, and a file that waited to be imported.
        Storage::disk('public')->assertMissing('leaving/logo.png')->assertExists('staying/logo.png');
        Storage::disk(Import::DISK)->assertMissing('leaving/contacts.csv')->assertExists('staying/contacts.csv');
    }

    /**
     * MySQL looks at a link the moment a deletion reaches the row it points
     * at; SQLite, which the tests run on, mostly waits for the end. So the
     * deletion is walked through here, table by table: at no step may a row
     * still be there that holds on to one that goes.
     */
    public function test_no_record_holds_on_to_one_that_goes_before_it(): void
    {
        $gone = [];
        $held = [];

        foreach ([...WorkspaceRepository::GOES_FIRST, 'workspaces'] as $table) {
            $going = $this->goingWith($table);

            foreach ($this->links() as ['from' => $from, 'column' => $column, 'to' => $to, 'rule' => $rule]) {
                if (in_array($to, $going, true) && ! in_array($rule, ['cascade', 'set null'], true) && ! in_array($from, $gone, true)) {
                    $held[] = "{$from}.{$column} holds on to {$to} when {$table} goes";
                }
            }

            $gone = [...$gone, ...$this->goingWith($table, whole: true)];
        }

        $this->assertSame([], $held, 'On MySQL a business could not be deleted: add the table that holds on to WorkspaceRepository::GOES_FIRST, before what it holds on to.');
    }

    public function test_it_stays_whole_when_something_goes_wrong(): void
    {
        $business = $this->business('leaving');
        ActivityLog::creating(fn () => throw new \RuntimeException('No room for the log.'));

        $this->deleteJson("/api/v1/workspaces/{$business['workspaces']['id']}")->assertStatus(500);

        $this->assertCount(count($business), $this->stillThere($business));
        Storage::disk('public')->assertExists('leaving/logo.png');
        Storage::disk(Import::DISK)->assertExists('leaving/contacts.csv');
    }

    /** The tables that lose rows with $table's, its own among them; $whole, only those that surely lose all of the business's. */
    private function goingWith(string $table, bool $whole = false): array
    {
        $going = [$table];

        do {
            $more = array_unique(array_column(array_filter($this->links(), fn (array $link) => $link['rule'] === 'cascade'
                && in_array($link['to'], $going, true) && ! in_array($link['from'], $going, true)
                && ! ($whole && $this->columnsOf($link['from'])[$link['column']]['nullable'])), 'from'));
            $going = [...$going, ...$more];
        } while ($more);

        return $going;
    }
}
