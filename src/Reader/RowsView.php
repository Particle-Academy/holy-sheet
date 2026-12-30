<?php

declare(strict_types=1);

namespace HolySheet\Reader;

use HolySheet\Exceptions\ReadLimitExceeded;
use InvalidArgumentException;

/**
 * A read sheet as rows: a list of rows, each a list of values in column order,
 * with row 1 at index 0 and column A at index 0. `Agent::rows()`.
 *
 * - A blank row in the middle is an empty list, so `$rows[$n - 1]` is always
 *   row n. Trailing blank rows are not padded, and neither is the end of a row:
 *   it stops at its last value.
 * - A gap before a value is `null`.
 * - A formula cell gives its cached `computedValue` (null when the file cached
 *   none) by default, which is what the cell displays. `formulas: 'formula'`
 *   gives the formula instead, with its leading `=`.
 * - A merged region's value is at its top-left cell only; every other cell it
 *   covers is null, whatever the file stored there.
 * - A cell with formatting and no value is blank.
 *
 * Padding is bounded: the view is sized before it is built, and one holding
 * more than `maxCells` positions refuses with ReadLimitExceeded, because a few
 * cells far to the right of a million rows would otherwise make billions. A
 * blank row counts for nothing, up to the last row a sheet has.
 */
final class RowsView
{
    /** The most rows a sheet has in any spreadsheet program. */
    private const SHEET_ROWS = 1048576;

    /**
     * @param  array<string,mixed>  $sheet  one entry of `read()['sheets']` (any sheet with a `cells` map)
     * @param  array<string,mixed>  $options  `formulas` ('computed' | 'formula'), `maxCells`
     * @return list<list<mixed>>
     */
    public static function rows(array $sheet, array $options = []): array
    {
        foreach (array_keys($options) as $key) {
            if (! in_array($key, ['formulas', 'maxCells'], true)) {
                throw new InvalidArgumentException("[holy-sheet] unknown rows option: {$key}");
            }
        }
        $mode = $options['formulas'] ?? 'computed';
        if ($mode !== 'computed' && $mode !== 'formula') {
            throw new InvalidArgumentException('[holy-sheet] rows option formulas must be "computed" or "formula"');
        }
        $maxCells = $options['maxCells'] ?? ReadLimits::MOST_CELLS;
        if (! is_int($maxCells) || $maxCells < 1) {
            throw new InvalidArgumentException('[holy-sheet] rows option maxCells must be a positive integer');
        }

        /** @var array<int,array<int,mixed>> $values row number => column index => value */
        $values = [];
        $cells = is_array($sheet['cells'] ?? null) ? $sheet['cells'] : [];
        foreach ($cells as $address => $cell) {
            $at = ReadLimits::address((string) $address);
            if ($at === null) {
                continue;
            }
            [$col, $row] = $at;
            if ($row < 1) {
                continue;
            }
            $value = self::value($cell, $mode);
            if ($value === null) {
                continue;
            }
            $values[$row][$col] = $value;
        }
        self::dropCovered($values, self::mergedAreas($sheet['mergedRegions'] ?? null));
        if ($values === []) {
            return [];
        }

        $size = 0;
        foreach ($values as $byCol) {
            $size += max(array_keys($byCol)) + 1;
        }
        $last = max(array_keys($values));
        if ($last > self::SHEET_ROWS) {
            $size = max($size, $last);
        }
        if ($size > $maxCells) {
            throw new ReadLimitExceeded('maxCells', $maxCells, $size, 'the rows view would hold');
        }

        $out = [];
        for ($r = 1; $r <= $last; $r++) {
            if (! isset($values[$r])) {
                $out[] = [];

                continue;
            }
            $line = array_fill(0, max(array_keys($values[$r])) + 1, null);
            foreach ($values[$r] as $c => $v) {
                $line[$c] = $v;
            }
            $out[] = $line;
        }

        return $out;
    }

    private static function value(mixed $cell, string $mode): mixed
    {
        if (! is_array($cell)) {
            // A bare scalar; a bare "=..." string is a formula, as the writer reads it.
            if (is_string($cell) && strlen($cell) > 1 && $cell[0] === '=') {
                return $mode === 'formula' ? $cell : null;
            }

            return $cell;
        }
        $formula = $cell['formula'] ?? null;
        if (is_string($formula) && $formula !== '') {
            if ($mode === 'formula') {
                return $formula[0] === '=' ? $formula : '='.$formula;
            }

            return $cell['computedValue'] ?? null;
        }

        return $cell['value'] ?? null;
    }

    /** @return list<array{0:int,1:int,2:int,3:int}> [left, top, right, bottom] */
    private static function mergedAreas(mixed $regions): array
    {
        $out = [];
        foreach (is_array($regions) ? $regions : [] as $m) {
            $a = is_array($m) && is_string($m['start'] ?? null) ? ReadLimits::address($m['start']) : null;
            $b = is_array($m) && is_string($m['end'] ?? null) ? ReadLimits::address($m['end']) : null;
            if ($a !== null && $b !== null) {
                $out[] = [min($a[0], $b[0]), min($a[1], $b[1]), max($a[0], $b[0]), max($a[1], $b[1])];
            }
        }

        return $out;
    }

    /**
     * Take out every value that lies in a merged region other than at its
     * top-left cell. One pass down the rows that have values, keeping how many
     * regions lie over each column (a Fenwick tree over the columns where one
     * starts or ends): asking every region about every cell took cells x regions
     * steps.
     *
     * @param  array<int,array<int,mixed>>  $values
     * @param  list<array{0:int,1:int,2:int,3:int}>  $areas
     */
    private static function dropCovered(array &$values, array $areas): void
    {
        if ($areas === []) {
            return;
        }
        $starts = [];
        $columns = [];
        foreach ($areas as [$left, $top, $right]) {
            $starts[$top][$left] = ($starts[$top][$left] ?? 0) + 1;
            $columns[$left] = $left;
            $columns[$right + 1] = $right + 1;
        }
        sort($columns);
        $position = array_flip($columns);
        $count = count($columns);
        $tree = array_fill(0, $count + 1, 0);
        $add = static function (int $column, int $by) use (&$tree, $position, $count): void {
            for ($i = $position[$column] + 1; $i <= $count; $i += $i & -$i) {
                $tree[$i] += $by;
            }
        };

        $opening = $closing = $areas;
        usort($opening, static fn (array $a, array $b): int => $a[1] <=> $b[1]);
        usort($closing, static fn (array $a, array $b): int => $a[3] <=> $b[3]);
        $opened = $closed = 0;
        $rows = array_keys($values);
        sort($rows);
        foreach ($rows as $row) {
            for (; isset($opening[$opened]) && $opening[$opened][1] <= $row; $opened++) {
                $add($opening[$opened][0], 1);
                $add($opening[$opened][2] + 1, -1);
            }
            for (; isset($closing[$closed]) && $closing[$closed][3] < $row; $closed++) {
                $add($closing[$closed][0], -1);
                $add($closing[$closed][2] + 1, 1);
            }
            foreach (array_keys($values[$row]) as $column) {
                // How many of the columns a region starts or ends at are at or before this one.
                $low = 0;
                $high = $count;
                while ($low < $high) {
                    $middle = ($low + $high) >> 1;
                    if ($columns[$middle] <= $column) $low = $middle + 1;
                    else $high = $middle;
                }
                $over = 0;
                for ($i = $low; $i > 0; $i -= $i & -$i) {
                    $over += $tree[$i];
                }
                if ($over > ($starts[$row][$column] ?? 0)) {
                    unset($values[$row][$column]);
                }
            }
            if ($values[$row] === []) {
                unset($values[$row]);
            }
        }
    }
}
