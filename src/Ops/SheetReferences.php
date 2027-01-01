<?php

declare(strict_types=1);

namespace HolySheet\Ops;

/**
 * Every place in a schema that names a sheet: formulas, chart ranges, the
 * source of a dropdown, defined names and `activeSheet`. A sheet is known by
 * its name alone, so a rename that leaves these behind makes each of them read
 * nothing, and later read whichever sheet gets the old name next.
 *
 * Only these fields change. A text, a title or a comment that mentions the
 * sheet stays as it is, and so does text inside a formula's quotes.
 *
 * @internal used by {@see SheetReducer}
 */
final class SheetReferences
{
    /** A name a formula can hold without quotes. ASCII, as {@see \HolySheet\Schema\FormulaLinter} reads it. */
    private const PLAIN = '/^[A-Za-z_][A-Za-z0-9_.]*$/D';

    /** A plain name that is also a cell (`Q1`, `R1C1`) or a value, so it needs quotes. */
    private const AMBIGUOUS = '/^(?:[a-z]{1,3}[0-9]+|r[0-9]*(?:c[0-9]*)?|c[0-9]*|true|false)$/Di';

    /** What one run of an unquoted sheet name is made of, `One:Three` included. */
    private const NAME_BYTES = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_.:';

    /** What an address is made of. */
    private const ADDRESS_BYTES = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789$';

    private readonly string $from;

    private function __construct(private readonly string $exact, private readonly ?string $to)
    {
        $this->from = mb_strtolower($exact, 'UTF-8');
    }

    /**
     * The schema with every reference to the sheet at `$at` naming `$to`
     * instead, or saying `#REF!` for null. The sheet itself is not renamed or
     * removed here.
     *
     * @param  array<string,mixed>  $schema  with `sheets` a list
     * @return array<string,mixed>
     */
    public static function retarget(array $schema, int $at, ?string $to): array
    {
        $exact = $schema['sheets'][$at]['name'] ?? null;
        if (! is_string($exact) || $exact === '' || $to === '' || $to === $exact) {
            return $schema;
        }

        $self = new self($exact, $to);

        // Of two sheets with one name, a formula reads the first.
        foreach ($schema['sheets'] as $i => $sheet) {
            if ($i === $at) {
                break;
            }
            if (is_array($sheet) && is_string($sheet['name'] ?? null) && $self->names($sheet['name'])) {
                return $schema;
            }
        }

        foreach ($schema['sheets'] as $i => $sheet) {
            if (is_array($sheet)) {
                $schema['sheets'][$i] = $self->sheet($sheet);
            }
        }

        if (is_array($schema['definedNames'] ?? null)) {
            foreach ($schema['definedNames'] as $i => $name) {
                if (is_array($name) && is_string($name['ref'] ?? null)) {
                    $schema['definedNames'][$i]['ref'] = $self->formula($name['ref']);
                }
            }
        }

        return $self->activeSheet($schema);
    }

    /**
     * @param  array<string,mixed>  $schema
     * @return array<string,mixed>
     */
    private function activeSheet(array $schema): array
    {
        $active = $schema['activeSheet'] ?? null;
        $name = is_array($active) ? ($active['name'] ?? null) : $active;
        if ($name !== $this->exact) {
            return $schema;
        }
        if ($this->to === null) {
            unset($schema['activeSheet']);
        } elseif (is_array($active)) {
            $schema['activeSheet']['name'] = $this->to;
        } else {
            $schema['activeSheet'] = $this->to;
        }

        return $schema;
    }

    /**
     * @param  array<string,mixed>  $sheet
     * @return array<string,mixed>
     */
    private function sheet(array $sheet): array
    {
        if (is_array($sheet['cells'] ?? null)) {
            foreach ($sheet['cells'] as $address => $cell) {
                $sheet['cells'][$address] = $this->cell($cell);
            }
        }

        if (is_array($sheet['rows'] ?? null)) {
            foreach ($sheet['rows'] as $i => $row) {
                if (is_array($row)) {
                    foreach ($row as $key => $cell) {
                        $sheet['rows'][$i][$key] = $this->cell($cell);
                    }
                }
            }
        }

        if (is_array($sheet['columns'] ?? null)) {
            foreach ($sheet['columns'] as $i => $column) {
                if (is_array($column) && is_array($column['validation'] ?? null)) {
                    $sheet['columns'][$i]['validation'] = $this->rangeAt($column['validation'], 'source');
                }
            }
        }

        if (is_array($sheet['dataValidations'] ?? null)) {
            foreach ($sheet['dataValidations'] as $i => $rule) {
                if (is_array($rule)) {
                    $sheet['dataValidations'][$i] = $this->rangeAt($rule, 'source');
                }
            }
        }

        if (is_array($sheet['charts'] ?? null)) {
            foreach ($sheet['charts'] as $i => $chart) {
                if (! is_array($chart)) {
                    continue;
                }
                $chart = $this->rangeAt($chart, 'categories');
                if (is_array($chart['series'] ?? null)) {
                    foreach ($chart['series'] as $j => $series) {
                        if (is_array($series)) {
                            $chart['series'][$j] = $this->rangeAt($series, 'values');
                        }
                    }
                }
                $sheet['charts'][$i] = $chart;
            }
        }

        return $sheet;
    }

    /** A cell as `cells` and `rows` hold one: a bare "=..." is a formula, `{"value": "=..."}` is text. */
    private function cell(mixed $cell): mixed
    {
        if (is_string($cell)) {
            return str_starts_with($cell, '=') ? $this->formula($cell) : $cell;
        }
        if (! is_array($cell) || ! is_string($cell['formula'] ?? null)) {
            return $cell;
        }
        $formula = $this->formula($cell['formula']);
        if ($formula !== $cell['formula']) {
            $cell['formula'] = $formula;
            // A rename leaves the result as it was. Without the sheet there is none.
            if ($this->to === null) {
                $cell = StoredResults::without($cell);
            }
        }

        return $cell;
    }

    /**
     * @param  array<string,mixed>  $holder
     * @return array<string,mixed>
     */
    private function rangeAt(array $holder, string $key): array
    {
        if (is_string($holder[$key] ?? null)) {
            $holder[$key] = $this->range($holder[$key]);
        }

        return $holder;
    }

    /** One range, read as {@see \HolySheet\Workbook\ChartRange} does: the sheet is all before the last "!". */
    private function range(string $text): string
    {
        $bang = strrpos($text, '!');
        if ($bang === false) {
            return $text;
        }
        $name = trim(substr($text, 0, $bang));
        $quoted = strlen($name) >= 2 && $name[0] === "'" && str_ends_with($name, "'");
        if ($quoted) {
            $name = str_replace("''", "'", substr($name, 1, -1));
        }

        return $this->names($name) ? $this->prefix($this->to, $quoted).substr($text, $bang + 1) : $text;
    }

    /**
     * One formula, in a single pass over its bytes. A quote that never closes
     * ends the pass: what follows it is not a formula.
     */
    private function formula(string $text): string
    {
        if (! str_contains($text, '!')) {
            return $text;
        }

        $out = '';
        $done = 0;
        $i = 0;
        $length = strlen($text);

        while ($i < $length) {
            $char = $text[$i];

            if ($char === '"') {
                // A doubled quote inside the text closes it and opens it again.
                $end = strpos($text, '"', $i + 1);
                if ($end === false) {
                    break;
                }
                $i = $end + 1;

                continue;
            }

            if ($char === '#' && strtoupper(substr($text, $i, 5)) === '#REF!') {
                $i = self::afterAddress($text, $i + 5);

                continue;
            }

            $start = $i;
            $quoted = $char === "'";
            if ($quoted) {
                $i = self::closingQuote($text, $i + 1);
                if ($i === null) {
                    break;
                }
                $name = str_replace("''", "'", substr($text, $start + 1, $i - $start - 2));
            } elseif (self::isNameByte($char)) {
                $i += strspn($text, self::NAME_BYTES, $i);
                while ($i < $length && ord($text[$i]) > 127) {
                    $i++;
                    $i += strspn($text, self::NAME_BYTES, $i);
                }
                $name = substr($text, $start, $i - $start);
            } else {
                $i++;

                continue;
            }

            if ($i >= $length || $text[$i] !== '!') {
                continue;
            }
            $i++;

            // `[Book.xlsx]Two!A1` is a sheet of another file.
            if ($start === 0 || $text[$start - 1] !== ']') {
                $prefix = $this->replacement($name, $quoted);
                if ($prefix !== null) {
                    $out .= substr($text, $done, $start - $done).$prefix;
                    $done = $i;
                }
            }
            $i = self::afterAddress($text, $i);
        }

        return $done === 0 ? $text : $out.substr($text, $done);
    }

    /** What stands in place of one sheet name and its "!"; null when it names another sheet. */
    private function replacement(string $name, bool $quoted): ?string
    {
        if ($this->names($name)) {
            return $this->prefix($this->to, $quoted);
        }
        // `One:Three!A1`, the same cell on several sheets.
        $ends = explode(':', $name);
        if (count($ends) !== 2 || ! ($this->names($ends[0]) || $this->names($ends[1]))) {
            return null;
        }

        return $this->prefix($this->to === null ? null : implode(':', array_map(
            fn (string $end): string => $this->names($end) ? (string) $this->to : $end,
            $ends,
        )), $quoted);
    }

    private function names(string $name): bool
    {
        return mb_strtolower($name, 'UTF-8') === $this->from;
    }

    private function prefix(?string $name, bool $quoted): string
    {
        if ($name === null) {
            return '#REF!';
        }
        foreach ($quoted ? [] : explode(':', $name) as $part) {
            if (preg_match(self::PLAIN, $part) !== 1 || preg_match(self::AMBIGUOUS, $part) === 1) {
                $quoted = true;
            }
        }

        return $quoted ? "'".str_replace("'", "''", $name)."'!" : $name.'!';
    }

    /** The position after an address and the ":" of a range, so `Two!A1:Two!B2` names Two twice. */
    private static function afterAddress(string $text, int $i): int
    {
        $i += strspn($text, self::ADDRESS_BYTES, $i);

        return $i < strlen($text) && $text[$i] === ':' ? $i + 1 : $i;
    }

    /** The position after the quote that closes a sheet name; '' inside the name is one quote. */
    private static function closingQuote(string $text, int $i): ?int
    {
        while (($i = strpos($text, "'", $i)) !== false) {
            if (($text[$i + 1] ?? '') !== "'") {
                return $i + 1;
            }
            $i += 2;
        }

        return null;
    }

    private static function isNameByte(string $char): bool
    {
        return ord($char) > 127 || str_contains(self::NAME_BYTES, $char);
    }
}
