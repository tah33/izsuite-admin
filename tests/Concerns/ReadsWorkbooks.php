<?php

namespace Tests\Concerns;

use Illuminate\Testing\TestResponse;
use ZipArchive;

/** Reads a downloaded Excel workbook as a test wants it: its one sheet's rows. */
trait ReadsWorkbooks
{
    /** @return list<list<string>> each row's cells: text as it is, an amount or a date as the number the file holds for it */
    protected function workbook(TestResponse $response): array
    {
        $this->assertSame('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $response->headers->get('Content-Type'));

        $path = (string) tempnam(sys_get_temp_dir(), 'test');
        file_put_contents($path, $response->streamedContent());

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        $sheet = simplexml_load_string((string) $zip->getFromName('xl/worksheets/sheet1.xml'));
        $zip->close();
        unlink($path);

        $rows = [];

        foreach ($sheet->sheetData->row as $row) {
            $cells = [];

            foreach ($row->c as $cell) {
                // "C5" is the third column: an empty cell is left out of the file.
                $column = array_reduce(str_split((string) preg_replace('/\d/', '', (string) $cell['r'])), fn (int $sum, string $letter) => $sum * 26 + ord($letter) - 64, 0) - 1;

                $cells[$column] = isset($cell->is) ? (string) $cell->is->t : (string) $cell->v;
            }

            $rows[] = array_replace(array_fill(0, max(array_keys($cells ?: [0])) + 1, ''), $cells);
        }

        return $rows;
    }
}
