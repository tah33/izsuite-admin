<?php

namespace App\Services\Admin\Privacy;

use App\Models\User\Workspace;
use App\Repositories\Admin\BusinessExportRepository;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\LazyCollection;
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

/**
 * A business's data as a ZIP of CSV files (Doc 15 section 15.24 - Phase
 * G1), one file for each kind of record, with a README saying what each is.
 * The first row of each names its columns. Secrets - passwords, tokens, keys
 * - are left out, and so are the stored files themselves, which files.csv
 * lists. Which tables go in is BusinessExportTables's to say. Kept on the
 * private disk until the request's export expires.
 */
class BusinessDataExport
{
    /** Where the exports are kept, on the private disk. */
    public const DIRECTORY = 'privacy-exports';

    /** Columns never exported, by a part of their name; BusinessExportTables::SECRETS names the others. */
    private const SECRET = '/password|secret|token|credential|remember|hash/i';

    public function __construct(
        private BusinessExportRepository $rows,
    ) {}

    /**
     * Builds $workspace's export, named after $name, on the private disk.
     *
     * @return array{path: string, size: int, files: int}
     */
    public function build(Workspace $workspace, string $name): array
    {
        $disk = Storage::disk('local');
        $path = self::DIRECTORY.'/'.$name.'-'.Str::random(24).'.zip';
        $disk->makeDirectory(self::DIRECTORY);

        $zip   = new ZipArchive;
        $temps = [];

        if ($zip->open($disk->path($path), ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException("The export's file could not be made at {$path}.");
        }

        try {
            foreach ($this->sources($workspace) as $file => [$columns, $rows]) {
                $temps[] = $temp = $this->csv($columns, $rows);
                $zip->addFile($temp, "{$file}.csv");
            }

            $zip->addFromString('README.txt', $this->readme($workspace));
            $zip->close();
        } finally {
            array_map('unlink', array_filter($temps, 'is_file'));
        }

        return ['path' => $path, 'size' => $disk->size($path), 'files' => count($temps)];
    }

    /** @return iterable<string, array{0: list<string>, 1: LazyCollection}> file => [columns, rows] */
    private function sources(Workspace $workspace): iterable
    {
        yield 'members' => [['id', 'first_name', 'last_name', 'email', 'phone', 'role', 'status', 'created_at'], $this->rows->members($workspace->id)];

        foreach (BusinessExportTables::OWN as $file => $table) {
            yield $file => [$this->columns($table), $this->rows->ownRows($table, $workspace->id)];
        }

        foreach (BusinessExportTables::CHILDREN as $file => $child) {
            [$table, $foreignKey, $parent] = $child;

            yield $file => [$this->columns($table), $this->rows->childRows($table, $foreignKey, $parent, $workspace->id, $child[3] ?? ['id'])];
        }
    }

    /** @return list<string> $table's columns, without its secrets */
    private function columns(string $table): array
    {
        $secrets = BusinessExportTables::SECRETS[$table] ?? [];

        return array_values(array_filter($this->rows->columns($table), fn (string $column) => ! preg_match(self::SECRET, $column) && ! in_array($column, $secrets, true)));
    }

    /** $rows as a CSV file, $columns first: its temporary path. */
    private function csv(array $columns, LazyCollection $rows): string
    {
        $temp   = tempnam(sys_get_temp_dir(), 'izs-export-');
        $handle = fopen($temp, 'w');

        fputcsv($handle, $columns, escape: '');

        foreach ($rows as $row) {
            $row = (array) $row;
            fputcsv($handle, array_map(fn (string $column) => $row[$column] ?? null, $columns), escape: '');
        }

        fclose($handle);

        return $temp;
    }

    private function readme(Workspace $workspace): string
    {
        return implode("\n", [
            "izSuite data export of {$workspace->name} ({$workspace->businessId()})",
            'Made on '.now()->format('j F Y \a\t H:i').' UTC.',
            '',
            'Each CSV file holds one kind of record; its first row names the columns.',
            'Dates and times are in UTC. Amounts are as kept, without currency symbols.',
            'Files kept with the business - its logo, attachments - are listed in files.csv but not included.',
            "Passwords, keys, links and gift cards' codes are never exported.",
            '',
        ]);
    }
}
