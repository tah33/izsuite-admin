<?php

namespace App\Services\Api\Transfer;

use App\Enums\Edition;
use App\Jobs\CheckImportRows;
use App\Jobs\RunImportRows;
use App\Models\User\Import;
use App\Models\User\ImportRow;
use App\Models\User\User;
use App\Models\User\Workspace;
use App\Repositories\User\ImportRepository;
use App\Repositories\User\UserRepository;
use App\Services\Shared\ActivityLogService;
use App\Services\Shared\WorkspaceAccess;
use App\Services\User\Apps\WorkspaceApps;
use App\Support\Authors;
use App\Support\Csv;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Importing contacts, items or (Doc 20 Phase F3) subscriptions' usage from
 * CSV (Doc 03 section 15), step by step:
 *
 *   start()   reads the file: its header, its rows, a guess at which column
 *             is which field
 *   map()     takes the user's matching and checks every row in the
 *             background (CheckImportRows): errors, and possible duplicates
 *             of the business's records and of the file's other rows
 *   run()     adds the rows that passed - and the duplicates the user chose
 *             to keep - in the background (RunImportRows), then sums up
 *
 * Nothing is added before run(), and no row with errors ever is. Rows are
 * checked and added as whoever started the import. Usage is imported under
 * Import Usage, while Subscriptions is on.
 *
 * Doc 21 Phase B4a: marketing contacts, while Marketing is on, are an
 * OptionedTransfer - options chosen with the columns, a preview of each
 * row, and rows that may go to a contact already.
 */
class ImportService
{
    /** Rows a job checks or adds before handing over to the next. */
    public const CHUNK = 250;

    /** The most columns a file may have. */
    private const MAX_COLUMNS = 100;

    public function __construct(
        protected ContactTransfer $contactTransfer,
        protected ItemTransfer $itemTransfer,
        protected CustomerUsageTransfer $usageTransfer,
        protected MarketingContactTransfer $marketingTransfer,
        protected ImportRepository $importRepository,
        protected UserRepository $userRepository,
        protected WorkspaceAccess $access,
    ) {}

    public function transfer(string $kind): Transfer
    {
        return match ($kind) {
            'contacts' => $this->contactTransfer,
            'items'    => $this->itemTransfer,
            'usage'     => $this->usageTransfer,
            'marketing' => $this->marketingTransfer,
        };
    }

    /** The kinds exported as well as imported - contacts and items. */
    public function exportable(string $kind): ExportableTransfer
    {
        return match ($kind) {
            'contacts' => $this->contactTransfer,
            'items'    => $this->itemTransfer,
        };
    }

    /** $kind's transfer for $workspace: refused while its app is off - usage, while Subscriptions is (Doc 20 Phase F3). */
    public function transferFor(Workspace $workspace, string $kind): Transfer
    {
        $this->ensureAppOn($workspace, $kind);

        return $this->transfer($kind);
    }

    /**
     * One of the business's imports, for someone who may import its kind -
     * as starting it needed (Doc 12 section 13). Another business's answers
     * like one that does not exist.
     */
    public function find(Workspace $workspace, int $id): Import
    {
        $import = $this->importRepository->findFor($workspace, $id)
            ?? abort(404, 'Import not found.');

        $this->access->authorize(Import::permissionFor($import->kind));
        $this->ensureAppOn($workspace, $import->kind);

        return $import;
    }

    /** Any business's import, for the jobs that work through one. */
    public function findById(int $id): ?Import
    {
        return $this->importRepository->find($id);
    }

    /** Marks import $id failed - a job's last word when it gives up. */
    public function markFailed(int $id, string $error): void
    {
        $this->importRepository->updateById($id, [
            'status' => Import::FAILED,
            'error'  => $error,
        ]);
    }

    /**
     * Reads an uploaded CSV of $kind: its header row, how many rows follow
     * (up to 5,000), and which column looks like which field.
     */
    public function start(Workspace $workspace, ?User $user, string $kind, UploadedFile $file): Import
    {
        $this->ensureAppOn($workspace, $kind);

        $path     = $file->store("imports/{$workspace->id}", Import::DISK);
        $absolute = Storage::disk(Import::DISK)->path($path);

        try {
            Csv::normalise($absolute);

            $headers = null;
            $count   = 0;

            foreach (Csv::rows($absolute, Csv::delimiter($absolute)) as [, $cells]) {
                if ($headers === null) {
                    $headers = $cells;

                    continue;
                }

                if (++$count > Import::MAX_ROWS) {
                    break;
                }
            }

            $problem = match (true) {
                $headers === null                    => 'This file is empty.',
                count($headers) > self::MAX_COLUMNS  => 'This file has more than '.self::MAX_COLUMNS.' columns. Keep the ones to import.',
                $count === 0                         => 'This file has a header row but no rows under it.',
                $count > Import::MAX_ROWS            => 'A file can hold up to '.number_format(Import::MAX_ROWS).' rows. Split this one and import each part.',
                default                              => null,
            };

            if ($problem) {
                throw ValidationException::withMessages(['file' => $problem]);
            }
        } catch (\Throwable $e) {
            Storage::disk(Import::DISK)->delete($path);

            throw $e;
        }

        // A column without a name gets one, so it can be matched.
        $headers = array_map(fn (string $header, int $index) => $header === '' ? 'Column '.($index + 1) : Str::limit($header, 100, ''), $headers, array_keys($headers));

        return $this->importRepository->create([
            'workspace_id' => $workspace->id,
            'user_id'      => $user?->id,
            'kind'         => $kind,
            'status'       => Import::MAPPING,
            'file_path'    => $path,
            'file_name'    => Str::limit(basename($file->getClientOriginalName()), 250, ''),
            'headers'      => $headers,
            'mapping'      => $this->guess($this->transfer($kind)->fields($workspace), $headers),
            'row_count'    => $count,
        ]);
    }

    /**
     * Takes the matching - field key => column number, or null for none -
     * and checks the rows again in the background. Every required field needs
     * a column, and a column can fill one field only. A kind with options
     * (Doc 21 Phase B4a) takes them too.
     */
    public function map(Import $import, array $mapping, array $options = []): Import
    {
        $this->ensureNotBusy($import);

        if (in_array($import->status, [Import::DONE, Import::FAILED], true)) {
            $this->refuse('This import is finished. Start a new one to import another file.');
        }

        $transfer = $this->transfer($import->kind);
        $fields   = $transfer->fields($import->workspace);
        $mapping  = array_intersect_key($mapping, $fields);
        $problems = [];

        foreach ($mapping as $key => $column) {
            if ($column !== null && ! array_key_exists((int) $column, $import->headers)) {
                $problems["mapping.{$key}"] = 'Choose one of the file\'s columns.';
            }
        }

        foreach (array_count_values(array_map('strval', array_filter($mapping, fn ($column) => $column !== null))) as $column => $times) {
            if ($times > 1) {
                $problems['mapping'] = "The column \"{$import->headers[(int) $column]}\" is matched to more than one field.";
            }
        }

        foreach ($fields as $key => $field) {
            if ($field['required'] && ($mapping[$key] ?? null) === null) {
                $problems["mapping.{$key}"] = "Match a column to {$field['label']}: every row needs it.";
            }
        }

        if ($transfer instanceof OptionedTransfer) {
            try {
                $options = $transfer->options($import->workspace, $options);
            } catch (ValidationException $e) {
                $problems = [...$problems, ...$e->errors()];
            }
        }

        if ($problems) {
            throw ValidationException::withMessages($problems);
        }

        DB::transaction(function () use ($import, $mapping, $fields, $transfer, $options) {
            $this->importRepository->deleteRows($import);
            $this->importRepository->update($import, [
                'mapping'   => array_map(fn ($column) => $column === null ? null : (int) $column, array_replace(array_fill_keys(array_keys($fields), null), $mapping)),
                'options'   => $transfer instanceof OptionedTransfer ? $options : null,
                'status'    => Import::CHECKING,
                'processed' => 0,
                'summary'   => null,
            ]);
        });

        CheckImportRows::dispatch($import->id)->afterCommit();

        return $this->importRepository->refresh($import);
    }

    /**
     * Checks the next rows from where the check got to - all of a chunk or
     * none, so a job tried again starts it afresh. True while more remain;
     * the last chunk also compares the file's rows with each other and sums
     * the check up.
     */
    public function checkNext(Import $import): bool
    {
        $transfer = $this->transfer($import->kind);

        // Checked as whoever started the import, as it is added (Doc 20 Phase F3: usage, at their locations) - the job has nobody signed in.
        $rows = Authors::as($import->user_id, fn () => $this->checkRows($import, $transfer));

        DB::transaction(function () use ($import, $rows) {
            if ($rows) {
                $this->importRepository->insertRows($rows);
            }

            $this->importRepository->update($import, ['processed' => $import->processed + count($rows)]);
        });

        if ($rows && $import->processed < $import->row_count) {
            return true;
        }

        $this->compareRows($import, $transfer);

        return false;
    }

    /** The next rows from where the check got to, checked - up to a chunk of them - as import rows to keep. */
    private function checkRows(Import $import, Transfer $transfer): array
    {
        $workspace = $import->workspace;
        $absolute  = Storage::disk(Import::DISK)->path($import->file_path);
        $rows      = [];
        $index     = -1;

        foreach (Csv::rows($absolute, Csv::delimiter($absolute)) as [$line, $cells]) {
            // The header, then the rows already checked.
            if ($index++ < $import->processed) {
                continue;
            }

            $values = [];

            foreach ($import->mapping as $key => $column) {
                if ($column !== null) {
                    $values[$key] = $cells[$column] ?? '';
                }
            }

            [$payload, $unreadable] = $transfer->payload($workspace, $values);

            if ($transfer instanceof OptionedTransfer) {
                $payload = $transfer->withOptions($import, $payload);
            }

            // A cell that cannot be read says so; the form's check says the
            // rest - keyed by field, as the Status column is "status".
            $errors = $unreadable + $transfer->errors($workspace, $payload);

            if (isset($errors['is_active'])) {
                $errors['status'] ??= $errors['is_active'];
                unset($errors['is_active']);
            }

            $rows[] = [
                'import_id'  => $import->id,
                'line'       => $line,
                'data'       => json_encode($payload),
                'errors'     => $errors ? json_encode($errors) : null,
                'duplicates' => ! $errors && ($duplicates = $transfer->duplicatesOf($workspace, $payload)) ? json_encode($duplicates) : null,
                'preview'    => ! $errors && $transfer instanceof OptionedTransfer ? json_encode($transfer->preview($workspace, $payload)) : null,
                'include'    => false,
            ];

            if (count($rows) === self::CHUNK) {
                break;
            }
        }

        return $rows;
    }

    /**
     * Adds the rows: those without errors or possible duplicates, and the
     * duplicates whose lines are in $include. Runs in the background.
     */
    public function run(Import $import, array $include): Import
    {
        $this->ensureNotBusy($import);

        if (in_array($import->status, [Import::DONE, Import::FAILED], true)) {
            $this->refuse('This import is finished. Start a new one to import another file.');
        }

        if ($import->status !== Import::READY) {
            $this->refuse('Check the file before adding its rows.');
        }

        DB::transaction(function () use ($import, $include) {
            $this->importRepository->includeDuplicates($import, array_map('intval', $include));
            $this->importRepository->update($import, ['status' => Import::IMPORTING, 'processed' => 0, 'result' => null]);
        });

        RunImportRows::dispatch($import->id)->afterCommit();

        return $this->importRepository->refresh($import);
    }

    /**
     * Adds the next rows not yet done, each in a transaction of its own with
     * its outcome - so a job tried again carries on where it stopped. True
     * while more remain; the last also sums up, logs once and lets the file
     * go.
     */
    public function runNext(Import $import): bool
    {
        $workspace = $import->workspace;
        $transfer  = $this->transfer($import->kind);
        $rows      = $this->importRepository->rowsToAdd($import, self::CHUNK);

        foreach ($rows as $row) {
            if ($row->errors || ($row->duplicates && ! $row->include)) {
                $this->importRepository->updateRow($row, ['outcome' => ImportRow::SKIPPED, 'message' => $row->errors ? 'It has errors.' : 'It may be a duplicate.']);

                continue;
            }

            try {
                // Added by whoever started the import (Doc 14 section 14.5): the job has nobody signed in.
                Authors::as($import->user_id, fn () => DB::transaction(function () use ($row, $transfer, $workspace) {
                    // Doc 21 Phase B4a: a kind whose rows may go to a record already says what became of each.
                    $added = $transfer instanceof OptionedTransfer
                        ? $transfer->add($workspace, $row->data)
                        : ['record' => $transfer->create($workspace, $row->data), 'outcome' => ImportRow::CREATED, 'message' => null];

                    $this->importRepository->updateRow($row, ['outcome' => $added['outcome'], 'record_id' => $added['record']->getKey(), 'message' => $added['message']]);
                }));
            } catch (\Throwable $e) {
                report($e);
                $this->importRepository->updateRow($row, ['outcome' => ImportRow::FAILED, 'message' => 'It could not be added - most likely something in it changed since the check. Add it from the form.']);
            }
        }

        $this->importRepository->update($import, ['processed' => $import->processed + $rows->count()]);

        if ($rows->count() === self::CHUNK && $this->importRepository->hasRowsToAdd($import)) {
            return true;
        }

        $this->finish($import, $transfer);

        return false;
    }

    /** @return LengthAwarePaginator<ImportRow> */
    public function rows(Import $import, string $show, int $perPage): LengthAwarePaginator
    {
        return $this->importRepository->paginateRows($import, $show, $perPage);
    }

    /** The first rows of the file, cell by cell, for matching its columns by what they hold. */
    public function samples(Import $import, int $count = 3): array
    {
        $absolute = Storage::disk(Import::DISK)->path($import->file_path);

        if (! is_file($absolute)) {
            return [];
        }

        $samples = [];

        foreach (Csv::rows($absolute, Csv::delimiter($absolute)) as $index => [, $cells]) {
            if ($index === 0) {
                continue;
            }

            $samples[] = array_map(fn (string $cell) => Str::limit($cell, 60), $cells);

            if (count($samples) === $count) {
                break;
            }
        }

        return $samples;
    }

    /** Drops an import that is not being worked on - its rows and its file. */
    public function discard(Import $import): void
    {
        $this->ensureNotBusy($import);

        $this->importRepository->delete($import);
    }

    /**
     * Within the file: a row whose unique key (a SKU, a barcode) an earlier
     * row has is an error; one an earlier row looks like is a possible
     * duplicate of it. Then the counts the check screen shows.
     */
    private function compareRows(Import $import, Transfer $transfer): void
    {
        $fields  = $transfer->fields($import->workspace);
        $uniques = [];
        $looks   = [];

        foreach ($this->importRepository->rows($import) as $row) {
            if ($row->errors) {
                continue;
            }

            $keys       = $transfer->keys($row->data);
            $errors     = [];
            $duplicates = $row->duplicates ?? [];

            foreach ($keys['unique'] as $field => $key) {
                if (isset($uniques[$key])) {
                    $errors[$field] = "Row {$uniques[$key]} of this file has the same ".($fields[$field]['label'] ?? $field).'.';
                } else {
                    $uniques[$key] = $row->line;
                }
            }

            $earlier = [];

            foreach ($keys['duplicates'] as $key) {
                $matched = str_replace('tax', 'tax_id', Str::before($key, ':'));

                if (isset($looks[$key])) {
                    $earlier[$looks[$key]][] = $matched;
                } else {
                    $looks[$key] = $row->line;
                }
            }

            foreach ($earlier as $line => $matchedOn) {
                $duplicates[] = ['row' => $line, 'matched_on' => array_values(array_unique($matchedOn))];
            }

            if ($errors) {
                $this->importRepository->updateRow($row, ['errors' => $errors, 'duplicates' => null]);
            } elseif ($duplicates !== ($row->duplicates ?? [])) {
                $this->importRepository->updateRow($row, ['duplicates' => $duplicates]);
            }
        }

        $this->importRepository->update($import, [
            'status'  => Import::READY,
            'summary' => [
                'rows' => $import->row_count,
                ...$this->importRepository->checkCounts($import),
            ],
        ]);
    }

    /** The import's result, its one log entry, and the end of its file. */
    private function finish(Import $import, Transfer $transfer): void
    {
        $count = fn (string $outcome) => $this->importRepository->countWithOutcome($import, $outcome);

        $this->importRepository->update($import, [
            'status' => Import::DONE,
            'result' => [
                'created' => $count(ImportRow::CREATED),
                // Doc 21 Phase B4a: rows that went to a record already.
                ...($transfer instanceof OptionedTransfer ? ['updated' => $count(ImportRow::UPDATED), 'unchanged' => $count(ImportRow::UNCHANGED)] : []),
                'skipped' => $count(ImportRow::SKIPPED),
                'failed'  => $count(ImportRow::FAILED),
            ],
        ]);

        $import->forgetFile();

        $added = $import->result['created'] + ($import->result['updated'] ?? 0);

        ActivityLogService::record(
            'created',
            "Imported {$added} ".Str::plural(Str::singular($transfer->plural()), $added).' from "'.Str::limit($import->file_name, 80).'"',
            $import->workspace,
            ['source' => 'api', 'import_id' => $import->id, ...$import->result, ...(isset($import->options['list_source']) ? ['list_source' => $import->options['list_source']] : [])],
            $this->userRepository->findById($import->user_id),
        );
    }

    /** Field key => column number, for every field whose label - or a word for it - heads a column. */
    private function guess(array $fields, array $headers): array
    {
        $fold    = fn (string $text) => (string) preg_replace('/[^a-z0-9]+/', '', mb_strtolower($text));
        $columns = [];

        foreach ($headers as $index => $header) {
            $columns[$fold($header)] ??= $index;
        }

        $mapping = [];
        $taken   = [];

        // Labels first, so "Billing City" takes its column before "city", an
        // alias of the same field, could lead another field to it.
        foreach ([true, false] as $byLabel) {
            foreach ($fields as $key => $field) {
                if (isset($mapping[$key])) {
                    continue;
                }

                foreach ($byLabel ? [$field['label']] : $field['aliases'] as $name) {
                    $column = $columns[$fold($name)] ?? null;

                    if ($column !== null && ! isset($taken[$column])) {
                        $mapping[$key] = $taken[$column] = $column;

                        break;
                    }
                }
            }
        }

        return array_replace(array_fill_keys(array_keys($fields), null), $mapping);
    }

    /** Doc 20 Phase F3: a kind of an app - usage, of Subscriptions - is imported only while the app is on. */
    private function ensureAppOn(Workspace $workspace, string $kind): void
    {
        $family = Import::appFor($kind);

        abort_if($family !== null && ! WorkspaceApps::for($workspace)->has($family, Edition::Lite), 403, 'This app is not turned on for your business.');
    }

    private function ensureNotBusy(Import $import): void
    {
        if ($import->isBusy()) {
            $this->refuse('This import is still working. Wait for it to finish.');
        }
    }

    private function refuse(string $message): never
    {
        throw new HttpResponseException(response()->json(['message' => $message], 409));
    }
}
