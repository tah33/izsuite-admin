<?php

namespace Tests\Concerns;

use App\Models\User\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A business with a row in every table a business can have one in, each
 * pointing at the others wherever it can - so that whatever ties a business's
 * records together is there. It is read from the schema: a new table joins by
 * itself. A column that takes only certain words goes in FIXED.
 */
trait FillsEveryTable
{
    /** table => column => the value it gets: these take only certain ones. */
    private const FIXED = [
        'business_settings' => ['stock_accounting_method' => 'fifo'],
    ];

    /** @var list<array{from: string, column: string, to: string, rule: string}>|null every foreign key there is */
    private ?array $links = null;

    /** Columns by table, as they are read. */
    private array $columns = [];

    /** How many values are given out: each its own, so none meets a unique index. */
    private int $given = 0;

    /**
     * Its rows: table => the columns that find its row. $fields, by table, are
     * the values that matter to the test.
     */
    protected function businessWithEverything(User $owner, array $fields = []): array
    {
        $rows = [];

        foreach ($this->tablesOfABusiness() as $table) {
            $this->fill($table, $rows, $owner, $fields);
        }

        // Now each row is there, the links that may be empty are filled in too.
        foreach ($rows as $table => $key) {
            $filled = [];

            foreach ($this->linksOf($table) as $column => $to) {
                if ($this->columnsOf($table)[$column]['nullable'] && ! isset($fields[$table][$column])) {
                    $filled[$column] = $this->idIn($to, $rows, $owner, $fields);
                }
            }

            if ($filled) {
                DB::table($table)->where($key)->update($filled);
            }
        }

        return $rows;
    }

    /** The tables among $rows whose row is still there. */
    protected function stillThere(array $rows): array
    {
        $there = array_keys(array_filter($rows, fn (array $key, string $table) => DB::table($table)->where($key)->exists(), ARRAY_FILTER_USE_BOTH));
        sort($there);

        return $there;
    }

    /** The business, and every table tied to it: by its own workspace_id, or by the record it is under. */
    protected function tablesOfABusiness(): array
    {
        $tables = ['workspaces'];

        do {
            $more   = array_unique(array_column(array_filter($this->links(), fn (array $link) => in_array($link['to'], $tables, true) && ! in_array($link['from'], [...$tables, 'users'], true)), 'from'));
            $tables = [...$tables, ...$more];
        } while ($more);

        return $tables;
    }

    /** Every foreign key: what it is from, what it is to, and what it does when that is deleted. */
    protected function links(): array
    {
        return $this->links ??= collect(Schema::getTableListing(Schema::getCurrentSchemaName(), schemaQualified: false))
            ->flatMap(fn (string $table) => collect(Schema::getForeignKeys($table))->map(fn (array $key) => [
                'from'   => $table,
                'column' => $key['columns'][0],
                'to'     => $key['foreign_table'],
                'rule'   => $key['on_delete'],
            ]))->all();
    }

    /** $table's columns, each by its name. */
    protected function columnsOf(string $table): array
    {
        return $this->columns[$table] ??= array_column(Schema::getColumns($table), null, 'name');
    }

    /** @return array<string, string> $table's columns that point at another: column => the table */
    private function linksOf(string $table): array
    {
        return array_column(array_filter($this->links(), fn (array $link) => $link['from'] === $table), 'to', 'column');
    }

    /** Gives the business a row in $table, and first in each table that row cannot be without. */
    private function fill(string $table, array &$rows, User $owner, array $fields): array
    {
        if (isset($rows[$table])) {
            return $rows[$table];
        }

        $links = $this->linksOf($table);
        $row   = $fields[$table] ?? [];

        foreach ($this->columnsOf($table) as $name => $column) {
            if (isset($row[$name]) || $column['nullable'] || $column['auto_increment'] || (! isset($links[$name]) && $column['default'] !== null)) {
                continue;
            }

            $row[$name] = isset($links[$name]) ? $this->idIn($links[$name], $rows, $owner, $fields) : $this->valueFor($table, $column);
        }

        // A table without an id only links two records: its row is found by them.
        return $rows[$table] = isset($this->columnsOf($table)['id'])
            ? ['id' => DB::table($table)->insertGetId($row)]
            : tap(array_intersect_key($row, $links), fn () => DB::table($table)->insert($row));
    }

    /** What points at $table gets: the owner, the business's own row in it, or - a table every business shares - its first. */
    private function idIn(string $table, array &$rows, User $owner, array $fields): ?int
    {
        return match (true) {
            $table === 'users'                                 => $owner->id,
            in_array($table, $this->tablesOfABusiness(), true) => $this->fill($table, $rows, $owner, $fields)['id'],
            default                                            => DB::table($table)->min('id'),
        };
    }

    private function valueFor(string $table, array $column): string|int
    {
        $number = ++$this->given;
        $length = preg_match('/\((\d+)/', $column['type'], $found) ? (int) $found[1] : 255;

        return self::FIXED[$table][$column['name']] ?? match (true) {
            in_array($column['type_name'], ['tinyint', 'decimal', 'numeric'], true) => 1,
            str_contains($column['type_name'], 'int')                               => $number,
            $column['type_name'] === 'date'                                         => '2026-01-01',
            in_array($column['type_name'], ['datetime', 'timestamp'], true)         => '2026-01-01 00:00:00',
            $column['type_name'] === 'json'                                         => '[]',
            default                                                                 => substr("x{$number}", 0, $length),
        };
    }
}
