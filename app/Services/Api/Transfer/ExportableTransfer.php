<?php

namespace App\Services\Api\Transfer;

use App\Models\User\Workspace;
use Illuminate\Support\LazyCollection;

/**
 * A kind of record that is exported as well as imported - contacts
 * and items (Doc 03 section 15, Doc 04 section 17) - with the columns of its
 * import, so an exported file imports again with every column matched.
 * Usage (Doc 20 Phase F3) is only imported: the Usage page is its list.
 */
interface ExportableTransfer extends Transfer
{
    /** The export's columns: header => what a record shows there. */
    public function exportColumns(Workspace $workspace): array;

    /** Those of the export's headers that are over amounts or dates, for an Excel file: header => "money" or "date". */
    public function exportTypes(): array;

    /** How many records an export holds: those the list shows with $filters. */
    public function exportCount(Workspace $workspace, array $filters): int;

    /** The records an export holds: those the list shows with $filters, in its order. */
    public function exportRecords(Workspace $workspace, array $filters): LazyCollection;
}
