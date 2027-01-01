<?php

declare(strict_types=1);

namespace HolySheet\Reader;

use HolySheet\Reader\Format\DateInverter;
use HolySheet\Schema\DataValidations;
use HolySheet\Schema\MergedRegions;
use HolySheet\Workbook\Cell;
use HolySheet\Workbook\CellAddress;
use HolySheet\Workbook\CellComment;
use HolySheet\Workbook\CellFormat;
use HolySheet\Workbook\MergedRegion;
use HolySheet\Workbook\Sheet;
use HolySheet\Workbook\Workbook;

/**
 * A read `Workbook` -> the Holy Sheet schema array `describe()` returns.
 *
 * Shared by every reader (xlsx, ods) so the output shape cannot drift between
 * formats: key order, which empty things are dropped, and how a date-formatted
 * serial becomes an ISO string are decided here and only here. A reader's job
 * ends at the value objects.
 */
final class WorkbookSchema
{
    /** A file's hidden active tab falls back to the first visible sheet on read. */
    public static function visibleActiveSheet(array $sheets, ?int $active): ?int
    {
        if ($active === null || !isset($sheets[$active]) || $sheets[$active]->state === 'visible') {
            return $active;
        }
        foreach ($sheets as $i => $sheet) {
            if ($sheet->state === 'visible') {
                return $i;
            }
        }
        return $active;
    }

    /** @return array<string,mixed> */
    public static function fromWorkbook(Workbook $workbook): array
    {
        $schema = ['sheets' => []];
        foreach ($workbook->sheets as $sheet) {
            $schema['sheets'][] = self::sheetToSchema($sheet, $workbook->date1904);
        }
        // The sheet that opens, as an index into `sheets` and its name, so a
        // caller never has to assume it is the first. Write takes the name back.
        if ($workbook->activeSheet !== null && isset($workbook->sheets[$workbook->activeSheet])) {
            $schema['activeSheet'] = [
                'index' => $workbook->activeSheet,
                'name' => $workbook->sheets[$workbook->activeSheet]->name,
            ];
        }
        if ($workbook->definedNames !== []) {
            $schema['definedNames'] = $workbook->definedNames;
        }
        if ($workbook->meta !== []) {
            $schema['meta'] = $workbook->meta;
        }
        // Only templates say so; a document description is unchanged.
        if ($workbook->sourceKind === 'template') {
            $schema['sourceKind'] = 'template';
        }
        return $schema;
    }

    /** @return array<string,mixed> */
    private static function sheetToSchema(Sheet $sheet, bool $date1904 = false): array
    {
        $cells = [];
        // A bounded, per-sheet pool of exact plain records. PHP arrays use
        // copy-on-write, so editing one returned cell cannot edit another.
        $plain = [];
        foreach ($sheet->cells as $address => $cell) {
            if ($cell->format === null && $cell->formula === null && $cell->comment === null && $cell->cachedValue === null) {
                if ($cell->value === null) {
                    continue;
                }
                // Typed keys keep floats exact even when the app lowers
                // serialize_precision, including negative zero. Large strings
                // never enter the pool.
                $key = is_string($cell->value) && strlen($cell->value) > 128 ? null
                    : (is_float($cell->value) ? 'd:'.pack('d', $cell->value) : serialize($cell->value));
                if ($key !== null && (isset($plain[$key]) || count($plain) < 1024)) {
                    $cellSchema = $plain[$key] ??= ['value' => $cell->value];
                } else {
                    $cellSchema = ['value' => $cell->value];
                }
            } else {
                $cellSchema = self::cellToSchema($cell, $date1904);
            }
            // Drop wholly-empty cells.
            if ($cellSchema === null) continue;
            $cells[$address] = $cellSchema;
        }

        $out = [
            'name' => $sheet->name,
            'cells' => $cells,
        ];
        // A file may carry malformed refs. Return only merges the schema can write.
        $merges = array_values(array_filter($sheet->mergedRegions,
            static fn (MergedRegion $m): bool => MergedRegions::isAddress($m->start) && MergedRegions::isAddress($m->end)));
        if ($merges !== []) {
            $out['mergedRegions'] = array_map(
                fn (MergedRegion $m) => ['start' => $m->start, 'end' => $m->end],
                $merges,
            );
        }
        if ($sheet->columnWidths !== []) {
            $out['columnWidths'] = $sheet->columnWidths;
        }
        if ($sheet->frozenRows > 0) $out['frozenRows'] = $sheet->frozenRows;
        if ($sheet->frozenCols > 0) $out['frozenCols'] = $sheet->frozenCols;
        if ($sheet->rowHeights !== []) {
            // Whole pixels come back as integers: 24pt is the 32 that was written.
            $out['rowHeights'] = array_map(static fn (float $px) => floor($px) === $px ? (int) $px : $px, $sheet->rowHeights);
        }
        if ($sheet->print !== null) {
            $print = [];
            if ($sheet->print['orientation'] !== null) $print['orientation'] = $sheet->print['orientation'];
            if ($sheet->print['fitToWidth']) $print['fitToWidth'] = true;
            if ($sheet->print['fitToPage']) $print['fitToPage'] = true;
            if ($sheet->print['footer'] !== null) {
                $print['footer'] = array_filter($sheet->print['footer'], static fn (string $s) => $s !== '');
            }
            $out['print'] = $print;
        }
        if ($sheet->charts !== []) {
            $out['charts'] = array_map(static fn (array $c): array => self::chartToSchema($c, $sheet->name), $sheet->charts);
        }
        if ($sheet->dataValidations !== []) {
            $out['dataValidations'] = array_map(static fn (array $r): array => DataValidations::toSchema($r, $sheet->name), $sheet->dataValidations);
        }
        // Visibility: said only when something is hidden, so a plain workbook
        // describes exactly as it always has.
        if ($sheet->state !== 'visible') $out['state'] = $sheet->state;
        if ($sheet->hiddenRows !== []) $out['hiddenRows'] = $sheet->hiddenRows;
        if ($sheet->hiddenColumns !== []) $out['hiddenColumns'] = $sheet->hiddenColumns;
        if ($sheet->tables !== []) $out['tables'] = $sheet->tables;
        return $out;
    }

    /**
     * A normalised chart in the schema's own form: ranges as "B5:B7" on this
     * sheet ('Other'!B5:B7 elsewhere), the position as two cells, defaults left
     * out.
     *
     * @param  array<string, mixed>  $chart
     * @return array<string, mixed>
     */
    private static function chartToSchema(array $chart, string $sheetName): array
    {
        $out = ['type' => $chart['type']];
        if ($chart['title'] !== null) $out['title'] = $chart['title'];
        if ($chart['categories'] !== null) $out['categories'] = $chart['categories']->toSchema($sheetName);
        $out['series'] = array_map(static function (array $s) use ($sheetName): array {
            $series = [];
            if ($s['name'] !== null) $series['name'] = $s['name'];
            $series['values'] = $s['values']->toSchema($sheetName);
            if ($s['color'] !== null) $series['color'] = '#'.$s['color'];
            if (($s['points'] ?? []) !== []) {
                $series['points'] = array_map(static fn (array $p): array => ['index' => $p['index'], 'color' => '#'.$p['color']], $s['points']);
            }
            return $series;
        }, $chart['series']);
        $out['position'] = [
            'from' => CellAddress::letter($chart['from'][0]).($chart['from'][1] + 1),
            'to' => CellAddress::letter($chart['to'][0]).($chart['to'][1] + 1),
        ];
        if ($chart['dataLabels']) $out['dataLabels'] = true;
        if ($chart['legend'] !== null) $out['legend'] = $chart['legend'];
        if ($chart['format'] !== null) $out['format'] = $chart['format'];
        return $out;
    }

    /** @return array<string,mixed>|null */
    private static function cellToSchema(Cell $cell, bool $date1904 = false): ?array
    {
        $format = $cell->format;

        // Convert serial dates back to ISO strings when the format flags it as a
        // date. A formula's cached value is converted the same way: it is what
        // the cell displays, and as a bare serial it read as a number nobody
        // had written.
        $value = self::dateOrValue($cell->value, $format, $date1904);
        $cached = self::dateOrValue($cell->cachedValue, $format, $date1904);

        $out = ['value' => $value];
        if ($cell->formula !== null) $out['formula'] = $cell->formula;
        if ($cached !== null) $out['computedValue'] = $cached;
        if ($format !== null && !$format->isEmpty()) {
            $out['format'] = self::formatToArray($format);
        }
        if ($cell->comment !== null) {
            $out['comment'] = self::commentToArray($cell->comment);
        }

        // Strip null-only cells: { value: null } with no formula/format/comment is equivalent to absent.
        if ($out === ['value' => null]) return null;
        return $out;
    }

    private static function dateOrValue(string|int|float|bool|null $value, ?CellFormat $format, bool $date1904): string|int|float|bool|null
    {
        if ($format !== null && in_array($format->displayFormat, ['date', 'datetime'], true) && (is_int($value) || is_float($value))) {
            return DateInverter::valueOf($value, $format->displayFormat === 'datetime', $date1904) ?? $value;
        }

        return $value;
    }

    /** @return array<string,mixed> */
    private static function formatToArray(CellFormat $f): array
    {
        $out = [];
        if ($f->bold) $out['bold'] = true;
        if ($f->italic) $out['italic'] = true;
        if ($f->textAlign !== null) $out['textAlign'] = $f->textAlign;
        if ($f->displayFormat !== null) $out['displayFormat'] = $f->displayFormat;
        if ($f->decimals !== null) $out['decimals'] = $f->decimals;
        if ($f->color !== null) $out['color'] = $f->color;
        if ($f->backgroundColor !== null) $out['backgroundColor'] = $f->backgroundColor;
        if ($f->fontSize !== null) $out['fontSize'] = $f->fontSize;
        // A thin side reads back as the bare colour it always did; another style as {style, color}.
        foreach (['Top', 'Right', 'Bottom', 'Left'] as $side) {
            $color = $f->{'border'.$side};
            if ($color !== null) {
                $style = $f->{'border'.$side.'Style'};
                $out['border'.$side] = $style === null ? $color : ['style' => $style, 'color' => $color];
            }
        }
        if ($f->currency !== null) $out['currency'] = $f->currency;
        if ($f->formatCode !== null) $out['formatCode'] = $f->formatCode;
        if ($f->builtinFormat !== null) $out['builtinFormat'] = $f->builtinFormat;
        return $out;
    }

    /** @return array<string,mixed> */
    private static function commentToArray(CellComment $c): array
    {
        $out = ['text' => $c->text];
        if ($c->author !== null) $out['author'] = $c->author;
        if ($c->color !== null) $out['color'] = $c->color;
        return $out;
    }
}
