<?php

namespace App\Support;

use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A list's export in the file format chosen for it (Doc 03 section 15): CSV,
 * or an Excel workbook, where dates and amounts are dates and numbers. Both
 * hold the same rows under the same headings, written as they are read.
 */
final class ListFile
{
    public const CSV = 'csv';

    public const EXCEL = 'xlsx';

    public const FORMATS = [self::CSV, self::EXCEL];

    /**
     * @param  string|null  $format  one of FORMATS; CSV when none was chosen
     * @param  string  $name  the file's, without its ending
     * @param  list<string>  $headings
     * @param  iterable<list<mixed>>  $rows
     * @param  array<string, string>  $types  the headings over dates ("date") and amounts ("money"); the rest is text
     */
    public static function download(?string $format, string $name, array $headings, iterable $rows, array $types = []): StreamedResponse
    {
        if ($format !== self::EXCEL) {
            return Csv::download("{$name}.csv", $headings, $rows);
        }

        $columns = array_map(fn (string $heading, int $index) => [
            'key'   => $index,
            'label' => $heading,
            'type'  => $types[$heading] ?? 'text',
        ], $headings, array_keys($headings));

        // Made before the answer starts, so a workbook that fails is an error and never half a file.
        $path = Xlsx::file($name, $columns, $rows);

        return response()->streamDownload(function () use ($path) {
            readfile($path);
            unlink($path);
        }, "{$name}.xlsx", ['Content-Type' => Xlsx::MIME]);
    }
}
