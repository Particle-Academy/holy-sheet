<?php

declare(strict_types=1);

namespace HolySheet\Ops;

use HolySheet\Workbook\CellAddress;
use HolySheet\Workbook\ChartRange;

/**
 * Apply {@see SheetOpSchema} ops to a Holy Sheet schema, returning a new schema.
 *
 * Pure: the input is never modified. An op naming a sheet or cell that is not
 * there is skipped, as fancy-sheets' `reduceWorkbook` skips an unknown sheet, so
 * a replayed history degrades rather than throws.
 *
 * `set_cell`, `set_range` and `set_workbook` keep fancy-sheets' shapes and
 * semantics — a `set_cell` without `formula` clears the formula and keeps the
 * format and comment; a null write to an absent cell does nothing — so the same
 * ops can drive a live `useSheetSync` session. Everything else is holy-sheet's:
 * the structure fancy-sheets has no op for (sheets, rows, columns, merges, widths,
 * panes, meta) and the cell parts it does not carry (`computedValue`, `format`,
 * `comment`).
 *
 * The row and column ops move cells (comments included), merged regions,
 * column widths, hidden indexes, row heights, explicit chart anchors and data
 * validation targets. They leave frozen panes and unknown fields unchanged.
 * They do not rewrite referring fields: formulas, chart sources, validation
 * sources, defined names and table refs. An app supplies those changes itself.
 *
 * A sheet is only known by its name, so `rename_sheet` and `remove_sheet` do
 * change what names it: see {@see SheetReferences}.
 *
 * A formula's stored result goes when the ops changed something it depends on,
 * unless they brought its new one: see {@see StoredResults}. That is decided
 * once, after the whole list, because a diff may carry a result before the
 * input it was computed from.
 */
final class SheetReducer
{
    /** Sheet keys the granular ops address. A sheet with any other key is authored form. */
    public const CELL_FORM_KEYS = ['name', 'cells', 'mergedRegions', 'columnWidths', 'frozenRows', 'frozenCols'];

    /**
     * @param  array<string,mixed>  $schema
     * @param  list<array<string,mixed>>  $ops
     * @return array<string,mixed>
     */
    public static function applyAll(array $schema, array $ops): array
    {
        return self::settled($schema, $ops)[0];
    }

    /**
     * {@see applyAll()}, and which stored results it dropped.
     *
     * @internal used by {@see SheetDiff}
     *
     * @param  array<string,mixed>  $schema
     * @param  list<array<string,mixed>>  $ops
     * @return array{0:array<string,mixed>,1:list<array{0:int,1:string|null}>}  a sheet's index, and the address, or null for a cell of its `rows`
     */
    public static function settled(array $schema, array $ops): array
    {
        $results = new StoredResults($schema);

        return $results->settle(self::replay($schema, $ops, $results));
    }

    /**
     * The ops alone, every stored result left as it is.
     *
     * @internal used by {@see SheetDiff}
     *
     * @param  array<string,mixed>  $schema
     * @param  list<array<string,mixed>>  $ops
     * @return array<string,mixed>
     */
    public static function replay(array $schema, array $ops, ?StoredResults $results = null): array
    {
        $ops = array_values($ops);

        for ($i = 0, $n = count($ops); $i < $n; $i = $end) {
            $end = $i + 1;

            // Consecutive writes to one sheet share one copy of its cells. A
            // copy for each write made a long diff quadratic.
            if (($ops[$i]['type'] ?? null) === 'set_cell') {
                while ($end < $n && ($ops[$end]['type'] ?? null) === 'set_cell' && ($ops[$end]['sheet'] ?? null) === ($ops[$i]['sheet'] ?? null)) {
                    $end++;
                }
            }

            $schema = self::step($schema, $ops[$i], $results, array_slice($ops, $i, $end - $i));
        }

        return $schema;
    }

    /**
     * @param  array<string,mixed>  $schema
     * @param  array<string,mixed>  $op
     * @return array<string,mixed>
     */
    public static function apply(array $schema, array $op): array
    {
        return self::applyAll($schema, [$op]);
    }

    /**
     * @param  array<string,mixed>  $schema
     * @param  array<string,mixed>  $op
     * @param  list<array<string,mixed>>  $run  `$op` and the `set_cell`s on its sheet right after it
     * @return array<string,mixed>
     */
    private static function step(array $schema, array $op, ?StoredResults $results, array $run): array
    {
        $type = $op['type'] ?? null;

        // A string, compared strictly. `switch` compares loosely, and an op of
        // `type: true` matched the first case and REMOVED a sheet.
        if (! is_string($type) || ! in_array($type, SheetOpSchema::TYPES, true)) {
            return $schema;
        }

        if ($type === 'set_workbook') {
            if (! is_array($op['data'] ?? null)) {
                return $schema;
            }
            $results?->start($op['data']);

            return $op['data'];
        }

        if ($type === 'set_meta') {
            if (($op['meta'] ?? null) === null) {
                unset($schema['meta']);
            } else {
                $schema['meta'] = $op['meta'];
            }

            return $schema;
        }

        $sheets = is_array($schema['sheets'] ?? null) ? array_values($schema['sheets']) : [];

        if ($type === 'add_sheet') {
            if (! is_array($op['sheet'] ?? null)) {
                return $schema;
            }
            $index = array_key_exists('index', $op) ? self::integer($op['index']) : count($sheets);
            if ($index === null) {
                return $schema;
            }
            $index = max(0, min(count($sheets), $index));
            array_splice($sheets, $index, 0, [$op['sheet']]);
            $results?->added($index, $op['sheet']);
            $schema['sheets'] = $sheets;

            return $schema;
        }

        $at = self::find($sheets, (string) ($op['sheet'] ?? ''));

        if ($at === null) {
            return $schema;
        }

        // Positions and counts are ints or digit strings. A present value that is
        // neither skips the op: `(int)` read junk as 0, which moved a sheet to the
        // front, inserted one there, or unfroze panes.
        $run = array_values(array_filter($run, self::positioned(...)));
        if ($run === []) {
            return $schema;
        }

        switch ($type) {
            case 'remove_sheet':
                $schema = SheetReferences::retarget(['sheets' => $sheets] + $schema, $at, null);
                $sheets = $schema['sheets'];
                array_splice($sheets, $at, 1);
                $results?->removed($at);
                break;

            case 'rename_sheet':
                $name = (string) ($op['name'] ?? $sheets[$at]['name']);
                $sheets = $results?->renamed($sheets, $at, $name) ?? $sheets;
                $schema = SheetReferences::retarget(['sheets' => $sheets] + $schema, $at, $name);
                $sheets = $schema['sheets'];
                $sheets[$at]['name'] = $name;
                break;

            case 'move_sheet':
                [$moved] = array_splice($sheets, $at, 1);
                $to = max(0, min(count($sheets), self::integer($op['toIndex'] ?? $at) ?? $at));
                array_splice($sheets, $to, 0, [$moved]);
                $results?->moved($at, $to);
                break;

            case 'replace_sheet':
                if (is_array($op['data'] ?? null)) {
                    $sheets[$at] = $op['data'];
                    $results?->replaced($at, $op['data']);
                }
                break;

            case 'set_merged_regions':
                $sheets[$at] = self::setOrUnset($sheets[$at], 'mergedRegions', $op['mergedRegions'] ?? [], []);
                break;

            case 'set_column_widths':
                $sheets[$at] = self::setOrUnset($sheets[$at], 'columnWidths', $op['columnWidths'] ?? [], []);
                break;

            case 'set_frozen':
                $sheets[$at] = self::setOrUnset($sheets[$at], 'frozenRows', self::integer($op['rows'] ?? 0) ?? 0, 0);
                $sheets[$at] = self::setOrUnset($sheets[$at], 'frozenCols', self::integer($op['cols'] ?? 0) ?? 0, 0);
                break;

            case 'set_cell':
                $sheets[$at] = self::setCells($sheets[$at], $run);
                $results?->wrote($at, $run);
                break;

            case 'set_range':
                $writes = self::rangeWrites($op);
                $sheets[$at] = self::setCells($sheets[$at], $writes);
                $results?->wrote($at, $writes);
                break;

            case 'clear_cell':
                unset($sheets[$at]['cells'][strtoupper(trim((string) ($op['address'] ?? '')))]);
                break;

            case 'insert_rows':
            case 'delete_rows':
            case 'insert_columns':
            case 'delete_columns':
                $start = self::integer($op['at'] ?? 0) ?? 0;
                $count = max(0, self::integer($op['count'] ?? 0) ?? 0);
                $shift = static fn (array $sheet): array => str_ends_with($type, 'rows')
                    ? self::shiftRows($sheet, $start, $type === 'insert_rows' ? $count : -$count)
                    : self::shiftColumns($sheet, $start, $type === 'insert_columns' ? $count : -$count);
                $sheets[$at] = $shift($sheets[$at]);
                $results?->shifted($at, $shift);
                break;

            default:
                return $schema;
        }

        $results?->touch();
        $schema['sheets'] = array_values($sheets);

        return $schema;
    }

    /** @param array<string,mixed> $op */
    private static function positioned(array $op): bool
    {
        foreach (['index', 'toIndex', 'rows', 'cols', 'at', 'count'] as $field) {
            if (array_key_exists($field, $op) && self::integer($op[$field]) === null) {
                return false;
            }
        }

        return true;
    }

    /** An int, or a string of digits; anything else is null. */
    public static function integer(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        return is_string($value) && ctype_digit($value) ? (int) $value : null;
    }

    /** @param list<array<string,mixed>> $sheets */
    private static function find(array $sheets, string $name): ?int
    {
        foreach ($sheets as $i => $sheet) {
            if (($sheet['name'] ?? null) === $name) {
                return $i;
            }
        }

        return null;
    }

    /**
     * @param  array<string,mixed>  $sheet
     * @return array<string,mixed>
     */
    private static function setOrUnset(array $sheet, string $key, mixed $value, mixed $empty): array
    {
        if ($value === $empty || $value === null) {
            unset($sheet[$key]);
        } else {
            $sheet[$key] = $value;
        }

        return $sheet;
    }

    /**
     * fancy-sheets' `set_cell`, plus the parts of a cell it does not carry.
     *
     * - `value` is written; `formula` and `computedValue` are REPLACED — absent
     *   in the op means absent in the cell, as fancy-sheets clears `formula`.
     * - `format` and `comment` are KEPT when the op omits them, replaced when it
     *   carries one, and removed when it carries null.
     * - A null write to an absent cell, carrying nothing else, does nothing.
     *
     * @param  array<string,mixed>  $sheet
     * @param  list<array<string,mixed>>  $writes
     * @return array<string,mixed>
     */
    private static function setCells(array $sheet, array $writes): array
    {
        $cells = is_array($sheet['cells'] ?? null) ? $sheet['cells'] : [];
        $wrote = false;

        foreach ($writes as $op) {
            $wrote = self::writeCell($cells, $op) || $wrote;
        }

        if ($wrote) {
            $sheet['cells'] = $cells;
        }

        return $sheet;
    }

    /**
     * @param  array<string,mixed>  $cells
     * @param  array<string,mixed>  $op
     */
    private static function writeCell(array &$cells, array $op): bool
    {
        // Trimmed as it is validated: `" a1 "` is A1, not a key of its own.
        $address = strtoupper(trim((string) ($op['address'] ?? '')));

        if (CellAddress::parse($address) === null) {
            return false;
        }

        $existing = $cells[$address] ?? null;
        $value = $op['value'] ?? null;

        $carries = static fn (string $key): bool => array_key_exists($key, $op) && $op[$key] !== null;

        if ($existing === null && $value === null && ! $carries('formula') && ! $carries('computedValue') && ! $carries('format') && ! $carries('comment')) {
            return false;
        }

        // `value` is optional in a CellData ({"formula": "SUM(A1:A3)"} is a whole
        // cell), so an op without one writes a cell without one.
        $cell = array_key_exists('value', $op) ? ['value' => $value] : [];

        foreach (['formula', 'computedValue'] as $key) {
            if ($carries($key)) {
                $cell[$key] = $op[$key];
            }
        }

        foreach (['format', 'comment'] as $key) {
            if (array_key_exists($key, $op)) {
                if ($op[$key] !== null) {
                    $cell[$key] = $op[$key];
                }
            } elseif (is_array($existing) && array_key_exists($key, $existing)) {
                $cell[$key] = $existing[$key];
            }
        }

        if ($cell === []) {
            unset($cells[$address]);
        } else {
            $cells[$address] = $cell;
        }

        return true;
    }

    /**
     * fancy-sheets' `set_range`: values row-major from `start`, each written as a
     * `set_cell` with no formula. `end` is accepted and, as there, not read.
     *
     * @param  array<string,mixed>  $op
     * @return list<array<string,mixed>>
     */
    private static function rangeWrites(array $op): array
    {
        $start = CellAddress::parse((string) ($op['start'] ?? ''));

        if ($start === null || ! is_array($op['values'] ?? null)) {
            return [];
        }

        [$col0, $row0] = $start;
        $writes = [];

        foreach (array_values($op['values']) as $r => $row) {
            foreach (array_values(is_array($row) ? $row : []) as $c => $value) {
                $writes[] = ['address' => CellAddress::letter($col0 + $c).($row0 + $r), 'value' => $value];
            }
        }

        return $writes;
    }

    /**
     * Insert (`$delta` > 0) or delete (`$delta` < 0) rows at 1-based row `$at`.
     *
     * @param  array<string,mixed>  $sheet
     * @return array<string,mixed>
     */
    private static function shiftRows(array $sheet, int $at, int $delta): array
    {
        if ($at < 1 || $delta === 0) {
            return $sheet;
        }

        $sheet = self::remapCells($sheet, static function (int $col, int $row) use ($at, $delta): ?array {
            if ($row < $at) {
                return [$col, $row];
            }
            if ($delta < 0 && $row < $at - $delta) {
                return null;
            }

            return [$col, $row + $delta];
        });

        return self::remapMerges(self::remapPositions($sheet, 'row', $at, $delta), 'row', $at, $delta);
    }

    /**
     * Insert or delete columns at 1-based column `$at` (A = 1).
     *
     * @param  array<string,mixed>  $sheet
     * @return array<string,mixed>
     */
    private static function shiftColumns(array $sheet, int $at, int $delta): array
    {
        if ($at < 1 || $delta === 0) {
            return $sheet;
        }

        $sheet = self::remapCells($sheet, static function (int $col, int $row) use ($at, $delta): ?array {
            $number = $col + 1;
            if ($number < $at) {
                return [$col, $row];
            }
            if ($delta < 0 && $number < $at - $delta) {
                return null;
            }

            return [$col + $delta, $row];
        });

        if (is_array($sheet['columnWidths'] ?? null)) {
            $widths = [];
            foreach ($sheet['columnWidths'] as $index => $width) {
                // A key that is not a column index is dropped, not read as
                // column 0 — `(int) "abc"` would overwrite column A's width.
                if (! is_int($index) && ! ctype_digit((string) $index)) {
                    continue;
                }
                $number = (int) $index + 1;
                if ($number < $at) {
                    $widths[(int) $index] = $width;
                } elseif ($delta > 0 || $number >= $at - $delta) {
                    $widths[(int) $index + $delta] = $width;
                }
            }
            ksort($widths);
            $sheet = self::setOrUnset($sheet, 'columnWidths', $widths, []);
        }

        return self::remapMerges(self::remapPositions($sheet, 'col', $at, $delta), 'col', $at, $delta);
    }

    /**
     * Move a 1-based span [$start, $end] for an insert or delete at `$at`. Null
     * when a delete removes the whole span; a span the delete cuts into shrinks.
     *
     * @return array{0:int,1:int}|null
     */
    private static function shiftSpan(int $start, int $end, int $at, int $delta): ?array
    {
        if ($delta > 0) {
            return [$start >= $at ? $start + $delta : $start, $end >= $at ? $end + $delta : $end];
        }

        $last = $at - $delta - 1; // the last deleted index
        $newStart = $start < $at ? $start : ($start > $last ? $start + $delta : $at);
        $newEnd = $end < $at ? $end : ($end > $last ? $end + $delta : $at - 1);

        return $newEnd < $newStart ? null : [$newStart, $newEnd];
    }

    /**
     * @param  array<string,mixed>  $sheet
     * @param  callable(int,int): (array{0:int,1:int}|null)  $move
     * @return array<string,mixed>
     */
    private static function remapCells(array $sheet, callable $move): array
    {
        if (! is_array($sheet['cells'] ?? null)) {
            return $sheet;
        }

        $placed = [];

        foreach ($sheet['cells'] as $address => $cell) {
            $parsed = CellAddress::parse((string) $address);

            if ($parsed === null) {
                continue;
            }

            $to = $move($parsed[0], $parsed[1]);

            if ($to !== null) {
                $placed[] = [$to[1], $to[0], CellAddress::letter($to[0]).$to[1], $cell];
            }
        }

        // Row-major, the order describe() reads cells in.
        usort($placed, static fn (array $x, array $y): int => [$x[0], $x[1]] <=> [$y[0], $y[1]]);

        $cells = [];
        foreach ($placed as [, , $address, $cell]) {
            $cells[$address] = $cell;
        }

        $sheet['cells'] = $cells;

        return $sheet;
    }

    /** A positioned item disappears when its line is deleted. */
    private static function shiftedIndex(int $number, int $at, int $delta): ?int
    {
        if ($number < $at) {
            return $number;
        }

        return $delta < 0 && $number < $at - $delta ? null : $number + $delta;
    }

    /** Move positions only. Sources are deliberately not rewritten here. */
    private static function remapPositions(array $sheet, string $axis, int $at, int $delta): array
    {
        $hidden = $axis === 'row' ? 'hiddenRows' : 'hiddenColumns';
        $base = $axis === 'row' ? 0 : 1;
        if (is_array($sheet[$hidden] ?? null) && array_is_list($sheet[$hidden])) {
            $indexes = [];
            foreach ($sheet[$hidden] as $index) {
                if (! is_int($index)) {
                    $indexes[] = $index;
                } elseif (($to = self::shiftedIndex($index + $base, $at, $delta)) !== null) {
                    $indexes[] = $to - $base;
                }
            }
            $sheet = self::setOrUnset($sheet, $hidden, $indexes, []);
        }
        if ($axis === 'row' && is_array($sheet['rowHeights'] ?? null)) {
            $heights = [];
            foreach ($sheet['rowHeights'] as $index => $height) {
                if (! is_int($index) && ! ctype_digit((string) $index)) {
                    $heights[$index] = $height;
                } elseif (($to = self::shiftedIndex((int) $index, $at, $delta)) !== null) {
                    $heights[$to] = $height;
                }
            }
            ksort($heights);
            $sheet = self::setOrUnset($sheet, 'rowHeights', $heights, []);
        }
        if (is_array($sheet['charts'] ?? null)) {
            foreach ($sheet['charts'] as $i => $chart) {
                $position = is_array($chart) ? ($chart['position'] ?? null) : null;
                if (! is_array($position) || ! is_string($position['from'] ?? null) || ! is_string($position['to'] ?? null)) {
                    continue;
                }
                $from = CellAddress::parse($position['from']);
                $to = CellAddress::parse($position['to']);
                if ($from === null || $to === null || $from[0] >= $to[0] || $from[1] >= $to[1]) {
                    continue;
                }
                $a = $axis === 'row' ? $from[1] : $from[0] + 1;
                $b = $axis === 'row' ? $to[1] : $to[0] + 1;
                $whole = $delta < 0 && $a >= $at && $a < $at - $delta && $b >= $at && $b < $at - $delta;
                if ($whole) {
                    $limit = $axis === 'row' ? 1048576 : 16384;
                    $span = min($b - $a, $limit - 1);
                    $a = max(1, min($at, $limit - $span));
                    $b = $a + $span;
                } else {
                    // Anchors are rectangle corners, not inclusive cell ranges.
                    $a = self::shiftedIndex($a, $at, $delta) ?? $at;
                    $b = max($a + 1, self::shiftedIndex($b, $at, $delta) ?? $at);
                }
                if ($axis === 'row') {
                    $from[1] = $a;
                    $to[1] = $b;
                } else {
                    $from[0] = $a - 1;
                    $to[0] = $b - 1;
                }
                $sheet['charts'][$i]['position']['from'] = CellAddress::letter($from[0]).$from[1];
                $sheet['charts'][$i]['position']['to'] = CellAddress::letter($to[0]).$to[1];
            }
        }
        if (is_array($sheet['dataValidations'] ?? null) && array_is_list($sheet['dataValidations'])) {
            $rules = [];
            foreach ($sheet['dataValidations'] as $rule) {
                $ref = is_array($rule) ? ($rule['range'] ?? null) : null;
                $range = is_string($ref) && ! str_contains($ref, '!') ? ChartRange::parse($ref, '') : null;
                if ($range === null) {
                    $rules[] = $rule;
                    continue;
                }
                $span = $axis === 'row'
                    ? self::shiftSpan($range->r1, $range->r2, $at, $delta)
                    : self::shiftSpan($range->c1 + 1, $range->c2 + 1, $at, $delta);
                if ($span === null) {
                    continue;
                }
                $from = CellAddress::letter($axis === 'col' ? $span[0] - 1 : $range->c1).($axis === 'row' ? $span[0] : $range->r1);
                $to = CellAddress::letter($axis === 'col' ? $span[1] - 1 : $range->c2).($axis === 'row' ? $span[1] : $range->r2);
                $rule['range'] = $from === $to ? $from : $from.':'.$to;
                $rules[] = $rule;
            }
            $sheet = self::setOrUnset($sheet, 'dataValidations', $rules, []);
        }

        return $sheet;
    }

    /**
     * @param  array<string,mixed>  $sheet
     * @return array<string,mixed>
     */
    private static function remapMerges(array $sheet, string $axis, int $at, int $delta): array
    {
        if (! is_array($sheet['mergedRegions'] ?? null)) {
            return $sheet;
        }

        $regions = [];

        foreach ($sheet['mergedRegions'] as $region) {
            $start = CellAddress::parse((string) ($region['start'] ?? ''));
            $end = CellAddress::parse((string) ($region['end'] ?? ''));

            if ($start === null || $end === null) {
                $regions[] = $region;

                continue;
            }

            if ($axis === 'row') {
                $moved = self::shiftSpan($start[1], $end[1], $at, $delta);
                if ($moved === null) {
                    continue;
                }
                $regions[] = ['start' => CellAddress::letter($start[0]).$moved[0], 'end' => CellAddress::letter($end[0]).$moved[1]];
            } else {
                $moved = self::shiftSpan($start[0] + 1, $end[0] + 1, $at, $delta);
                if ($moved === null) {
                    continue;
                }
                $regions[] = ['start' => CellAddress::letter($moved[0] - 1).$start[1], 'end' => CellAddress::letter($moved[1] - 1).$end[1]];
            }
        }

        return self::setOrUnset($sheet, 'mergedRegions', $regions, []);
    }
}
