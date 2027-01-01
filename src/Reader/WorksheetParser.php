<?php

declare(strict_types=1);

namespace HolySheet\Reader;

use HolySheet\Archive\PartXml;
use HolySheet\Workbook\Cell;
use HolySheet\Workbook\CellAddress;
use HolySheet\Workbook\CellComment;
use HolySheet\Workbook\CellFormat;
use HolySheet\Workbook\MergedRegion;
use HolySheet\Workbook\Sheet;
use SimpleXMLElement;

/**
 * Parses one xl/worksheets/sheetN.xml → `Sheet` value object.
 *
 * Inputs:
 *   - $worksheetXml — the sheetN.xml content
 *   - $name         — sheet name from workbook.xml
 *   - $stylesIndex  — list<?CellFormat> indexed by xf id (from StylesParser)
 *   - $comments     — array<address,CellComment> from CommentsParser (or empty)
 */
final class WorksheetParser
{
    /**
     * @param  list<?CellFormat>  $stylesIndex
     * @param  array<string,CellComment>  $comments
     * @param  list<string>  $sharedStrings
     * @param  list<string>  $sheetNames  every sheet being read, for a list held on another one
     * @param  array<string,string>  $definedNames  what a name of this sheet's own means, by its lower-cased name
     * @param  array<string,string>  $workbookNames  the same for the whole workbook, where the sheet has no such name
     * @param  bool  $again  another sheet was read from this same part, so that these cells are copies
     */
    public static function parse(string $worksheetXml, string $name, array $stylesIndex, array $comments = [], array $sharedStrings = [], ?ReadLimits $limits = null, array $sheetNames = [], array $definedNames = [], bool $date1904 = false, array $workbookNames = [], bool $again = false): Sheet
    {
        // Counted while streaming, BEFORE the parse builds the tree: a limit
        // checked on the parsed part would come after libxml spent the memory.
        $limits?->worksheetPart($worksheetXml, $again);
        $cells = [];
        // Small parts keep the existing fast path. Large parts retain only a
        // bounded cell batch and their metadata, never a whole row or sheet tree.
        $large = strlen($worksheetXml) > 16 * 1024 * 1024;
        $xml = $large ? PartXml::worksheet($worksheetXml, static function (SimpleXMLElement $batch) use (&$cells, $stylesIndex, $comments, $sharedStrings, $limits): void {
            foreach (self::parseCells($batch, $stylesIndex, $comments, $sharedStrings, $limits) as $address => $cell) {
                $cells[$address] = $cell;
            }
        }) : PartXml::simple($worksheetXml);
        if ($xml === false) {
            return new Sheet(name: $name);
        }

        if (! $large) {
            $cells = self::parseCells($xml, $stylesIndex, $comments, $sharedStrings, $limits);
        }
        $merges = self::parseMerges($xml);
        $metadataLimits = $limits ?? ReadLimits::from();
        $columnWidths = self::parseColumnWidths($xml, $metadataLimits);
        [$frozenRows, $frozenCols] = self::parseFrozen($xml);

        $sheet = new Sheet(
            name: $name,
            cells: $cells,
            mergedRegions: $merges,
            columnWidths: $columnWidths,
            frozenRows: $frozenRows,
            frozenCols: $frozenCols,
            rowHeights: self::parseRowHeights($xml, $metadataLimits, $again),
            print: self::parsePrint($xml),
        );

        // Hidden rows and columns, clamped to what the sheet occupies: "hide
        // every column from D on" is one <col> element for 16381 columns that
        // hold nothing, and listing them would carry no information.
        [$maxRow, $maxCol] = $sheet->extent();

        return $sheet->with([
            'hiddenRows' => self::parseHiddenRows($xml, $maxRow, $metadataLimits, $again),
            'hiddenColumns' => self::parseHiddenColumns($xml, $maxCol, $metadataLimits),
            'dataValidations' => DataValidationsParser::parse($xml, $name, $sheetNames ?: [$name], $definedNames, $date1904, $limits, $workbookNames),
        ]);
    }

    /** @return list<int>  1-based, ascending */
    private static function parseHiddenRows(SimpleXMLElement $xml, int $maxRow, ReadLimits $limits, bool $again): array
    {
        $out = [];
        if (!isset($xml->sheetData) || !$xml->sheetData->row) {
            return $out;
        }
        foreach ($xml->sheetData->row as $row) {
            $r = (int) $row['r'];
            if ($r > 0 && $r <= $maxRow && in_array((string) $row['hidden'], ['1', 'true'], true)) {
                if ($again && !isset($out[$r])) $limits->repeatedCells(1);
                $out[$r] = $r;
            }
        }
        ksort($out);

        return array_values($out);
    }

    /** @return list<int>  0-based, ascending */
    private static function parseHiddenColumns(SimpleXMLElement $xml, int $maxCol, ReadLimits $limits): array
    {
        $ranges = [];
        if (!isset($xml->cols) || !$xml->cols->col) {
            return [];
        }
        foreach ($xml->cols->col as $col) {
            if (!in_array((string) $col['hidden'], ['1', 'true'], true)) {
                continue;
            }
            $min = max(1, (int) $col['min']);
            $max = min((int) $col['max'], $maxCol + 1);
            if ($min <= $max) $ranges[] = [$min, $max];
        }

        // Each column once, however many definitions cover it.
        sort($ranges);
        $limits->expandedIndexes($ranges);
        $out = [];
        $next = 1;
        foreach ($ranges as [$min, $max]) {
            for ($i = max($min, $next); $i <= $max; $i++) {
                $out[] = $i - 1;
            }
            $next = max($next, $max + 1);
        }

        return $out;
    }

    /**
     * Rows with a CUSTOM height, in pixels (points / 0.75). A row whose height
     * Excel merely cached from its content carries no customHeight and is not a
     * choice anyone made, so it is not read back as one.
     *
     * @return array<int,float>
     */
    private static function parseRowHeights(SimpleXMLElement $xml, ReadLimits $limits, bool $again): array
    {
        $out = [];
        if (!isset($xml->sheetData) || !$xml->sheetData->row) {
            return $out;
        }
        foreach ($xml->sheetData->row as $row) {
            $r = (int) $row['r'];
            $custom = (string) $row['customHeight'];
            if ($r > 0 && isset($row['ht']) && ($custom === '1' || $custom === 'true')) {
                if ($again && !isset($out[$r])) $limits->repeatedCells(1);
                $out[$r] = round(((float) $row['ht']) / 0.75, 2);
            }
        }

        return $out;
    }

    /**
     * Print setup: orientation, fit-to-one-page-wide, and the odd-page footer.
     *
     * @return array{orientation: ?string, fitToWidth: bool, fitToPage: bool, footer: ?array{left: string, center: string, right: string}}|null
     */
    private static function parsePrint(SimpleXMLElement $xml): ?array
    {
        $fitToPage = isset($xml->sheetPr->pageSetUpPr) && in_array((string) $xml->sheetPr->pageSetUpPr['fitToPage'], ['1', 'true'], true);
        $setup = $xml->pageSetup ?? null;
        $orientation = $setup !== null && in_array((string) $setup['orientation'], ['portrait', 'landscape'], true) ? (string) $setup['orientation'] : null;
        $fit = $fitToPage && $setup !== null && (string) $setup['fitToWidth'] === '1' && in_array((string) $setup['fitToHeight'], ['0', ''], true);
        $page = $fitToPage && $setup !== null && (string) $setup['fitToWidth'] === '1' && (string) $setup['fitToHeight'] === '1';
        $footer = isset($xml->headerFooter->oddFooter) ? self::parseFooterCodes((string) $xml->headerFooter->oddFooter) : null;

        if ($orientation === null && ! $fit && ! $page && $footer === null) {
            return null;
        }

        return ['orientation' => $orientation, 'fitToWidth' => $fit, 'fitToPage' => $page, 'footer' => $footer];
    }

    /**
     * Excel header/footer codes back to three slots: &L / &C / &R open a section,
     * &P / &N become {page} / {pages}, && is a literal "&". Formatting codes
     * (&"font,style", a size like &12, &B &I &U &S &X &Y, &K colour) are dropped:
     * the slots carry text, not typography. Text before any section code is the
     * centre section, as Excel reads it.
     *
     * @return array{left: string, center: string, right: string}|null
     */
    public static function parseFooterCodes(string $codes): ?array
    {
        $slots = ['left' => '', 'center' => '', 'right' => ''];
        $current = 'center';
        $len = strlen($codes);
        for ($i = 0; $i < $len; $i++) {
            $ch = $codes[$i];
            if ($ch !== '&' || $i + 1 >= $len) {
                $slots[$current] .= $ch;

                continue;
            }
            $next = $codes[++$i];
            if ($next === '&') {
                $slots[$current] .= '&';
            } elseif ($next === 'L' || $next === 'C' || $next === 'R') {
                $current = ['L' => 'left', 'C' => 'center', 'R' => 'right'][$next];
            } elseif ($next === 'P') {
                $slots[$current] .= '{page}';
            } elseif ($next === 'N') {
                $slots[$current] .= '{pages}';
            } elseif ($next === '"') {
                $close = strpos($codes, '"', $i + 1);
                $i = $close === false ? $len : $close;
            } elseif (ctype_digit($next)) {
                while ($i + 1 < $len && ctype_digit($codes[$i + 1])) {
                    $i++;
                }
            } elseif ($next === 'K') {
                $i = min($len - 1, $i + 6);
            }
        }

        return $slots['left'] === '' && $slots['center'] === '' && $slots['right'] === '' ? null : $slots;
    }

    /**
     * @param  list<?CellFormat>  $stylesIndex
     * @param  array<string,CellComment>  $comments
     * @param  list<string>  $sharedStrings
     * @return array<string,Cell>
     */
    private static function parseCells(SimpleXMLElement $xml, array $stylesIndex, array $comments, array $sharedStrings, ?ReadLimits $limits): array
    {
        $cells = [];
        if (!isset($xml->sheetData) || !$xml->sheetData->row) return $cells;

        foreach ($xml->sheetData->row as $row) {
            if (!$row->c) continue;
            foreach ($row->c as $c) {
                $address = (string) $c['r'];
                if ($address === '') continue;

                $type = (string) ($c['t'] ?? 'n');
                $styleIdx = isset($c['s']) ? (int) $c['s'] : 0;
                $format = $stylesIndex[$styleIdx] ?? null;

                $formula = null;
                $cachedValue = null;
                $value = null;

                if (isset($c->f)) {
                    $formula = (string) $c->f;
                    $cachedValue = isset($c->v) ? self::coerceValue((string) $c->v, $type) : null;
                } elseif ($type === 'inlineStr' && isset($c->is) && (isset($c->is->t) || isset($c->is->r))) {
                    // A rich inline string holds runs, not one <t>; it read as
                    // null until the runs were joined as a shared string's are.
                    $value = SharedStringsParser::renderSi($c->is);
                } elseif ($type === 's' && isset($c->v)) {
                    $idx = (int) (string) $c->v;
                    $value = $sharedStrings[$idx] ?? '';
                    // Text the file has once and every one of these cells has again.
                    if ($value !== '') $limits?->repeatedText(strlen($value));
                } elseif (isset($c->v)) {
                    $value = self::coerceValue((string) $c->v, $type);
                }

                $comment = $comments[$address] ?? null;

                $cells[$address] = new Cell(
                    address: $address,
                    value: $value,
                    formula: $formula,
                    format: $format,
                    comment: $comment,
                    cachedValue: $cachedValue,
                );
            }
        }
        return $cells;
    }

    private static function coerceValue(string $raw, string $type): string|int|float|bool|null
    {
        if ($type === 'b') return $raw === '1' || $raw === 'true' || $raw === 'TRUE';
        if ($type === 'str') return $raw; // formula-result string
        if ($type === 'inlineStr') return $raw;
        // numeric default
        if ($raw === '') return null;
        // `+ 0`, not a cast: a cast makes 9223372036854775807 of anything larger.
        if (preg_match('/^-?\d+$/', $raw) === 1) return $raw + 0;
        if (is_numeric($raw)) return (float) $raw;
        return $raw;
    }

    /** @return list<MergedRegion> */
    private static function parseMerges(SimpleXMLElement $xml): array
    {
        $out = [];
        if (isset($xml->mergeCells) && $xml->mergeCells->mergeCell) {
            foreach ($xml->mergeCells->mergeCell as $m) {
                $ref = (string) $m['ref'];
                if (str_contains($ref, ':')) {
                    [$start, $end] = explode(':', $ref, 2);
                    $out[] = new MergedRegion($start, $end);
                }
            }
        }
        return $out;
    }

    /** @return array<int,float>  0-based column index → pixels */
    private static function parseColumnWidths(SimpleXMLElement $xml, ReadLimits $limits): array
    {
        $given = [];
        if (isset($xml->cols) && $xml->cols->col) {
            foreach ($xml->cols->col as $col) {
                if (!isset($col['customWidth'])) continue;
                $min = max(0, (int) $col['min']);
                $max = (int) $col['max'];
                $excelWidth = (float) $col['width'];
                // Inverse of (px - 5) / 7
                $px = ($excelWidth * 7) + 5;
                if ($min <= $max) $given[] = [$min, $max, round($px)];
            }
        }

        $limits->expandedIndexes($given);

        // Definitions may cover the same columns, and the last one counts. Each
        // column is still written once: a first pass puts the columns in the
        // order they are first named in, a second, from the end, gives each its
        // width.
        $out = [];
        self::eachOnce($given, function (int $column) use (&$out): void {
            $out[$column - 1] = 0.0;
        });
        self::eachOnce(array_reverse($given), function (int $column, float $width) use (&$out): void {
            $out[$column - 1] = $width;
        });

        return $out;
    }

    /**
     * Each number the ranges cover, once, with the value of the first range
     * that covers it.
     *
     * @param  list<array{0:int,1:int,2:float}>  $ranges
     * @param  callable(int, float):void  $visit
     */
    private static function eachOnce(array $ranges, callable $visit): void
    {
        // For a number already visited, one at or before the next that is not.
        $after = [];
        foreach ($ranges as [$min, $max, $value]) {
            for ($n = self::unvisited($after, $min); $n <= $max; $n = self::unvisited($after, $n)) {
                $visit($n, $value);
                $after[$n] = $n + 1;
            }
        }
    }

    /** @param  array<int,int>  $after */
    private static function unvisited(array &$after, int $from): int
    {
        for ($n = $from; isset($after[$n]); $n = $after[$n]);
        // What was stepped over now points straight here.
        while ($from !== $n) {
            $next = $after[$from];
            $after[$from] = $n;
            $from = $next;
        }

        return $n;
    }

    /** @return array{0:int,1:int}  [frozenRows, frozenCols] */
    private static function parseFrozen(SimpleXMLElement $xml): array
    {
        if (!isset($xml->sheetViews) || !$xml->sheetViews->sheetView) return [0, 0];
        foreach ($xml->sheetViews->sheetView as $view) {
            if (!isset($view->pane)) continue;
            $rows = isset($view->pane['ySplit']) ? (int) $view->pane['ySplit'] : 0;
            $cols = isset($view->pane['xSplit']) ? (int) $view->pane['xSplit'] : 0;
            return [$rows, $cols];
        }
        return [0, 0];
    }
}
