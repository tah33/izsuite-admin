<?php

namespace Tests\Feature;

use App\Models\Frontend\Application;
use App\Models\User\Location;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Models\User\WorkspaceMember;
use App\Support\LocationUses;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\FillsEveryTable;
use Tests\Concerns\SignsIntoBusinesses;
use Tests\TestCase;

/**
 * What keeps a location from being deleted (Doc 12 section 19): any record
 * made at it, any setting that names it, and a user it is the only one of.
 * The tables are read from the database, so a new kind of record is either
 * looked in or fails here.
 */
class LocationDeletionTest extends TestCase
{
    use FillsEveryTable;
    use RefreshDatabase;
    use SignsIntoBusinesses;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
        Application::create(['name' => 'Sales Lite', 'family_key' => 'sales', 'edition' => 'lite', 'is_active' => true]);
        $this->owner = User::factory()->create();
        Sanctum::actingAs($this->owner);
    }

    public function test_every_table_with_a_location_is_looked_in_or_goes_with_it(): void
    {
        $known = [...LocationUses::tables(), ...LocationUses::GO_WITH_IT];
        $named = array_unique([
            ...array_column(array_filter($this->links(), fn (array $link) => $link['to'] === 'locations'), 'from'),
            ...array_filter(Schema::getTableListing(Schema::getCurrentSchemaName(), schemaQualified: false), fn (string $table) => isset($this->columnsOf($table)['location_id'])),
        ]);

        sort($known);
        sort($named);

        $this->assertSame($named, $known, 'Add a new table with a location to LocationUses: among the records or the settings that keep it, or what goes with it.');

        foreach (LocationUses::tables() as $table) {
            $this->assertArrayHasKey('location_id', $this->columnsOf($table), "{$table} has no location_id to look in.");
        }
    }

    public function test_each_record_and_setting_at_a_location_keeps_it_until_none_is_left(): void
    {
        $rows     = $this->businessWithEverything($this->owner, [
            'workspaces'  => ['name' => 'Uddin Traders'],
            'locations'   => ['name' => 'Port Depot'],
            'legal_holds' => ['released_at' => '2026-01-02 00:00:00'],
        ]);
        $business = Workspace::findOrFail($rows['workspaces']['id']);
        $id       = $rows['locations']['id'];
        $other    = $business->locations()->create(['user_id' => $this->owner->id, 'name' => 'Main', 'code' => 'MAIN', 'is_primary' => true]);
        $delete   = fn () => $this->deleteJson("/api/v1/locations/{$id}", [], $this->pick($business));

        foreach (LocationUses::tables() as $table) {
            $delete()->assertConflict()->assertJsonPath('message', LocationUses::refusal($table));
            DB::table($table)->where('location_id', $id)->update(['location_id' => $other->id]);
        }

        // CRM pipelines keep theirs in a list.
        DB::table('crm_pipelines')->where('workspace_id', $business->id)->update(['location_ids' => json_encode([$other->id, $id])]);
        $delete()->assertConflict()->assertJsonPath('message', 'CRM pipelines are limited to this location. Take it off them first.');
        DB::table('crm_pipelines')->where('workspace_id', $business->id)->update(['location_ids' => json_encode([$other->id])]);

        $delete()->assertOk()->assertExactJson(['message' => 'Location deleted successfully.']);
        $this->assertNull(Location::find($id));
        // Pickup there went with it; the rest is where it was moved to.
        $this->assertDatabaseMissing('pickup_points', $rows['pickup_points']);
        $this->assertDatabaseHas('sales_documents', [...$rows['sales_documents'], 'location_id' => $other->id]);
    }

    public function test_the_only_location_of_a_user_is_not_deleted(): void
    {
        $business = $this->businessOf($this->owner);
        $place    = fn (string $name, bool $primary = false) => $business->locations()->create(['user_id' => $this->owner->id, 'name' => $name, 'code' => strtoupper(substr($name, 0, 3)), 'is_primary' => $primary]);
        $main     = $place('Main', primary: true);
        $port     = $place('Port Depot');
        $role     = $business->roles()->create(['name' => 'Storekeeper', 'permissions' => []])->id;
        $rahim    = $business->members()->create(['user_id' => User::factory()->create()->id, 'role_id' => $role, 'name' => 'Rahim Uddin', 'location_access' => WorkspaceMember::SELECTED_LOCATIONS, 'default_location_id' => $port->id]);
        $rahim->locations()->sync([$port->id]);

        $this->deleteJson("/api/v1/locations/{$port->id}")->assertConflict()->assertJsonPath('message', 'Rahim Uddin has no other location. Give them another one first.');

        // One who has left keeps nothing open; one with another location has that.
        $rahim->update(['status' => WorkspaceMember::REMOVED]);
        $karim = $business->members()->create(['user_id' => User::factory()->create()->id, 'role_id' => $role, 'name' => 'Karim Ali', 'location_access' => WorkspaceMember::SELECTED_LOCATIONS, 'default_location_id' => $port->id]);
        $karim->locations()->sync([$port->id, $main->id]);

        $this->deleteJson("/api/v1/locations/{$port->id}")->assertOk();
        $this->assertSame([$main->id], $karim->locations()->pluck('locations.id')->all());
        $this->assertNull($karim->fresh()->default_location_id);
    }
}
