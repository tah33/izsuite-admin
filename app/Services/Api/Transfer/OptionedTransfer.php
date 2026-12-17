<?php

namespace App\Services\Api\Transfer;

use App\Models\User\Import;
use App\Models\User\Workspace;
use Illuminate\Validation\ValidationException;

/**
 * Doc 21 Phase B4a: a kind of import - marketing contacts - with options of
 * its own, chosen with the columns, that every row is checked and added
 * with; a preview of what adding each checked row would do; and rows that
 * may go to a record the business has already, so a row's outcome is its
 * own to say (see ImportRow).
 */
interface OptionedTransfer extends Transfer
{
    /** What the options are chosen from, for the page that matches the columns. */
    public function choices(Workspace $workspace): array;

    /**
     * $options checked: what the import keeps.
     *
     * @throws ValidationException keyed "options.{key}"
     */
    public function options(Workspace $workspace, array $options): array;

    /** A row's payload with $import's options, before it is checked. */
    public function withOptions(Import $import, array $payload): array;

    /** What adding a checked payload would do, for the review. */
    public function preview(Workspace $workspace, array $payload): array;

    /**
     * Adds a checked payload: the record it made or went to, its outcome
     * (an ImportRow constant) and what the row's message should say.
     *
     * @return array{record: \Illuminate\Database\Eloquent\Model, outcome: string, message: ?string}
     */
    public function add(Workspace $workspace, array $payload): array;
}
