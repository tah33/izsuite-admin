<?php

namespace Tests\Feature;

use App\Services\Admin\Privacy\BusinessExportTables;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Doc 21 Phase J5b: a business's data export (Doc 15 section 15.24) leaves no
 * table of its records out unsaid. A new table fails here until it is in a
 * file of the export, or listed as left out with why.
 */
class BusinessExportTablesTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_table_of_a_business_is_in_its_export_or_left_out_for_a_reason(): void
    {
        $own    = array_values(BusinessExportTables::OWN);
        $known  = [...$own, ...array_column(BusinessExportTables::CHILDREN, 0), ...array_keys(BusinessExportTables::LEFT_OUT)];
        $tables = array_column(Schema::getTables(), 'name');
        $theirs = array_values(array_filter($tables, fn (string $table) => $table !== 'users' && Schema::hasColumn($table, 'workspace_id')));

        // The tables under them: those a foreign key ties to one, though they do not say whose they are.
        $under = array_values(array_filter(array_diff($tables, $theirs, ['users', 'workspaces']), fn (string $table) => array_intersect(array_column(Schema::getForeignKeys($table), 'foreign_table'), $theirs) !== []));

        $this->assertSame([], array_values(array_diff([...$theirs, ...$under], $known)), 'In no file of the export, nor said to be left out.');
        $this->assertSame([], array_values(array_diff($known, [...$theirs, ...$under])), 'Listed, but no table of a business.');
        $this->assertSame([], array_keys(array_filter(array_count_values($known), fn (int $times) => $times > 1)), 'Listed twice.');
        $this->assertSame([], array_values(array_diff($own, $theirs)), 'Listed as the business\'s own, but without a workspace_id.');
    }

    public function test_each_file_can_be_read_from_its_table(): void
    {
        foreach (BusinessExportTables::OWN as $file => $table) {
            $this->assertTrue(Schema::hasColumns($table, ['id', 'workspace_id']), "{$file}: {$table} is read by workspace_id, in order of id.");
        }

        foreach (BusinessExportTables::CHILDREN as $file => $child) {
            $this->assertTrue(Schema::hasColumns($child[0], [$child[1], ...($child[3] ?? ['id'])]), "{$file}: {$child[0]} is read by {$child[1]}.");
            $this->assertTrue(Schema::hasColumns($child[2], ['id', 'workspace_id']), "{$file}: {$child[2]}, its parent, says whose it is.");
        }

        foreach (BusinessExportTables::SECRETS as $table => $columns) {
            $this->assertTrue(Schema::hasColumns($table, $columns), "{$table}'s secrets are its columns.");
        }

        // No two files of one name.
        $this->assertSame([], array_intersect_key(BusinessExportTables::OWN, BusinessExportTables::CHILDREN));
    }
}
