<?php

namespace App\Services\Api\Transfer;

use App\Models\User\Workspace;
use App\Services\Shared\ActivityLogService;
use App\Support\Csv;
use App\Support\ListFile;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Exporting contacts or items to CSV or Excel (Doc 03 section 15, Doc 04
 * section 17): the records the list shows with its filters and search, in its
 * order, with the columns of an import - so a CSV can be imported again.
 * Written as it is read, so an export of thousands is never held whole. Every
 * export is logged, with its filters.
 */
class ExportService
{
    public function __construct(
        protected ImportService $importService,
    ) {}

    public function download(Workspace $workspace, string $kind, array $filters): StreamedResponse
    {
        $transfer = $this->importService->exportable($kind);
        $columns  = $transfer->exportColumns($workspace);
        $count    = $transfer->exportCount($workspace, $filters);

        ActivityLogService::record('exported', "Exported {$count} ".Str::plural(Str::singular($transfer->plural()), $count), $workspace, [
            'source'  => 'api',
            'filters' => array_filter($filters, fn ($value) => $value !== null && $value !== ''),
        ]);

        $rows = (function () use ($transfer, $workspace, $filters, $columns) {
            foreach ($transfer->exportRecords($workspace, $filters) as $record) {
                yield array_map(fn (callable $value) => $value($record), array_values($columns));
            }
        })();

        return ListFile::download($filters['format'] ?? null, "{$transfer->plural()}-".now()->format('Y-m-d'), array_keys($columns), $rows, $transfer->exportTypes());
    }

    /** An empty file to fill in: the import's columns, and one example row. */
    public function template(Workspace $workspace, string $kind): StreamedResponse
    {
        $transfer = $this->importService->transferFor($workspace, $kind);
        $fields   = $transfer->fields($workspace);
        $example  = $transfer->example();

        return Csv::download(
            "{$kind}-import-template.csv",
            array_column($fields, 'label'),
            [array_map(fn (string $key) => $example[$key] ?? '', array_keys($fields))],
        );
    }
}
