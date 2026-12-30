<?php

declare(strict_types=1);

namespace HolySheet\Reader;

use DOMElement;
use HolySheet\Reader\Format\DateInverter;
use HolySheet\Schema\DataValidations;
use HolySheet\Workbook\CellAddress;
use HolySheet\Workbook\ChartRange;
use SimpleXMLElement;

/**
 * A worksheet's data validations, in the normal form the writer takes
 * (`Schema\DataValidations::normalize`).
 *
 * Both places a file keeps them are read: `<dataValidations>`, and the
 * extension list Excel puts a rule in when it names another sheet
 * (`<x14:dataValidation>`, whose formulas are `<xm:f>` and whose cells are
 * `<xm:sqref>`). Elements are matched by local name, as the ports match them.
 *
 * A rule is returned only when the schema can say the same thing. The types
 * the schema has no name for (time, custom), a bound that is a formula, a list
 * that is computed: each is LEFT OUT, never approximated. This is the place
 * that would name them if a read ever reports what it left out.
 *
 * @internal
 */
final class DataValidationsParser
{
    private const CELLS = '/^(\$?)([A-Z]{1,3})(\$?)([0-9]{1,7})(?::(\$?)([A-Z]{1,3})(\$?)([0-9]{1,7}))?$/iD';

    private const COLUMNS = '/^(\$?)([A-Z]{1,3}):(\$?)([A-Z]{1,3})$/iD';

    private const ROWS = '/^(\$?)([0-9]{1,7}):(\$?)([0-9]{1,7})$/D';

    private const NUMBER = '/^[+-]?(?:[0-9]{1,310}(?:\.[0-9]{0,40})?|\.[0-9]{1,40})(?:E[+-]?[0-9]{1,3})?$/iD';

    /**
     * @param  list<string>  $sheetNames  the sheets being read: a list held on any other is left out
     * @param  array<string,string>  $definedNames  what a name of this sheet's own means, by its lower-cased (ASCII) name
     * @param  array<string,string>  $workbookNames  the same for the whole workbook, where the sheet has no such name
     * @return list<array<string,mixed>>
     */
    public static function parse(SimpleXMLElement $worksheet, string $ownSheet, array $sheetNames, array $definedNames, bool $date1904, ?ReadLimits $limits = null, array $workbookNames = []): array
    {
        $root = dom_import_simplexml($worksheet);
        $elements = self::children(self::child($root, 'dataValidations'), 'dataValidation');
        foreach (self::children(self::child($root, 'extLst'), 'ext') as $ext) {
            foreach (self::children(self::child($ext, 'dataValidations'), 'dataValidation') as $el) {
                $elements[] = $el;
            }
        }

        $known = array_fill_keys($sheetNames, true);
        $out = [];
        foreach ($elements as $el) {
            $cells = $el->hasAttribute('sqref') ? $el->getAttribute('sqref') : (self::child($el, 'sqref')?->textContent ?? '');
            $cells = trim(strtr($cells, "\t\r\n", '   '), ' ');
            // One rule per range, counted before any is built.
            $count = (int) preg_match_all('/[^ ]+/', $cells);
            $limits?->dataValidations($count);
            if ($count === 0) {
                continue;
            }
            $ranges = [];
            foreach (explode(' ', $cells) as $range) {
                if (preg_match(self::CELLS, $range) === 1 && ($sqref = DataValidations::sqref($range)) !== null) {
                    $ranges[] = $sqref;
                }
            }
            if ($ranges === []) {
                continue;
            }
            $rule = self::rule($el, $count === 1 ? $ranges[0] : null, $ownSheet, $definedNames, $workbookNames, $date1904);
            if ($rule === null) {
                continue;
            }
            // The sheet a list is on is looked up here: problems() goes through every name.
            $said = DataValidations::toSchema(['sqref' => $ranges[0]] + $rule, $ownSheet);
            $source = isset($said['source']) ? DataValidations::sourceRange($said['source'], $ownSheet) : null;
            if (($source !== null && ! isset($known[$source->sheet])) || DataValidations::problems($said, $ownSheet, null, false, 0) !== []) {
                continue;
            }
            foreach ($ranges as $sqref) {
                $out[] = ['sqref' => $sqref] + $rule;
            }
        }

        return $out;
    }

    /**
     * One element in normal form without its `sqref`, or null when the schema
     * cannot say what it does.
     *
     * @param  ?string  $only  the one range the rule covers, or null when it covers several
     * @param  array<string,string>  $definedNames
     * @param  array<string,string>  $workbookNames
     * @return ?array<string,mixed>
     */
    private static function rule(DOMElement $el, ?string $only, string $ownSheet, array $definedNames, array $workbookNames, bool $date1904): ?array
    {
        $type = $el->getAttribute('type');
        if (! in_array($type, DataValidations::TYPES, true)) {
            return null;
        }
        $style = $el->hasAttribute('errorStyle') ? $el->getAttribute('errorStyle') : 'stop';
        if (! in_array($style, DataValidations::STYLES, true)) {
            return null;
        }

        $operator = null;
        $formula2 = null;
        if ($type === 'list') {
            $formula1 = self::listFormula(self::formula($el, 'formula1'), $only, $ownSheet, $definedNames, $workbookNames);
        } else {
            $operator = $el->hasAttribute('operator') ? $el->getAttribute('operator') : 'between';
            if (! in_array($operator, DataValidations::OPERATORS, true)) {
                return null;
            }
            $formula1 = self::bound(self::formula($el, 'formula1'), $type, $date1904);
            if ($operator === 'between' || $operator === 'notBetween') {
                $formula2 = self::bound(self::formula($el, 'formula2'), $type, $date1904);
                if ($formula2 === null) {
                    return null;
                }
            }
            $operator = $operator === 'between' ? null : $operator;
        }
        if ($formula1 === null) {
            return null;
        }

        $prompt = null;
        if (self::flag($el, 'showInputMessage')) {
            $prompt = ['title' => self::text($el, 'promptTitle', 32), 'text' => self::text($el, 'prompt', 255)];
            $prompt = $prompt['title'] === '' && $prompt['text'] === '' ? null : $prompt;
        }

        return [
            'type' => $type,
            'operator' => $operator,
            'formula1' => $formula1,
            'formula2' => $formula2,
            'allowBlank' => self::flag($el, 'allowBlank'),
            'hideDropdown' => $type === 'list' && self::flag($el, 'showDropDown'),
            'prompt' => $prompt,
            'error' => [
                // Without showErrorMessage the program refuses nothing: the
                // rule offers its choices and lets any entry stand. `stop`
                // would make it stricter than the file, so it is the style
                // that tells the person and keeps the entry.
                'style' => self::flag($el, 'showErrorMessage') ? $style : 'information',
                'title' => self::text($el, 'errorTitle', 32),
                'text' => self::text($el, 'error', 225),
            ],
        ];
    }

    /**
     * A list's choices as the writer's own formula: the quoted choices, or an
     * absolute range. Null for anything computed.
     *
     * @param  array<string,string>  $definedNames
     * @param  array<string,string>  $workbookNames
     */
    private static function listFormula(string $formula, ?string $only, string $ownSheet, array $definedNames, array $workbookNames): ?string
    {
        if (strlen($formula) >= 2 && $formula[0] === '"' && $formula[-1] === '"') {
            $inside = substr($formula, 1, -1);
            // A quote that is not doubled ends the text: this is an expression.
            if (str_contains(str_replace('""', '', $inside), '"')) {
                return null;
            }
            $choices = array_filter(explode(',', $inside), static fn (string $s): bool => $s !== '');

            return $choices === [] ? null : '"'.implode(',', $choices).'"';
        }

        $range = self::range($formula, $only, $ownSheet);
        if ($range === null) {
            // A name for a fixed range of cells is that range. It has to name
            // its sheet and be absolute; a name for a formula is not a range.
            $means = $definedNames[strtolower($formula)] ?? $workbookNames[strtolower($formula)] ?? '';
            $range = str_contains($means, '!') ? self::range($means, null, $ownSheet) : null;
        }

        return $range === null ? null : DataValidations::sourceFormula($range, $ownSheet);
    }

    /**
     * A reference to one block of cells. A relative one (`A1:A5`) moves with
     * each cell the rule covers, so it is a fixed range only where the rule
     * covers a single column (for the letters) or a single row (for the numbers).
     */
    private static function range(string $formula, ?string $only, string $ownSheet): ?ChartRange
    {
        $sheet = $ownSheet;
        $bang = strrpos($formula, '!');
        if ($bang !== false) {
            $sheet = substr($formula, 0, $bang);
            $formula = substr($formula, $bang + 1);
            if (strlen($sheet) >= 2 && $sheet[0] === "'" && $sheet[-1] === "'") {
                $sheet = str_replace("''", "'", substr($sheet, 1, -1));
            }
            if ($sheet === '') {
                return null;
            }
        }

        if (preg_match(self::CELLS, $formula, $m) === 1) {
            $letters = [$m[2], $m[6] ?? $m[2]];
            $numbers = [(int) $m[4], (int) ($m[8] ?? $m[4])];
            $fixed = [$m[1] !== '' && ($m[5] ?? '$') !== '', $m[3] !== '' && ($m[7] ?? '$') !== ''];
        } elseif (preg_match(self::COLUMNS, $formula, $m) === 1) {
            [$letters, $numbers, $fixed] = [[$m[2], $m[4]], [1, 1048576], [$m[1] !== '' && $m[3] !== '', true]];
        } elseif (preg_match(self::ROWS, $formula, $m) === 1) {
            [$letters, $numbers, $fixed] = [['A', 'XFD'], [(int) $m[2], (int) $m[4]], [true, $m[1] !== '' && $m[3] !== '']];
        } else {
            return null;
        }
        $covers = $only === null ? null : ChartRange::parse($only, '');
        if ((! $fixed[0] && ($covers === null || $covers->c1 !== $covers->c2))
            || (! $fixed[1] && ($covers === null || $covers->r1 !== $covers->r2))) {
            return null;
        }
        $columns = array_map(static fn (string $l): int => CellAddress::index(strtoupper($l)), $letters);
        if (min($numbers) < 1 || max($numbers) > 1048576 || max($columns) > 16383) {
            return null;
        }

        return new ChartRange($sheet, min($columns), min($numbers), max($columns), max($numbers));
    }

    /** A bound as the writer writes it, or null when it is not a plain number of that type. */
    private static function bound(string $formula, string $type, bool $date1904): ?string
    {
        if (preg_match(self::NUMBER, $formula) !== 1) {
            return null;
        }
        $n = (float) $formula;
        if (! is_finite($n)) {
            return null;
        }
        if ($type === 'date') {
            $iso = $n >= 0 && floor($n) === $n && $n < 2958466 ? DateInverter::valueOf($n, false, $date1904) : null;

            return $iso === null ? null : DataValidations::operand($iso, 'date');
        }
        $text = DataValidations::operand($n, $type);

        // The writer has fourteen decimals: a bound it would change is left out.
        return $text !== null && abs((float) $text - $n) <= abs($n) * 1e-12 ? ($text === '-0' ? '0' : $text) : null;
    }

    /** A formula's text: `<formula1>`, or the `<xm:f>` inside it in the extension. */
    private static function formula(DOMElement $el, string $name): string
    {
        $formula = self::child($el, $name);
        if ($formula === null) {
            return '';
        }

        return trim((self::child($formula, 'f') ?? $formula)->textContent, " \t\r\n");
    }

    /** A message, or '' when it is longer than the program itself allows. */
    private static function text(DOMElement $el, string $name, int $max): string
    {
        // A character an attribute cannot hold is written _xHHHH_ (a line break is _x000a_).
        $text = preg_replace_callback('/_x([0-9A-Fa-f]{4})_/', static function (array $m): string {
            $code = (int) hexdec($m[1]);
            $kept = $code === 9 || $code === 10 || $code === 13 || ($code >= 0x20 && $code < 0xD800) || ($code >= 0xE000 && $code < 0xFFFE);

            return $kept ? mb_chr($code, 'UTF-8') : $m[0];
        }, $el->getAttribute($name)) ?? '';

        return mb_strlen($text, 'UTF-8') > $max ? '' : $text;
    }

    private static function flag(DOMElement $el, string $name): bool
    {
        return in_array($el->getAttribute($name), ['1', 'true'], true);
    }

    private static function child(?DOMElement $el, string $name): ?DOMElement
    {
        for ($node = $el?->firstChild; $node !== null; $node = $node->nextSibling) {
            if ($node instanceof DOMElement && $node->localName === $name) {
                return $node;
            }
        }

        return null;
    }

    /** @return list<DOMElement> */
    private static function children(?DOMElement $el, string $name): array
    {
        $out = [];
        for ($node = $el?->firstChild; $node !== null; $node = $node->nextSibling) {
            if ($node instanceof DOMElement && $node->localName === $name) {
                $out[] = $node;
            }
        }

        return $out;
    }
}
