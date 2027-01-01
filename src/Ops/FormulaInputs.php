<?php

declare(strict_types=1);

namespace HolySheet\Ops;

use HolySheet\Schema\FormulaLinter;

/**
 * What one formula reads: the cells, ranges and names in its text. Nothing is
 * evaluated.
 *
 * Anything that cannot be told from the text alone is {@see self::UNKNOWN}: a
 * function that is not in {@see self::FUNCTIONS} (INDIRECT, OFFSET, NOW, RAND,
 * an add-in's), a table or external reference, `One:Three!A1`, a spilled range,
 * a range that ends in a function, and text that is not a formula.
 *
 * @internal used by {@see StoredResults}
 */
final class FormulaInputs
{
    /** What it reads cannot be told. */
    public const UNKNOWN = 1;

    /** It also reads which rows are hidden. */
    public const HIDDEN = 2;

    /** It also reads how cells look (CELL). */
    public const LOOK = 4;

    /** Its result depends on the cell it is in. */
    public const PLACE = 8;

    /** Not every reference in it is absolute and names its sheet, so as a defined name it means something else in each cell. */
    public const RELATIVE = 16;

    public const LAST_ROW = 1048576;

    public const LAST_COLUMN = 16384;

    /** The sheet that `#REF!A1` names, as the tokenizer reads it. */
    public const LOST_SHEET = '#ref?';

    /** The longest formula a spreadsheet takes. */
    private const MAX_LENGTH = 8192;

    /**
     * The functions whose result is decided by what is between their brackets,
     * each with the arguments that take a range whole, as bits (argument 0 is
     * bit 0, -1 is all of them). A range anywhere else gives the formula the
     * one cell of it in line with the formula.
     */
    private const FUNCTIONS = [
        'SUM' => -1, 'AVERAGE' => -1, 'AVG' => -1, 'AVERAGEA' => -1, 'COUNT' => -1, 'COUNTA' => -1, 'COUNTBLANK' => -1,
        'MIN' => -1, 'MAX' => -1, 'MINA' => -1, 'MAXA' => -1, 'PRODUCT' => -1, 'MEDIAN' => -1, 'MODE' => -1, 'MODE.SNGL' => -1,
        'STDEV' => -1, 'STDEV.S' => -1, 'STDEV.P' => -1, 'STDEVP' => -1, 'STDEVA' => -1, 'STDEVPA' => -1,
        'VAR' => -1, 'VAR.S' => -1, 'VAR.P' => -1, 'VARP' => -1, 'VARA' => -1, 'VARPA' => -1,
        'SUMSQ' => -1, 'SUMPRODUCT' => -1, 'AND' => -1, 'OR' => -1, 'XOR' => -1, 'GEOMEAN' => -1, 'HARMEAN' => -1,
        'AVEDEV' => -1, 'DEVSQ' => -1, 'GCD' => -1, 'LCM' => -1, 'CONCAT' => -1, 'CORREL' => -1, 'PEARSON' => -1,
        'SLOPE' => -1, 'INTERCEPT' => -1, 'RSQ' => -1, 'SUMX2MY2' => -1, 'SUMX2PY2' => -1, 'SUMXMY2' => -1, 'ROWS' => -1, 'COLUMNS' => -1,
        'TEXTJOIN' => -4, 'NPV' => -2, 'SUBTOTAL' => -2, 'AGGREGATE' => -4,
        'IRR' => 1, 'MIRR' => 1, 'XIRR' => 3, 'XNPV' => 6, 'LARGE' => 1, 'SMALL' => 1, 'TRIMMEAN' => 1,
        'PERCENTILE' => 1, 'PERCENTILE.INC' => 1, 'PERCENTILE.EXC' => 1, 'PERCENTRANK' => 1,
        'QUARTILE' => 1, 'QUARTILE.INC' => 1, 'QUARTILE.EXC' => 1, 'RANK' => 2, 'RANK.EQ' => 2, 'RANK.AVG' => 2,
        'SUMIF' => 5, 'AVERAGEIF' => 5, 'COUNTIF' => 1,
        'SUMIFS' => 0x2AAAAAAB, 'AVERAGEIFS' => 0x2AAAAAAB, 'MAXIFS' => 0x2AAAAAAB, 'MINIFS' => 0x2AAAAAAB, 'COUNTIFS' => 0x15555555,
        'VLOOKUP' => 2, 'HLOOKUP' => 2, 'LOOKUP' => 6, 'XLOOKUP' => 6, 'MATCH' => 2, 'XMATCH' => 2, 'INDEX' => 1,
        'IF' => 0, 'IFERROR' => 0, 'IFNA' => 0, 'IFS' => 0, 'SWITCH' => 0, 'CHOOSE' => 0, 'NOT' => 0, 'TRUE' => 0, 'FALSE' => 0, 'NA' => 0,
        'ABS' => 0, 'SIGN' => 0, 'SQRT' => 0, 'EXP' => 0, 'LN' => 0, 'LOG' => 0, 'LOG10' => 0, 'POWER' => 0, 'MOD' => 0, 'INT' => 0, 'TRUNC' => 0,
        'ROUND' => 0, 'ROUNDUP' => 0, 'ROUNDDOWN' => 0, 'MROUND' => 0, 'CEILING' => 0, 'CEILING.MATH' => 0, 'FLOOR' => 0, 'FLOOR.MATH' => 0,
        'EVEN' => 0, 'ODD' => 0, 'FACT' => 0, 'COMBIN' => 0, 'PERMUT' => 0, 'QUOTIENT' => 0, 'PI' => 0, 'DEGREES' => 0, 'RADIANS' => 0,
        'SIN' => 0, 'COS' => 0, 'TAN' => 0, 'ASIN' => 0, 'ACOS' => 0, 'ATAN' => 0, 'ATAN2' => 0, 'SINH' => 0, 'COSH' => 0, 'TANH' => 0,
        'LEN' => 0, 'LEFT' => 0, 'RIGHT' => 0, 'MID' => 0, 'UPPER' => 0, 'LOWER' => 0, 'PROPER' => 0, 'TRIM' => 0, 'CLEAN' => 0,
        'SUBSTITUTE' => 0, 'REPLACE' => 0, 'FIND' => 0, 'SEARCH' => 0, 'REPT' => 0, 'TEXT' => 0, 'VALUE' => 0, 'NUMBERVALUE' => 0, 'EXACT' => 0,
        'CHAR' => 0, 'CODE' => 0, 'UNICHAR' => 0, 'UNICODE' => 0, 'FIXED' => 0, 'DOLLAR' => 0, 'T' => 0, 'N' => 0, 'CONCATENATE' => 0, 'HYPERLINK' => 0,
        'DATE' => 0, 'TIME' => 0, 'DATEVALUE' => 0, 'TIMEVALUE' => 0, 'YEAR' => 0, 'MONTH' => 0, 'DAY' => 0, 'HOUR' => 0, 'MINUTE' => 0, 'SECOND' => 0,
        'WEEKDAY' => 0, 'WEEKNUM' => 0, 'ISOWEEKNUM' => 0, 'EDATE' => 0, 'EOMONTH' => 0, 'DAYS' => 0, 'DAYS360' => 0, 'DATEDIF' => 0, 'YEARFRAC' => 0,
        'NETWORKDAYS' => 4, 'WORKDAY' => 4, 'NETWORKDAYS.INTL' => 8, 'WORKDAY.INTL' => 8,
        'ISBLANK' => 0, 'ISNUMBER' => 0, 'ISTEXT' => 0, 'ISNONTEXT' => 0, 'ISLOGICAL' => 0, 'ISERROR' => 0, 'ISERR' => 0, 'ISNA' => 0,
        'ISEVEN' => 0, 'ISODD' => 0, 'ERROR.TYPE' => 0, 'TYPE' => 0, 'ROW' => 0, 'COLUMN' => 0,
        'PMT' => 0, 'IPMT' => 0, 'PPMT' => 0, 'PV' => 0, 'FV' => 0, 'RATE' => 0, 'NPER' => 0, 'SLN' => 0, 'SYD' => 0, 'DB' => 0, 'DDB' => 0,
        'EFFECT' => 0, 'NOMINAL' => 0,
    ];

    /** @var list<array{type:string, value:string}> */
    private array $tokens = [];

    public int $flags = 0;

    /**
     * Sheet name (lower case; null for the formula's own sheet), then first
     * column, first row, last column, last row, all from 1.
     *
     * @var list<array{0:?string,1:int,2:int,3:int,4:int}>
     */
    public array $ranges = [];

    /** @var list<string> names it uses, in lower case */
    public array $names = [];

    public function __construct(string $formula)
    {
        $formula = ltrim($formula, '=');
        // Empty is what a follower of a shared formula reads as.
        $tokens = trim($formula) === '' || self::tooLong($formula) ? null : FormulaLinter::tokens(self::quoteNames($formula));

        if ($tokens === null) {
            $this->flags = self::UNKNOWN;
        } else {
            $this->tokens = $tokens;
            if (! $this->scan()) {
                $this->flags |= self::UNKNOWN;
            }
            $this->tokens = [];
        }
        if (self::looks($formula)) {
            $this->flags |= self::LOOK;
        }
        if ($this->flags & self::UNKNOWN) {
            $this->ranges = $this->names = [];
        }
    }

    /** Whether it reads how cells look, which CELL does. */
    public static function looks(string $formula): bool
    {
        return preg_match('/CELL[ ]*[(]/i', $formula) === 1;
    }

    private static function tooLong(string $formula): bool
    {
        $bytes = strlen($formula);

        return $bytes > self::MAX_LENGTH && ($bytes > 4 * self::MAX_LENGTH || mb_strlen($formula, 'UTF-8') > self::MAX_LENGTH);
    }

    /** `Übersicht!A1` as `'Übersicht'!A1`: the tokenizer takes letters outside ASCII in quotes only. */
    private static function quoteNames(string $formula): string
    {
        if (preg_match('/[\x80-\xff]/', $formula) !== 1) {
            return $formula;
        }

        return preg_replace_callback(
            '/"[^"]*"|\'[^\']*\'|([A-Za-z0-9_.\x80-\xff]+)!/',
            static fn (array $m): string => isset($m[1]) ? "'".$m[1]."'!" : $m[0],
            $formula,
        ) ?? $formula;
    }

    /** False when what the formula reads cannot be told. */
    private function scan(): bool
    {
        /** @var list<array{name:?string,mask:int,arg:int,shapes:array<int,array{0:int,1:int}>}> $open the brackets around this token */
        $open = [];
        $n = count($this->tokens);
        $i = 0;

        while ($i < $n) {
            ['type' => $type, 'value' => $value] = $this->tokens[$i];

            if ($type === 'OP') {
                switch ($value) {
                    case ':':
                    case '!':
                        return false;
                    case '(':
                        $open[] = ['name' => null, 'mask' => 0, 'arg' => 0, 'shapes' => []];
                        break;
                    case ',':
                        if ($open === []) {
                            return false;
                        }
                        $open[count($open) - 1]['arg']++;
                        break;
                    case ')':
                        $call = array_pop($open);
                        if ($call === null) {
                            return false;
                        }
                        // The cells these add up are as many as the cells they
                        // test, however many the third argument names.
                        if (($call['name'] === 'SUMIF' || $call['name'] === 'AVERAGEIF') && $call['arg'] > 1
                            && (! isset($call['shapes'][0], $call['shapes'][2]) || $call['shapes'][0] !== $call['shapes'][2])) {
                            return false;
                        }
                        break;
                }
                $i++;

                continue;
            }

            if ($type === 'STRING') {
                $i++;

                continue;
            }

            if ($type === 'IDENT' && $this->isOp($i + 1, '(')) {
                $name = preg_replace('/^(?:_XLFN\.)?(?:_XLWS\.)?/', '', strtoupper($value));
                $mask = self::FUNCTIONS[$name] ?? null;
                if ($mask === null) {
                    return false;
                }
                if ($name === 'ROW' || $name === 'COLUMN') {
                    $this->flags |= self::PLACE;
                } elseif ($name === 'SUBTOTAL' || $name === 'AGGREGATE') {
                    $this->flags |= self::HIDDEN;
                }
                $open[] = ['name' => $name, 'mask' => $mask, 'arg' => 0, 'shapes' => []];
                $i += 2;

                continue;
            }

            if ($type === 'NUMBER' && ! $this->isOp($i + 1, ':')) {
                // 1E-3 is read as 1, E, -, 3.
                $next = $this->tokens[$i + 1] ?? null;
                $i += $next !== null && $next['type'] === 'IDENT' && preg_match('/^[Ee][0-9]*$/D', $next['value']) === 1 ? 2 : 1;

                continue;
            }

            $end = $this->operand($i, $shape);
            if ($end === null) {
                return false;
            }

            if ($shape !== [1, 1]) {
                $top = count($open) - 1;
                $arg = $open[$top]['arg'] ?? 0;
                $alone = $top >= 0 && $open[$top]['name'] !== null
                    && ($this->isOp($i - 1, '(') || $this->isOp($i - 1, ','))
                    && ($this->isOp($end, ')') || $this->isOp($end, ','));
                if (! $alone || ! ($arg < 30 ? ($open[$top]['mask'] >> $arg) & 1 : $open[$top]['mask'] < 0)) {
                    $this->flags |= self::PLACE;
                }
            }
            if ($open !== [] && $shape !== null && ($this->isOp($end, ')') || $this->isOp($end, ','))
                && ($this->isOp($i - 1, '(') || $this->isOp($i - 1, ','))) {
                $open[count($open) - 1]['shapes'][$open[count($open) - 1]['arg']] = $shape;
            }
            $i = $end;
        }

        return $open === [];
    }

    /**
     * One reference, name or logical value starting at token `$i`. Returns the
     * position after it, null for one that cannot be read. `$shape` is columns
     * and rows, null for a name.
     *
     * @param-out array{0:int,1:int}|null $shape
     */
    private function operand(int $i, ?array &$shape): ?int
    {
        $shape = [1, 1];
        $sheet = null;
        if ($this->isOp($i + 1, '!')) {
            $sheet = $this->sheetName($i);
            if ($sheet === null) {
                return null;
            }
            $i += 2;
        }

        $first = $this->end($i);

        if ($this->isOp($i + 1, ':')) {
            $i += 2;
            if ($this->isOp($i + 1, '!')) {
                // Two!A1:Two!B2
                if ($sheet === null || $this->sheetName($i) !== $sheet) {
                    return null;
                }
                $i += 2;
            }
            $second = $this->end($i);
            if ($first === null || $second === null || ($first[0] === null) !== ($second[0] === null) || ($first[1] === null) !== ($second[1] === null)) {
                return null;
            }
            $this->range($sheet, $first, $second, $shape);

            return $i + 1;
        }

        if ($first !== null && $first[0] !== null && $first[1] !== null) {
            $this->range($sheet, $first, $first, $shape);

            return $i + 1;
        }

        $token = $this->tokens[$i] ?? null;
        if ($sheet !== null || $token === null || $token['type'] !== 'IDENT') {
            return null;
        }
        $name = strtolower($token['value']);
        if ($name !== 'true' && $name !== 'false') {
            $this->names[] = $name;
            $shape = null;
        }

        return $i + 1;
    }

    /**
     * @param  array{0:?int,1:?int,2:bool}  $a
     * @param  array{0:?int,1:?int,2:bool}  $b
     * @param-out array{0:int,1:int} $shape
     */
    private function range(?string $sheet, array $a, array $b, ?array &$shape): void
    {
        $c1 = min($a[0] ?? 1, $b[0] ?? 1);
        $c2 = max($a[0] ?? self::LAST_COLUMN, $b[0] ?? self::LAST_COLUMN);
        $r1 = min($a[1] ?? 1, $b[1] ?? 1);
        $r2 = max($a[1] ?? self::LAST_ROW, $b[1] ?? self::LAST_ROW);
        $this->ranges[] = [$sheet, $c1, $r1, $c2, $r2];
        $shape = [$c2 - $c1 + 1, $r2 - $r1 + 1];
        if ($sheet === null || ! $a[2] || ! $b[2]) {
            $this->flags |= self::RELATIVE;
        }
    }

    /**
     * One end of a reference: column and row from 1, null for the one that is
     * not there (`A` in A:C, `2` in 2:5), and whether it is absolute.
     *
     * @return array{0:?int,1:?int,2:bool}|null
     */
    private function end(int $i): ?array
    {
        $token = $this->tokens[$i] ?? null;
        if ($token === null || ($token['type'] !== 'IDENT' && $token['type'] !== 'NUMBER')
            || preg_match('/^(\$?)([A-Za-z]{0,3})(\$?)([0-9]{0,7})$/D', $token['value'], $m) !== 1) {
            return null;
        }
        [, $d1, $letters, $d2, $digits] = $m;
        // `$5` puts its one $ in the first group, `A$` has one too many.
        if ($letters === '' ? ($digits === '' || $d2 !== '') : ($digits === '' && $d2 !== '')) {
            return null;
        }
        $column = $row = null;
        if ($letters !== '') {
            $column = 0;
            foreach (str_split(strtoupper($letters)) as $letter) {
                $column = $column * 26 + ord($letter) - 64;
            }
            if ($column > self::LAST_COLUMN) {
                return null;
            }
        }
        if ($digits !== '') {
            $row = (int) $digits;
            if ($row < 1 || $row > self::LAST_ROW) {
                return null;
            }
        }

        return [$column, $row, $d1 !== '' && ($letters === '' || $digits === '' || $d2 !== '')];
    }

    /** The sheet named by token `$i`, in lower case. Null for another file's, or several. */
    private function sheetName(int $i): ?string
    {
        $token = $this->tokens[$i] ?? null;
        if ($token === null || ($token['type'] !== 'SHEET' && $token['type'] !== 'IDENT')) {
            return null;
        }
        $name = $token['value'];
        if ($name[0] === "'") {
            $name = str_replace("''", "'", substr($name, 1, -1));
        }

        return strpbrk($name, '[:') !== false ? null : mb_strtolower($name, 'UTF-8');
    }

    private function isOp(int $i, string $value): bool
    {
        return isset($this->tokens[$i]) && $this->tokens[$i]['type'] === 'OP' && $this->tokens[$i]['value'] === $value;
    }
}
