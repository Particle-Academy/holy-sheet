<?php

declare(strict_types=1);

namespace HolySheet\Ops;

/**
 * Which formulas read a changed cell, directly or through other formulas.
 *
 * A formula is a node. So are a range that formulas name and a defined name, one
 * node each however many formulas use it. Following the changes visits a node
 * once, so a circle of references ends, and it is a loop, so a long chain does
 * not nest.
 *
 * A range is found from a cell in it without reading its cells: it is filed
 * under the few power-of-two blocks of columns that cover it, and each block
 * keeps its ranges by first row, with the furthest last row on top. A range that
 * was found is taken out. The work grows with formulas, ranges and changed
 * cells, never with one times another.
 *
 * @internal used by {@see StoredResults}
 */
final class Dependents
{
    /** In a sheet, but at an address that is not known (a cell of `rows`). */
    public const SOMEWHERE = -1;

    /** In a sheet, where no reference reaches. */
    public const OFF_GRID = 0;

    /** In no sheet: a range or a defined name. */
    private const NOWHERE = -1;

    /** @var list<int> by node: its sheet, its position, and {@see FormulaInputs} flags */
    private array $sheetOf = [];

    private array $positionOf = [];

    private array $flagsOf = [];

    /** @var array<int,array<int,int>> first edge by sheet and position */
    private array $ofCell = [];

    /** @var array<int,int> first edge by sheet, for anything in it */
    private array $ofSheet = [];

    /** @var array<int,int> first edge by range or defined name */
    private array $ofNode = [];

    /** @var array<int,int> the node that last got an edge from the sheet */
    private array $lastOfSheet = [];

    /** Edges, as linked lists: the node that reads, and the next edge. 0 ends a list. */
    private array $reader = [0];

    private array $next = [0];

    /** @var array<string,int> sheet, in lower case, to a number */
    private array $sheets;

    private int $sheetCount;

    /** @var array<string,int|null> defined name to its node, null for one that cannot be told */
    private array $names = [];

    /** @var array<string,int> a range to its node */
    private array $ranges = [];

    /** @var array<int,array{0:int,1:int}> a range's node to its rows */
    private array $rowsOf = [];

    /** @var array<int,array<int,list<int>>> range nodes by sheet and block of columns */
    private array $blocks = [];

    /**
     * @param  array<string,int>  $sheets  sheet name, in lower case, to its number
     * @param  array<string,string|null>  $definedNames  name, in lower case, to what it means; null when that cannot be told
     * @param  int  $room  edges to keep at most. A formula past it counts as one that cannot be told.
     */
    public function __construct(array $sheets, int $sheetCount, private readonly array $definedNames, private int $room)
    {
        $this->sheets = $sheets;
        $this->sheetCount = $sheetCount;
    }

    /** A cell's position as one number: column and row from 1. */
    public static function position(int $column, int $row): int
    {
        return $row * FormulaInputs::LAST_COLUMN + $column - 1;
    }

    /** Adds a formula; returns its node. */
    public function add(int $sheet, int $position, string $formula): int
    {
        $node = $this->node($sheet, $position, 0);
        $this->flagsOf[$node] = $this->room > 0 ? $this->link($node, $sheet, new FormulaInputs($formula)) : FormulaInputs::UNKNOWN;

        return $node;
    }

    /** Adds something at an address that is not known, which reads the whole sheet. */
    public function addWholeSheet(int $sheet): void
    {
        $this->edge($this->ofSheet[$sheet], $this->node($sheet, self::SOMEWHERE, 0));
    }

    public function flags(int $node): int
    {
        return $this->flagsOf[$node];
    }

    private function node(int $sheet, int $position, int $flags): int
    {
        $this->sheetOf[] = $sheet;
        $this->positionOf[] = $position;
        $this->flagsOf[] = $flags;

        return count($this->sheetOf) - 1;
    }

    private function edge(?int &$first, int $reader): void
    {
        $this->reader[] = $reader;
        $this->next[] = $first ?? 0;
        $first = count($this->reader) - 1;
        $this->room--;
    }

    private function link(int $node, int $own, FormulaInputs $inputs): int
    {
        foreach ($inputs->names as $name) {
            $named = $this->name($name);
            if ($named === null) {
                return $inputs->flags | FormulaInputs::UNKNOWN;
            }
            $this->edge($this->ofNode[$named], $node);
        }

        foreach ($inputs->ranges as [$name, $c1, $r1, $c2, $r2]) {
            $sheet = $name === null ? $own : ($this->sheets[$name] ??= $this->sheetCount++);

            if ($c1 === $c2 && $r1 === $r2) {
                $this->edge($this->ofCell[$sheet][self::position($c1, $r1)], $node);
                $this->readsSheet($sheet, $node);

                continue;
            }

            $key = "$sheet:$c1:$r1:$c2:$r2";
            $range = $this->ranges[$key] ?? null;
            if ($range === null) {
                $range = $this->ranges[$key] = $this->node(self::NOWHERE, 0, 0);
                $this->rowsOf[$range] = [$r1, $r2];
                $this->readsSheet($sheet, $range);
                $low = $c1 - 1 + FormulaInputs::LAST_COLUMN;
                $high = $c2 + FormulaInputs::LAST_COLUMN;
                for (; $low < $high; $low >>= 1, $high >>= 1) {
                    if ($low & 1) {
                        $this->blocks[$sheet][$low++][] = $range;
                        $this->room--;
                    }
                    if ($high & 1) {
                        $this->blocks[$sheet][--$high][] = $range;
                        $this->room--;
                    }
                }
            }
            $this->edge($this->ofNode[$range], $node);
        }

        return $inputs->flags;
    }

    private function readsSheet(int $sheet, int $node): void
    {
        if (($this->lastOfSheet[$sheet] ?? null) !== $node) {
            $this->lastOfSheet[$sheet] = $node;
            $this->edge($this->ofSheet[$sheet], $node);
        }
    }

    private function name(string $name): ?int
    {
        if (array_key_exists($name, $this->names)) {
            return $this->names[$name];
        }

        $means = $this->definedNames[$name] ?? null;
        $inputs = $means === null ? null : new FormulaInputs($means);
        // A name on a sheet that was removed had a meaning before the ops.
        if ($inputs === null || $inputs->names !== [] || ($inputs->flags & ~FormulaInputs::PLACE) !== 0
            || in_array(FormulaInputs::LOST_SHEET, array_column($inputs->ranges, 0), true)) {
            return $this->names[$name] = null;
        }
        $node = $this->node(self::NOWHERE, 0, 0);
        $this->link($node, self::NOWHERE, $inputs);

        return $this->names[$name] = $node;
    }

    /**
     * Every node that reads what changed, as node => true.
     *
     * @param  int  $flags  nodes with any of these changed by themselves
     * @param  array<int,true>  $changed  nodes that changed by themselves
     * @param  array<int,true>  $sheets  sheets where anything may have changed
     * @param  array<int,list<int>>  $cells  changed positions by sheet
     * @return array<int,true>
     */
    public function of(int $flags, array $changed, array $sheets, array $cells): array
    {
        $found = $changed;
        if ($flags !== 0) {
            foreach ($this->flagsOf as $node => $has) {
                if ($has & $flags) {
                    $found[$node] = true;
                }
            }
        }

        $todo = array_keys($found);
        $trees = [];
        $done = [];

        $mark = function (int $edge) use (&$found, &$todo): void {
            for (; $edge !== 0; $edge = $this->next[$edge]) {
                $node = $this->reader[$edge];
                if (! isset($found[$node])) {
                    $found[$node] = true;
                    $todo[] = $node;
                }
            }
        };

        $sheetChanged = function (int $sheet) use (&$done, $mark): void {
            if (! isset($done[$sheet])) {
                $done[$sheet] = true;
                $mark($this->ofSheet[$sheet] ?? 0);
            }
        };

        $cellChanged = function (int $sheet, int $position) use (&$found, &$todo, &$trees, &$done, $mark): void {
            if (isset($done[$sheet]) || $position === self::OFF_GRID) {
                return;
            }
            $edge = $this->ofCell[$sheet][$position] ?? 0;
            if ($edge !== 0) {
                $mark($edge);
            }
            if (! isset($this->blocks[$sheet])) {
                return;
            }
            $row = intdiv($position, FormulaInputs::LAST_COLUMN);
            for ($block = $position % FormulaInputs::LAST_COLUMN + FormulaInputs::LAST_COLUMN; $block > 0; $block >>= 1) {
                if (! isset($this->blocks[$sheet][$block])) {
                    continue;
                }
                $trees[$sheet][$block] ??= $this->tree($this->blocks[$sheet][$block]);
                foreach (self::take($trees[$sheet][$block], $row) as $range) {
                    if (! isset($found[$range])) {
                        $found[$range] = true;
                        $todo[] = $range;
                    }
                }
            }
        };

        foreach ($sheets as $sheet => $_) {
            $sheetChanged($sheet);
        }
        foreach ($cells as $sheet => $positions) {
            foreach ($positions as $position) {
                $cellChanged($sheet, $position);
            }
        }

        while ($todo !== []) {
            $node = array_pop($todo);
            $sheet = $this->sheetOf[$node];
            if ($sheet === self::NOWHERE) {
                $mark($this->ofNode[$node] ?? 0);
            } elseif ($this->positionOf[$node] === self::SOMEWHERE) {
                $sheetChanged($sheet);
            } else {
                $cellChanged($sheet, $this->positionOf[$node]);
            }
        }

        return $found;
    }

    /**
     * Ranges by first row, and over them a binary tree of the furthest last row.
     *
     * @param  list<int>  $ranges
     * @return array{0:int,1:list<int>,2:list<int>,3:list<int>}  leaves, tree from 1, first rows, ranges
     */
    private function tree(array $ranges): array
    {
        usort($ranges, fn (int $a, int $b): int => $this->rowsOf[$a][0] <=> $this->rowsOf[$b][0]);
        for ($leaves = 1; $leaves < count($ranges); $leaves *= 2);
        $last = array_fill(0, 2 * $leaves, 0);
        $first = [];
        foreach ($ranges as $i => $range) {
            [$first[], $last[$leaves + $i]] = $this->rowsOf[$range];
        }
        for ($i = $leaves - 1; $i > 0; $i--) {
            $last[$i] = max($last[2 * $i], $last[2 * $i + 1]);
        }

        return [$leaves, $last, $first, $ranges];
    }

    /**
     * Takes every range with `$row` in it out of the tree.
     *
     * @param  array{0:int,1:list<int>,2:list<int>,3:list<int>}  $tree
     * @return list<int>
     */
    private static function take(array &$tree, int $row): array
    {
        $taken = [];
        $leaves = $tree[0];

        while ($tree[1][1] >= $row) {
            // The first range that ends at or after the row.
            for ($i = 1; $i < $leaves;) {
                $i *= 2;
                if ($tree[1][$i] < $row) {
                    $i++;
                }
            }
            // It starts after the row, and so does every one behind it.
            if ($tree[2][$i - $leaves] > $row) {
                break;
            }
            $taken[] = $tree[3][$i - $leaves];
            $tree[1][$i] = 0;
            for ($i >>= 1; $i > 0; $i >>= 1) {
                $tree[1][$i] = max($tree[1][2 * $i], $tree[1][2 * $i + 1]);
            }
        }

        return $taken;
    }
}
