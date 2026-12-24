<?php

namespace App\Support;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use XMLWriter;
use ZipArchive;

/**
 * An Excel workbook of one sheet (Doc 07 section 4: Export Excel), written
 * from a report's columns and rows: a bold header row that stays in view,
 * money and numbers as numbers, dates as dates and the rest as text - never
 * a formula, so opening one runs nothing. Made with PHP's own zip and XML
 * writer, without a spreadsheet library.
 */
final class Xlsx
{
    public const MIME = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    /** The styles a cell takes, as styles.xml lists them. */
    private const PLAIN = 0;

    private const BOLD = 1;

    private const DATE = 2;

    private const MONEY = 3;

    private const BOLD_MONEY = 4;

    private const CONTENT_TYPES = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        .'<Default Extension="xml" ContentType="application/xml"/>'
        .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
        .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
        .'</Types>';

    private const ROOT_RELS = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
        .'</Relationships>';

    private const WORKBOOK_RELS = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
        .'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
        .'</Relationships>';

    /** Plain, bold, a date (28 Oct 2026), money (1,234.50) and bold money - in that order. */
    private const STYLES = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        .'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        .'<numFmts count="1"><numFmt numFmtId="164" formatCode="d mmm yyyy"/></numFmts>'
        .'<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
        .'<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
        .'<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
        .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        .'<cellXfs count="5">'
        .'<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
        .'<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
        .'<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
        .'<xf numFmtId="4" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
        .'<xf numFmtId="4" fontId="1" fillId="0" borderId="0" xfId="0" applyNumberFormat="1" applyFont="1"/>'
        .'</cellXfs>'
        .'<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
        .'</styleSheet>';

    /**
     * The workbook's bytes: one sheet named after $title, $columns' labels
     * over $rows - the last of them bold when it holds the $totals.
     *
     * @param  list<array{key: string|int, label: string, type: string}>  $columns
     * @param  iterable<array<string|int, mixed>>  $rows
     */
    public static function make(string $title, array $columns, iterable $rows, bool $totals = false): string
    {
        $path  = self::file($title, $columns, $rows, $totals);
        $bytes = (string) file_get_contents($path);

        unlink($path);

        return $bytes;
    }

    /**
     * The same workbook as a temporary file, which is the caller's to remove.
     * Its rows are written as they come, so a list of thousands is never held
     * whole.
     */
    public static function file(string $title, array $columns, iterable $rows, bool $totals = false): string
    {
        $path  = (string) tempnam(sys_get_temp_dir(), 'xlsx');
        $sheet = self::sheet(array_values($columns), $rows, $totals);
        $zip   = new ZipArchive;

        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('The workbook could not be made.');
        }

        $zip->addFromString('[Content_Types].xml', self::CONTENT_TYPES);
        $zip->addFromString('_rels/.rels', self::ROOT_RELS);
        $zip->addFromString('xl/workbook.xml', self::workbook($title));
        $zip->addFromString('xl/_rels/workbook.xml.rels', self::WORKBOOK_RELS);
        $zip->addFromString('xl/styles.xml', self::STYLES);
        $zip->addFile($sheet, 'xl/worksheets/sheet1.xml');
        $zip->close();

        // The sheet is read as the workbook is closed, so it goes only now.
        unlink($sheet);

        return $path;
    }

    /** A sheet name may hold none of \ / ? * [ ] : nor start or end with an apostrophe, and has 31 characters at most. */
    private static function workbook(string $title): string
    {
        $name = mb_substr(trim(str_replace(['\\', '/', '?', '*', '[', ']', ':'], ' ', $title), " '"), 0, 31) ?: 'Report';

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<sheets><sheet name="'.htmlspecialchars($name, ENT_XML1 | ENT_QUOTES, 'UTF-8').'" sheetId="1" r:id="rId1"/></sheets>'
            .'</workbook>';
    }

    /** The sheet as a temporary file: its rows are written first, to know how wide each column is, and then follow the columns. */
    private static function sheet(array $columns, iterable $rows, bool $totals): string
    {
        [$body, $widths] = self::rows($columns, $rows, $totals);

        $xml = new XMLWriter;

        $xml->openMemory();
        $xml->startDocument('1.0', 'UTF-8', 'yes');
        $xml->startElement('worksheet');
        $xml->writeAttribute('xmlns', 'http://schemas.openxmlformats.org/spreadsheetml/2006/main');

        // The header row stays in view as the rows scroll.
        $xml->startElement('sheetViews');
        $xml->startElement('sheetView');
        $xml->writeAttribute('workbookViewId', '0');
        $xml->startElement('pane');
        $xml->writeAttribute('ySplit', '1');
        $xml->writeAttribute('topLeftCell', 'A2');
        $xml->writeAttribute('activePane', 'bottomLeft');
        $xml->writeAttribute('state', 'frozen');
        $xml->endElement();
        $xml->endElement();
        $xml->endElement();

        $xml->startElement('cols');

        foreach (array_keys($columns) as $index) {
            $xml->startElement('col');
            $xml->writeAttribute('min', (string) ($index + 1));
            $xml->writeAttribute('max', (string) ($index + 1));
            $xml->writeAttribute('width', (string) $widths[$index]);
            $xml->writeAttribute('customWidth', '1');
            $xml->endElement();
        }

        $xml->endElement();
        $xml->startElement('sheetData');

        self::row($xml, 1, array_map(fn (array $column) => [$column['label'], false, self::BOLD], $columns));

        $path = (string) tempnam(sys_get_temp_dir(), 'xlsx');
        $out  = fopen($path, 'w');
        $in   = fopen($body, 'r');

        fwrite($out, $xml->outputMemory());
        stream_copy_to_stream($in, $out);
        fclose($in);
        unlink($body);

        $xml->endElement();
        $xml->endElement();
        $xml->endDocument();

        fwrite($out, $xml->outputMemory());
        fclose($out);

        return $path;
    }

    /** @return array{0: string, 1: list<int>} $rows written to a temporary file, from the sheet's second row on, and each column's width */
    private static function rows(array $columns, iterable $rows, bool $totals): array
    {
        $path   = (string) tempnam(sys_get_temp_dir(), 'xlsx');
        $out    = fopen($path, 'w');
        $xml    = new XMLWriter;
        $widths = array_map(fn (array $column) => mb_strlen($column['label']), $columns);
        $number = 1;

        $xml->openMemory();

        $write = function (array $row, bool $bold) use ($columns, $xml, $out, &$widths, &$number) {
            self::row($xml, ++$number, array_map(fn (array $column) => self::cell($row[$column['key']] ?? null, $column['type'], $bold), $columns));

            foreach ($columns as $index => $column) {
                $widths[$index] = max($widths[$index], mb_strlen((string) ($row[$column['key']] ?? '')));
            }

            fwrite($out, $xml->flush());
        };

        // One row behind, as only the end tells which row is the last.
        $held = null;

        foreach ($rows as $row) {
            if ($held !== null) {
                $write($held, false);
            }

            $held = $row;
        }

        if ($held !== null) {
            $write($held, $totals);
        }

        fclose($out);

        // Wide enough for the column's label and its longest value, within reason.
        return [$path, array_map(fn (int $longest) => min(max($longest + 2, 8), 50), $widths)];
    }

    /** @param  list<array{0: ?string, 1: bool, 2: int}>  $cells  each cell's value, whether it is a number, and its style */
    private static function row(XMLWriter $xml, int $number, array $cells): void
    {
        $xml->startElement('row');
        $xml->writeAttribute('r', (string) $number);

        foreach ($cells as $index => [$value, $numeric, $style]) {
            if ($value === null || $value === '') {
                continue;
            }

            $xml->startElement('c');
            $xml->writeAttribute('r', self::column($index).$number);

            if ($style !== self::PLAIN) {
                $xml->writeAttribute('s', (string) $style);
            }

            if ($numeric) {
                $xml->writeElement('v', $value);
            } else {
                $xml->writeAttribute('t', 'inlineStr');
                $xml->startElement('is');
                $xml->startElement('t');
                $xml->writeAttribute('xml:space', 'preserve');
                $xml->text(self::text($value));
                $xml->endElement();
                $xml->endElement();
            }

            $xml->endElement();
        }

        $xml->endElement();
    }

    /** @return array{0: ?string, 1: bool, 2: int} a report's value as a cell: a number, a day as a spreadsheet counts it, or text */
    private static function cell(mixed $value, string $type, bool $bold): array
    {
        if ($value === null || $value === '') {
            return [null, false, self::PLAIN];
        }

        $text = is_bool($value) ? ($value ? 'Yes' : 'No') : (string) $value;

        return match (true) {
            $type === 'money' && is_numeric($text)                                => [$text, true, $bold ? self::BOLD_MONEY : self::MONEY],
            in_array($type, ['number', 'percent'], true) && is_numeric($text)     => [$text, true, $bold ? self::BOLD : self::PLAIN],
            $type === 'date' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $text) === 1 => [(string) self::serial($text), true, self::DATE],
            default                                                                => [$text, false, $bold ? self::BOLD : self::PLAIN],
        };
    }

    /** Text as a cell can hold it: without the control characters a workbook may not have, and 32,767 characters at most. */
    private static function text(string $value): string
    {
        return mb_substr((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $value), 0, 32767);
    }

    /** Days since 30 Dec 1899 - how a spreadsheet counts a date. */
    private static function serial(string $date): int
    {
        $utc = new DateTimeZone('UTC');

        return (int) (new DateTimeImmutable('1899-12-30', $utc))->diff(new DateTimeImmutable($date, $utc))->days;
    }

    /** "A" for the first column, "AA" for the 27th. */
    private static function column(int $index): string
    {
        $name = '';

        for ($number = $index + 1; $number > 0; $number = intdiv($number - 1, 26)) {
            $name = chr(65 + ($number - 1) % 26).$name;
        }

        return $name;
    }
}
