<?php

declare(strict_types=1);

namespace HolySheet\Ops;

use HolySheet\Workbook\CellAddress;
use JsonException;

/**
 * Drops the stored result of every formula a list of ops made wrong, or may
 * have.
 *
 * The workbook before the list is compared with the one after it, cell by cell
 * at the same address, so it does not matter which op did what or in which
 * order: a row insert that moves an input away is a change like any other. What
 * reads a changed cell, directly or through other formulas, loses its result.
 * No result is ever computed here.
 *
 * {@see SheetReducer} says what happened to whole sheets, which a comparison
 * cannot tell, and which results came with the ops. Those stay. There is one
 * limit to that: a result that came inside a whole sheet belongs to that sheet
 * as it came, so it goes when a later op changes that sheet under it.
 *
 * When what a formula reads cannot be told ({@see FormulaInputs}), it counts as
 * reading whatever changed: a missing result is calculated again when the file
 * is opened, a wrong one is believed.
 *
 * @internal used by {@see SheetReducer}
 */
final class StoredResults
{
    /** Keys of a sheet that put cells at addresses of their own. */
    private const AUTHORED = ['columns', 'rows', 'totals', 'insert'];

    /** What a change consists of. */
    private const NOTHING = ['any' => false, 'hidden' => false, 'sheets' => [], 'cells' => []];

    /** @var array<int,mixed> the sheets before, renamed as the ops renamed them */
    private array $before = [];

    /** @var list<int|null> by sheet: which of `$before` it is */
    private array $origin = [];

    /** @var list<array<string,bool>> by sheet: the addresses whose result an op brought (true), or a rename dropped (false) */
    private array $given = [];

    /** @var list<array<string,mixed>|null> by sheet: as it came, when an op brought it whole */
    private array $came = [];

    /** A sheet was added, removed, renamed or moved. */
    private bool $rearranged = false;

    /** Names were ambiguous on the way, so no reference can be followed. */
    private bool $ambiguous = false;

    private bool $touched = false;

    /** @param array<string,mixed> $schema */
    public function __construct(array $schema)
    {
        $this->start($schema);
    }

    /**
     * A new workbook, which brings its own results.
     *
     * @param  array<string,mixed>  $schema
     */
    public function start(array $schema): void
    {
        $this->before = is_array($schema['sheets'] ?? null) ? array_values($schema['sheets']) : [];
        $count = count($this->before);
        $this->origin = array_keys($this->before);
        $this->given = $count === 0 ? [] : array_fill(0, $count, []);
        $this->came = $count === 0 ? [] : array_fill(0, $count, null);
        $this->rearranged = $this->ambiguous = $this->touched = false;
    }

    public function touch(): void
    {
        $this->touched = true;
    }

    /** @param array<string,mixed> $sheet */
    public function added(int $at, array $sheet): void
    {
        array_splice($this->origin, $at, 0, [null]);
        array_splice($this->given, $at, 0, [[]]);
        array_splice($this->came, $at, 0, [$sheet]);
        $this->rearranged = $this->touched = true;
    }

    public function removed(int $at): void
    {
        if ($this->origin[$at] !== null) {
            unset($this->before[$this->origin[$at]]);
        }
        array_splice($this->origin, $at, 1);
        array_splice($this->given, $at, 1);
        array_splice($this->came, $at, 1);
        $this->rearranged = true;
    }

    public function moved(int $at, int $to): void
    {
        foreach (['origin', 'given', 'came'] as $list) {
            [$moved] = array_splice($this->$list, $at, 1);
            array_splice($this->$list, $to, 0, [$moved]);
        }
        $this->rearranged = true;
    }

    /** @param array<string,mixed> $sheet */
    public function replaced(int $at, array $sheet): void
    {
        $this->given[$at] = [];
        $this->came[$at] = $sheet;
    }

    /** @param list<array<string,mixed>> $writes `set_cell` ops */
    public function wrote(int $at, array $writes): void
    {
        foreach ($writes as $op) {
            $address = strtoupper(trim((string) ($op['address'] ?? '')));
            if (self::result($op) !== null) {
                $this->given[$at][$address] = true;
            } else {
                unset($this->given[$at][$address]);
            }
        }
    }

    /** @param callable(array<string,mixed>): array<string,mixed> $shift */
    public function shifted(int $at, callable $shift): void
    {
        if ($this->given[$at] !== []) {
            $this->given[$at] = $shift(['cells' => $this->given[$at]])['cells'];
        }
    }

    /**
     * Before a sheet is renamed. A rename takes the references to the sheet
     * along, so the sheets before get it too and nothing looks changed. What
     * already named the new name read nothing until now: its result goes.
     *
     * @param  list<mixed>  $sheets
     * @return list<mixed>
     */
    public function renamed(array $sheets, int $at, string $name): array
    {
        $this->rearranged = true;
        $from = mb_strtolower((string) $sheets[$at]['name'], 'UTF-8');
        $to = mb_strtolower($name, 'UTF-8');

        foreach ($sheets as $i => $sheet) {
            $other = is_array($sheet) ? $sheet['name'] ?? null : null;
            $this->ambiguous = $this->ambiguous || $name === ''
                || ($i !== $at && is_string($other) && in_array(mb_strtolower($other, 'UTF-8'), [$from, $to], true));
        }

        if ($from !== $to && ! $this->ambiguous) {
            foreach ($sheets as $i => $sheet) {
                foreach (self::formulas($sheet) as [$key, $row, $cell]) {
                    if (is_string($cell) || ($row === null && isset($this->given[$i][$key])) || ! str_contains($cell['formula'], '!') || self::result($cell) === null) {
                        continue;
                    }
                    if (in_array($to, array_column((new FormulaInputs($cell['formula']))->ranges, 0), true)) {
                        $sheets[$i] = self::withCell($sheets[$i], $key, $row, self::without($cell));
                        if ($row === null) {
                            $this->given[$i][$key] = false;
                        }
                    }
                }
            }
        }

        $origin = $this->origin[$at];
        if ($origin !== null) {
            $keys = array_keys($this->before);
            $index = (int) array_search($origin, $keys, true);
            $list = SheetReferences::retarget(['sheets' => array_values($this->before)], $index, $name)['sheets'];
            $list[$index]['name'] = $name;
            $this->before = array_combine($keys, $list);
        }

        return $sheets;
    }

    /**
     * The workbook without the results the ops made wrong, and where those were:
     * a sheet's index, and the address, or null for a cell of its `rows`.
     *
     * @param  array<string,mixed>  $schema
     * @return array{0:array<string,mixed>,1:list<array{0:int,1:string|null}>}
     */
    public function settle(array $schema): array
    {
        [$schema, $dropped] = $this->compared($schema);

        foreach ($this->given as $i => $given) {
            foreach (array_keys($given, false, true) as $address) {
                if (self::isFormula($schema['sheets'][$i]['cells'][$address] ?? null)) {
                    $dropped[] = [$i, (string) $address];
                }
            }
        }

        return [$schema, $dropped];
    }

    /**
     * @param  array<string,mixed>  $schema
     * @return array{0:array<string,mixed>,1:list<array{0:int,1:string|null}>}
     */
    private function compared(array $schema): array
    {
        if (! $this->touched || ! is_array($schema['sheets'] ?? null)) {
            return [$schema, []];
        }

        $sheets = $schema['sheets'];
        [$stored, $looks, $formulas] = $this->survey($sheets);
        if (! $stored) {
            return [$schema, []];
        }

        $slots = $this->slots($sheets);
        $change = $this->change($sheets, $slots);
        $later = self::NOTHING;
        foreach ($this->came as $i => $came) {
            if ($came !== null) {
                self::compare($came, $sheets[$i], $i, $later);
            }
        }
        if (! $looks && ! $this->ambiguous && ! $change['any'] && ! $change['hidden'] && ! $later['any']) {
            return [$schema, []];
        }

        $graph = new Dependents($slots, max(count($sheets), $slots === [] ? 0 : max($slots) + 1), self::definedNames($schema), 200_000 + 16 * $formulas);
        $results = [];
        $moved = [];

        foreach ($sheets as $i => $sheet) {
            foreach (self::formulas($sheet) as [$key, $row, $cell]) {
                $at = $row === null ? CellAddress::parse((string) $key) : null;
                $node = $graph->add($i, match (true) {
                    $row !== null => Dependents::SOMEWHERE,
                    self::onGrid($at) => Dependents::position($at[0] + 1, $at[1]),
                    default => Dependents::OFF_GRID,
                }, is_string($cell) ? $cell : $cell['formula']);

                if (($graph->flags($node) & FormulaInputs::PLACE) && $row === null && ! $this->inPlace($i, $key, $cell)) {
                    $moved[$node] = true;
                }
                if (self::result($cell) !== null && ! ($row === null && isset($this->given[$i][$key]))) {
                    $results[] = [$node, $i, $key, $row];
                }
            }
            if (is_array($sheet) && self::has($sheet, 'totals')) {
                $graph->addWholeSheet($i);
            }
        }

        $flags = ($change['any'] ? FormulaInputs::UNKNOWN : 0) | ($change['hidden'] ? FormulaInputs::HIDDEN : 0) | FormulaInputs::LOOK;
        $wrong = $graph->of($flags, $moved, $change['sheets'], $change['cells']);
        $wrongLater = $later['any'] ? $graph->of(FormulaInputs::UNKNOWN, $moved, $later['sheets'], $later['cells']) : [];
        $dropped = [];

        foreach ($results as [$node, $i, $key, $row]) {
            $came = $this->came[$i] !== null;
            if ($came ? ! $later['any'] || ! ($this->ambiguous || isset($wrongLater[$node])) : ! ($this->ambiguous || isset($wrong[$node]))) {
                continue;
            }
            if ($row === null) {
                $schema['sheets'][$i]['cells'][$key] = self::without($schema['sheets'][$i]['cells'][$key]);
            } else {
                $schema['sheets'][$i]['rows'][$row][$key] = self::without($schema['sheets'][$i]['rows'][$row][$key]);
            }
            $dropped[] = [$i, $row === null ? (string) $key : null];
        }

        return [$schema, $dropped];
    }

    /**
     * Whether any result could go, whether any formula reads how cells look, and
     * how many formulas there are.
     *
     * @param  list<mixed>  $sheets
     * @return array{0:bool,1:bool,2:int}
     */
    private function survey(array $sheets): array
    {
        $stored = $looks = false;
        $count = 0;
        foreach ($sheets as $i => $sheet) {
            foreach (self::formulas($sheet) as [$key, $row, $cell]) {
                $count++;
                $stored = $stored || (self::result($cell) !== null && ! ($row === null && isset($this->given[$i][$key])));
                $looks = $looks || FormulaInputs::looks(is_string($cell) ? $cell : $cell['formula']);
            }
        }

        return [$stored, $looks, $count];
    }

    /**
     * The number of each sheet by its name in lower case. Of two with one name a
     * formula reads the first, and nothing is certain.
     *
     * @param  list<mixed>  $sheets
     * @return array<string,int>
     */
    private function slots(array $sheets): array
    {
        $slots = [];
        foreach ($sheets as $i => $sheet) {
            $name = is_array($sheet) ? $sheet['name'] ?? null : null;
            if (! is_string($name)) {
                continue;
            }
            $name = mb_strtolower($name, 'UTF-8');
            if (isset($slots[$name])) {
                $this->ambiguous = true;
            }
            $slots[$name] ??= $i;
        }

        return $slots;
    }

    /**
     * What is not as it was before the ops. Gives every sheet that is gone a
     * number in `$slots`.
     *
     * @param  list<mixed>  $sheets
     * @param  array<string,int>  $slots
     * @return array{any:bool,hidden:bool,sheets:array<int,true>,cells:array<int,list<int>>}
     */
    private function change(array $sheets, array &$slots): array
    {
        $before = $this->slots($this->before);
        $change = self::NOTHING;
        $change['any'] = $this->rearranged;

        foreach ($sheets as $i => $sheet) {
            $origin = $this->origin[$i];
            $name = is_array($sheet) && is_string($sheet['name'] ?? null) ? mb_strtolower($sheet['name'], 'UTF-8') : null;
            if ($origin === null || ($name !== null && ($before[$name] ?? null) !== $origin)) {
                $change['any'] = true;
                $change['sheets'][$i] = true;
            } else {
                self::compare($this->before[$origin], $sheet, $i, $change);
            }
        }

        $next = count($sheets);
        foreach ($before as $name => $_) {
            if (! isset($slots[$name])) {
                $change['any'] = true;
                $change['sheets'][$next] = true;
                $slots[$name] = $next++;
            }
        }

        return $change;
    }

    /** @param array{any:bool,hidden:bool,sheets:array<int,true>,cells:array<int,list<int>>} $change */
    private static function compare(mixed $a, mixed $b, int $sheet, array &$change): void
    {
        $a = is_array($a) ? $a : [];
        $b = is_array($b) ? $b : [];

        if (! self::alike($a, $b, self::AUTHORED)) {
            $change['any'] = true;
            $change['sheets'][$sheet] = true;

            return;
        }
        if (! self::alike($a, $b, ['hiddenRows', 'rowHeights'])) {
            $change['hidden'] = true;
        }

        $cellsA = is_array($a['cells'] ?? null) ? $a['cells'] : [];
        $cellsB = is_array($b['cells'] ?? null) ? $b['cells'] : [];

        foreach ($cellsB as $address => $cell) {
            $was = $cellsA[$address] ?? null;
            if ($was !== $cell && ! self::equal($was, $cell)) {
                self::cellChanged((string) $address, $sheet, $change);
            }
        }
        foreach ($cellsA as $address => $was) {
            if (! isset($cellsB[$address]) && ! self::equal($was, null)) {
                self::cellChanged((string) $address, $sheet, $change);
            }
        }
    }

    /** @param array{any:bool,hidden:bool,sheets:array<int,true>,cells:array<int,list<int>>} $change */
    private static function cellChanged(string $address, int $sheet, array &$change): void
    {
        $at = CellAddress::parse($address);
        if ($at !== null) {
            $change['any'] = true;
            if (self::onGrid($at)) {
                $change['cells'][$sheet][] = Dependents::position($at[0] + 1, $at[1]);
            }
        }
    }

    /**
     * @param  array<string,mixed>  $a
     * @param  array<string,mixed>  $b
     * @param  list<string>  $keys
     */
    private static function alike(array $a, array $b, array $keys): bool
    {
        foreach ($keys as $key) {
            $x = $a[$key] ?? [];
            $y = $b[$key] ?? [];
            try {
                if ($x !== $y && ! SheetDiff::same($x, $y)) {
                    return false;
                }
            } catch (JsonException) {
                return false;
            }
        }

        return true;
    }

    /** Whether a formula at this address, with this result, was there before the ops. */
    private function inPlace(int $sheet, int|string $address, mixed $cell): bool
    {
        $origin = $this->origin[$sheet];
        $was = $this->came[$sheet] ?? ($origin === null ? null : $this->before[$origin] ?? null);

        return self::equal($was['cells'][$address] ?? null, $cell);
    }

    /** Whether two cells hold the same, as a formula sees them: their look does not count. */
    private static function equal(mixed $a, mixed $b): bool
    {
        [$formulaA, $valueA, $kindA] = self::seen($a);
        [$formulaB, $valueB, $kindB] = self::seen($b);

        return $formulaA === $formulaB && $kindA === $kindB
            && ($valueA === $valueB || ((is_int($valueA) || is_float($valueA)) && (is_int($valueB) || is_float($valueB)) && $valueA == $valueB));
    }

    /**
     * A cell's formula, its value (the stored result of a formula), and how text
     * in it is read: a bare "007" is a number, a date format makes "2026-05-01"
     * a day.
     *
     * @return array{0:?string,1:mixed,2:string}
     */
    private static function seen(mixed $cell): array
    {
        if (! is_array($cell)) {
            return self::isFormula($cell) ? [ltrim($cell, '='), null, ''] : [null, $cell, is_string($cell) ? 'bare' : ''];
        }
        $formula = self::isFormula($cell) ? ltrim($cell['formula'], '=') : null;
        $value = $formula === null ? $cell['value'] ?? null : self::result($cell);
        $format = is_string($value) && is_array($cell['format'] ?? null) ? $cell['format']['displayFormat'] ?? null : null;

        return [$formula, $value, $format === 'date' || $format === 'datetime' ? 'date' : ''];
    }

    /** A bare "=..." is a formula; in an object cell only `formula` is. */
    private static function isFormula(mixed $cell): bool
    {
        return is_array($cell) ? is_string($cell['formula'] ?? null) : is_string($cell) && strlen($cell) > 1 && $cell[0] === '=';
    }

    /** What the writer stores as a formula's result: `computedValue`, or else `value`. */
    private static function result(mixed $cell): mixed
    {
        return is_array($cell) && is_string($cell['formula'] ?? null) ? $cell['computedValue'] ?? $cell['value'] ?? null : null;
    }

    /**
     * A formula cell without its stored result.
     *
     * @param  array<string,mixed>  $cell
     * @return array<string,mixed>
     */
    public static function without(array $cell): array
    {
        unset($cell['computedValue']);
        if (isset($cell['value'])) {
            $cell['value'] = null;
        }

        return $cell;
    }

    /**
     * Every formula of a sheet: its key in `cells`, or its row and key in
     * `rows`, and the cell.
     *
     * @return \Generator<int,array{0:int|string,1:int|string|null,2:mixed}>
     */
    private static function formulas(mixed $sheet): \Generator
    {
        if (! is_array($sheet)) {
            return;
        }
        foreach (is_array($sheet['cells'] ?? null) ? $sheet['cells'] : [] as $address => $cell) {
            if (self::isFormula($cell)) {
                yield [$address, null, $cell];
            }
        }
        foreach (is_array($sheet['rows'] ?? null) ? $sheet['rows'] : [] as $r => $row) {
            foreach (is_array($row) ? $row : [] as $key => $cell) {
                if (self::isFormula($cell)) {
                    yield [$key, $r, $cell];
                }
            }
        }
    }

    /**
     * @param  array<string,mixed>  $sheet
     * @param  array<string,mixed>  $cell
     * @return array<string,mixed>
     */
    private static function withCell(array $sheet, int|string $key, int|string|null $row, array $cell): array
    {
        if ($row === null) {
            $sheet['cells'][$key] = $cell;
        } else {
            $sheet['rows'][$row][$key] = $cell;
        }

        return $sheet;
    }

    /** @param array<string,mixed> $sheet */
    private static function has(array $sheet, string $key): bool
    {
        return is_array($sheet[$key] ?? null) && $sheet[$key] !== [];
    }

    /** @param array{0:int,1:int}|null $at */
    private static function onGrid(?array $at): bool
    {
        return $at !== null && $at[0] < FormulaInputs::LAST_COLUMN && $at[1] >= 1 && $at[1] <= FormulaInputs::LAST_ROW;
    }

    /**
     * What each defined name means, by its name in lower case. A name that is
     * there twice belongs to one sheet or another, and the list does not say.
     *
     * @param  array<string,mixed>  $schema
     * @return array<string,string|null>
     */
    private static function definedNames(array $schema): array
    {
        $names = [];
        foreach (is_array($schema['definedNames'] ?? null) ? $schema['definedNames'] : [] as $name) {
            if (is_array($name) && is_string($name['name'] ?? null)) {
                $key = strtolower($name['name']);
                $names[$key] = is_string($name['ref'] ?? null) && ! array_key_exists($key, $names) ? $name['ref'] : null;
            }
        }

        return $names;
    }
}
