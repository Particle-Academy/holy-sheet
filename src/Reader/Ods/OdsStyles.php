<?php

declare(strict_types=1);

namespace HolySheet\Reader\Ods;

use HolySheet\Reader\Format\NumFmtParser;
use HolySheet\Workbook\CellFormat;
use HolySheet\Writer\Format\NumFmtBuilder;
use SimpleXMLElement;

/**
 * Cell styles and data styles -> `CellFormat`.
 *
 * A cell's style is found by name in content.xml's automatic styles, then in
 * styles.xml's common styles, and inherits along `style:parent-style-name`
 * down to the `style:default-style` for table cells. The nearest style that
 * sets a property wins.
 *
 * Mapped: bold, italic, text colour, background, the four borders (colour only;
 * CellFormat has no width or line style), horizontal alignment, font size, and
 * the data style as displayFormat / decimals / currency.
 *
 * Font size is reported only when it differs from the document's `Default`
 * cell style, for the reason the xlsx reader omits Excel's 11pt: every styled
 * cell restates the default, and a schema that repeats it on every cell says
 * nothing. Sizes are whole points, truncated, as the xlsx reader reads them.
 *
 * Not mapped: fonts, underline and strike-through, wrapping, vertical
 * alignment, rotation, border widths and styles, conditional formats, and data
 * styles CellFormat cannot express (scientific, fraction, and the colour or
 * text of a negative sub-format).
 */
final class OdsStyles
{
    /**
     * `number:country` on a currency sign -> the LCID NumFmtParser::isoOf()
     * knows the country's sign by. Any other country is '', which settles no
     * shared sign: `$` with country AR is not US dollars.
     */
    private const COUNTRY_LOCALES = [
        'US' => '409', 'NZ' => '1409', 'AU' => 'C09', 'CA' => '1009', 'SG' => '1004', 'HK' => 'C04',
        'TW' => '404', 'MX' => '80A', 'GB' => '809', 'JP' => '411', 'CN' => '804', 'SE' => '41D',
        'DK' => '406', 'NO' => '414', 'IS' => '40F',
    ];

    /** @var array<string,SimpleXMLElement> content.xml automatic styles, family table-cell */
    private array $automatic = [];

    /** @var array<string,SimpleXMLElement> styles.xml common + automatic styles, family table-cell */
    private array $common = [];

    private ?SimpleXMLElement $default = null;

    /** @var array<string,SimpleXMLElement> data styles by name */
    private array $dataStyles = [];

    /** @var array<string,array<string,mixed>> */
    private array $resolved = [];

    private ?int $defaultFontSize = null;

    public function __construct(?SimpleXMLElement $content, ?SimpleXMLElement $styles)
    {
        if ($content !== null) {
            $this->index(self::child($content, Ns::OFFICE, 'automatic-styles'), $this->automatic);
        }
        if ($styles !== null) {
            $this->index(self::child($styles, Ns::OFFICE, 'styles'), $this->common);
            $this->index(self::child($styles, Ns::OFFICE, 'automatic-styles'), $this->common);
        }
        $this->defaultFontSize = $this->properties('Default')['fontSize'];
    }

    /**
     * The format of one cell.
     *
     * @param  string  $styleName  the cell's effective style (cell, row default, column default, or "Default")
     * @param  string|null  $valueType  office:value-type
     * @param  string|null  $currency  office:currency, the ISO code a currency value carries
     * @param  bool  $dateHasTime  whether an office:date-value carries a time of day
     */
    public function cellFormat(string $styleName, ?string $valueType, ?string $currency, bool $dateHasTime): ?CellFormat
    {
        $p = $this->properties($styleName);
        $data = $p['data'];
        $display = $data['displayFormat'] ?? null;

        // The value type says what the value IS; the data style only says how
        // it is shown. A date is a date whatever style it wears.
        switch ($valueType) {
            case 'date':
                if ($display !== 'date' && $display !== 'datetime') $data = ['displayFormat' => $dateHasTime ? 'datetime' : 'date'];
                break;
            case 'time':
                if ($display !== 'datetime') $data = ['displayFormat' => 'datetime'];
                break;
            case 'percentage':
                if ($display !== 'percentage' && !str_contains($data['formatCode'] ?? '', '%')) {
                    $data = ['displayFormat' => 'percentage'] + (isset($data['decimals']) ? ['decimals' => $data['decimals']] : []);
                }
                break;
            case 'currency':
                // Only when the file names the currency. Without a name the
                // style's own format stands: a currency nobody named is what
                // every consumer shows as US dollars.
                if ($currency !== null && $currency !== '') {
                    $data = ['displayFormat' => 'currency'] + (isset($data['decimals']) ? ['decimals' => $data['decimals']] : []);
                    $data['currency'] = $currency;
                }
                break;
        }

        $format = new CellFormat(
            bold: $p['bold'],
            italic: $p['italic'],
            textAlign: $p['textAlign'],
            displayFormat: $data['displayFormat'] ?? null,
            // A code carries its own decimal places.
            decimals: isset($data['formatCode']) ? null : ($data['decimals'] ?? null),
            color: $p['color'],
            backgroundColor: $p['backgroundColor'],
            fontSize: $p['fontSize'] !== null && $p['fontSize'] !== $this->defaultFontSize ? $p['fontSize'] : null,
            borderTop: $p['borderTop'],
            borderRight: $p['borderRight'],
            borderBottom: $p['borderBottom'],
            borderLeft: $p['borderLeft'],
            currency: $data['currency'] ?? null,
            formatCode: $data['formatCode'] ?? null,
            builtinFormat: $data['builtinFormat'] ?? null,
        );

        return $format->isEmpty() ? null : $format;
    }

    /** @param  array<string,SimpleXMLElement>  $into */
    private function index(?SimpleXMLElement $container, array &$into): void
    {
        if ($container === null) return;

        foreach ($container->children(Ns::STYLE) as $name => $el) {
            $family = (string) $el->attributes(Ns::STYLE)['family'];
            if ($name === 'default-style' && $family === 'table-cell') {
                $this->default ??= $el;
            } elseif ($name === 'style' && $family === 'table-cell') {
                $into[(string) $el->attributes(Ns::STYLE)['name']] ??= $el;
            }
        }
        foreach ($container->children(Ns::NUMBER) as $el) {
            $this->dataStyles[(string) $el->attributes(Ns::STYLE)['name']] ??= $el;
        }
    }

    /**
     * The style and its ancestors, nearest first, ending with the default style.
     *
     * @return list<SimpleXMLElement>
     */
    private function chain(string $name): array
    {
        $chain = [];
        $seen = [];
        // The cell's own style is normally automatic; a parent is always common.
        $el = $this->automatic[$name] ?? $this->common[$name] ?? null;
        while ($el !== null && !isset($seen[$name])) {
            $seen[$name] = true;
            $chain[] = $el;
            $name = (string) $el->attributes(Ns::STYLE)['parent-style-name'];
            $el = $name === '' ? null : ($this->common[$name] ?? $this->automatic[$name] ?? null);
        }
        if ($this->default !== null) {
            $chain[] = $this->default;
        }

        return $chain;
    }

    /** @return array<string,mixed> */
    private function properties(string $name): array
    {
        if (isset($this->resolved[$name])) {
            return $this->resolved[$name];
        }

        $chain = $this->chain($name);

        $weight = self::first($chain, 'text-properties', Ns::FO, 'font-weight');
        $style = self::first($chain, 'text-properties', Ns::FO, 'font-style');
        $size = self::first($chain, 'text-properties', Ns::FO, 'font-size');

        $dataStyle = null;
        foreach ($chain as $el) {
            $candidate = (string) $el->attributes(Ns::STYLE)['data-style-name'];
            if ($candidate !== '') {
                $dataStyle = $candidate;
                break;
            }
        }

        return $this->resolved[$name] = [
            'bold' => $weight !== null && ($weight === 'bold' || (is_numeric($weight) && (int) $weight >= 600)),
            'italic' => $style === 'italic' || $style === 'oblique',
            'textAlign' => self::textAlign($chain),
            'color' => self::color($chain),
            'backgroundColor' => self::background($chain),
            'fontSize' => $size !== null && preg_match('/^([0-9]*\.?[0-9]+)pt$/', $size, $m) === 1 ? (int) (float) $m[1] : null,
            'borderTop' => self::border($chain, 'top'),
            'borderRight' => self::border($chain, 'right'),
            'borderBottom' => self::border($chain, 'bottom'),
            'borderLeft' => self::border($chain, 'left'),
            'data' => $this->dataFormat($dataStyle),
        ];
    }

    /**
     * The nearest value of one property attribute.
     *
     * @param  list<SimpleXMLElement>  $chain
     */
    private static function first(array $chain, string $properties, string $ns, string $attribute): ?string
    {
        foreach ($chain as $el) {
            $props = self::child($el, Ns::STYLE, $properties);
            if ($props !== null && isset($props->attributes($ns)[$attribute])) {
                return trim((string) $props->attributes($ns)[$attribute]);
            }
        }

        return null;
    }

    /** @param  list<SimpleXMLElement>  $chain */
    private static function color(array $chain): ?string
    {
        foreach ($chain as $el) {
            $props = self::child($el, Ns::STYLE, 'text-properties');
            if ($props === null) continue;
            // "Automatic" colour: whatever the viewer's window text is. No fixed colour.
            if ((string) $props->attributes(Ns::STYLE)['use-window-font-color'] === 'true') return null;
            if (isset($props->attributes(Ns::FO)['color'])) {
                return self::hex((string) $props->attributes(Ns::FO)['color']);
            }
        }

        return null;
    }

    /** @param  list<SimpleXMLElement>  $chain */
    private static function background(array $chain): ?string
    {
        $value = self::first($chain, 'table-cell-properties', Ns::FO, 'background-color');

        return $value === null || $value === 'transparent' ? null : self::hex($value);
    }

    /** @param  list<SimpleXMLElement>  $chain */
    private static function border(array $chain, string $side): ?string
    {
        foreach ($chain as $el) {
            $props = self::child($el, Ns::STYLE, 'table-cell-properties');
            if ($props === null) continue;
            $fo = $props->attributes(Ns::FO);
            $value = isset($fo['border-'.$side]) ? (string) $fo['border-'.$side] : (isset($fo['border']) ? (string) $fo['border'] : null);
            if ($value === null) continue;

            $value = strtolower(trim($value));
            if ($value === '' || preg_match('/\b(none|hidden)\b/', $value) === 1) return null;

            return preg_match('/#([0-9a-f]{6})\b/', $value, $m) === 1 ? '#'.strtoupper($m[1]) : '#000000';
        }

        return null;
    }

    /** @param  list<SimpleXMLElement>  $chain */
    private static function textAlign(array $chain): ?string
    {
        // text-align-source="value-type" means "align by what the value is"
        // (numbers right, text left): the stored fo:text-align is not in effect.
        if (self::first($chain, 'table-cell-properties', Ns::STYLE, 'text-align-source') === 'value-type') {
            return null;
        }

        return match ($align = self::first($chain, 'paragraph-properties', Ns::FO, 'text-align')) {
            null, '' => null,
            'start' => 'left',
            'end' => 'right',
            default => $align,
        };
    }

    /** The first child element with this namespace and local name, or null. */
    public static function child(SimpleXMLElement $parent, string $ns, string $name): ?SimpleXMLElement
    {
        $children = $parent->children($ns)->{$name};

        return isset($children[0]) ? $children[0] : null;
    }

    private static function hex(string $value): ?string
    {
        return preg_match('/^#([0-9a-fA-F]{6})$/', trim($value), $m) === 1 ? '#'.strtoupper($m[1]) : null;
    }

    /**
     * A data style -> displayFormat, decimals, currency; or, for a currency
     * whose sign names no currency, the number-format code that shows it.
     *
     * @return array{displayFormat?:string,decimals?:int,currency?:string,formatCode?:string,builtinFormat?:int}|null
     */
    private function dataFormat(?string $name, int $depth = 0): ?array
    {
        if ($name === null || $depth > 4 || !isset($this->dataStyles[$name])) {
            return null;
        }
        $el = $this->dataStyles[$name];

        // LibreOffice writes a signed format as the NEGATIVE sub-format with a
        // map to the positive one; the positive one is the format as authored.
        foreach ($el->children(Ns::STYLE) as $child => $map) {
            if ($child !== 'map') continue;
            $condition = preg_replace('/\s+/', '', (string) $map->attributes(Ns::STYLE)['condition']);
            if ($condition === 'value()>=0' || $condition === 'value()>0') {
                $mapped = $this->dataFormat((string) $map->attributes(Ns::STYLE)['apply-style-name'], $depth + 1);
                if ($mapped !== null) return $this->signedFormat($el, $mapped);
            }
        }

        $parts = $el->children(Ns::NUMBER);
        $decimals = null;
        if (isset($parts->number)) {
            $attrs = $parts->number->attributes(Ns::NUMBER);
            $places = $attrs['decimal-places'] ?? $attrs['min-decimal-places'] ?? null;
            // Bounded: the writer writes one zero for each.
            $decimals = $places !== null ? max(0, min(10, (int) (string) $places)) : null;
        }

        switch ($el->getName()) {
            case 'number-style':
                if (isset($parts->{'scientific-number'}) || isset($parts->fraction)) {
                    return null;
                }
                // A currency written as literal text around a number: "$#,##0.00"
                // converted from xlsx arrives this way, not as a currency-style.
                foreach ($parts->text as $text) {
                    $iso = NumFmtParser::isoOf(str_replace(['-', '(', ')', '"', "\u{00A0}"], '', (string) $text));
                    if ($iso !== null) {
                        return ['displayFormat' => 'currency', 'decimals' => $decimals ?? 0, 'currency' => $iso];
                    }
                }
                if (!isset($parts->number)) return null;

                return self::exactly($el, ['displayFormat' => 'number', 'decimals' => $decimals ?? 0]);

            case 'percentage-style':
                return self::exactly($el, ['displayFormat' => 'percentage', 'decimals' => $decimals ?? 0]);

            case 'currency-style':
                $symbol = isset($parts->{'currency-symbol'}) ? trim((string) $parts->{'currency-symbol'}) : '';
                if ($symbol !== '') {
                    $country = $parts->{'currency-symbol'}->attributes(Ns::NUMBER)['country'];
                    // The element says it is a currency, so three letters are one.
                    $iso = preg_match('/^[A-Z]{3}$/D', $symbol) === 1
                        ? $symbol
                        : NumFmtParser::isoOf($symbol, $country !== null ? (self::COUNTRY_LOCALES[(string) $country] ?? '') : null);
                    if ($iso !== null) {
                        return ['displayFormat' => 'currency', 'decimals' => $decimals ?? 0, 'currency' => $iso];
                    }
                    $code = self::codeOf($el, $decimals ?? 0);
                    if ($code !== null) {
                        return ['formatCode' => $code, 'decimals' => $decimals ?? 0];
                    }
                }

                return ['displayFormat' => 'number', 'decimals' => $decimals ?? 0];

            case 'date-style':
                foreach (['hours', 'minutes', 'seconds', 'am-pm'] as $timePart) {
                    if (isset($parts->{$timePart})) return self::dateFormat($el, 'datetime');
                }

                return self::dateFormat($el, 'date');

            case 'time-style':
                return self::dateFormat($el, 'datetime');

            case 'text-style':
                return ['displayFormat' => 'text'];

            default: // boolean-style, and anything newer than this reader
                return null;
        }
    }

    /**
     * A date or time style, with its layout when that is not the writer's own.
     *
     * @return array{displayFormat:string,formatCode?:string,builtinFormat?:int}
     */
    private static function dateFormat(SimpleXMLElement $el, string $df): array
    {
        $month = $el->children(Ns::NUMBER)->month;
        if ((string) $el->attributes(Ns::NUMBER)['automatic-order'] === 'true'
            && !(isset($month[0]) && (string) $month[0]->attributes(Ns::NUMBER)['textual'] === 'true')) {
            // In the order of whoever opens the file.
            return ['displayFormat' => $df, 'builtinFormat' => $df === 'date' ? 14 : 22];
        }
        $code = self::dateCodeOf($el);

        return $code === null || $code === NumFmtBuilder::DATE_CODES[$df] || (NumFmtParser::parse($code)['displayFormat'] ?? null) !== $df
            ? ['displayFormat' => $df]
            : ['displayFormat' => $df, 'formatCode' => $code];
    }

    /** A date or time style as a number-format code; null for one no code describes (an era, a week number). */
    private static function dateCodeOf(SimpleXMLElement $el): ?string
    {
        // Hours that go past 24 are in brackets, in the first part alone.
        $elapsed = (string) $el->attributes(Ns::NUMBER)['truncate-on-overflow'] === 'false';
        $code = '';
        foreach ($el->children(Ns::NUMBER) as $name => $part) {
            $attrs = $part->attributes(Ns::NUMBER);
            $long = (string) $attrs['style'] === 'long';
            $letters = match ($name) {
                'day' => $long ? 'dd' : 'd',
                'day-of-week' => $long ? 'dddd' : 'ddd',
                'month' => ((string) $attrs['textual'] === 'true' ? 'mm' : '').($long ? 'mm' : 'm'),
                'year' => $long ? 'yyyy' : 'yy',
                'hours' => $long ? 'hh' : 'h',
                'minutes' => $long ? 'mm' : 'm',
                'seconds' => $long ? 'ss' : 's',
                'am-pm' => 'AM/PM',
                'text' => '',
                default => null,
            };
            if ($letters === null) return null;
            if ($name === 'text') {
                $text = str_replace('"', '', (string) $part);
                $code .= strspn($text, '-/:., ') === strlen($text) ? $text : '"'.$text.'"';
                continue;
            }
            if ($elapsed && in_array($name, ['hours', 'minutes', 'seconds'], true)) {
                $letters = '['.$letters.']';
                $elapsed = false;
            }
            $code .= $letters;
            // Excel shows thousandths at most.
            $places = $name === 'seconds' ? max(0, min(3, (int) (string) $attrs['decimal-places'])) : 0;
            if ($places > 0) $code .= '.'.str_repeat('0', $places);
        }

        return $code !== '' && strlen($code) <= 255 ? $code : null;
    }

    /**
     * A number or percentage style as the displayFormat that shows the same, or
     * else as its number-format code: one without a thousands separator is not
     * `number`, which has one.
     *
     * @param  array{displayFormat:string,decimals:int}  $fallback  for a style too long to be a code
     * @return array{displayFormat?:string,decimals?:int,formatCode?:string}
     */
    private static function exactly(SimpleXMLElement $el, array $fallback): array
    {
        $code = self::codeOf($el);
        if ($code === null) return $fallback;

        // The places too, for a cell whose value says it is a percentage or a currency.
        return NumFmtParser::parse($code) ?? ['formatCode' => $code, 'decimals' => $fallback['decimals']];
    }

    /**
     * A number or percentage style whose negatives (and zeros) have a style of
     * their own, as a code with a section for each: `#,##0;(#,##0)`. A negative
     * that is the positive behind a minus needs none.
     *
     * @param  array<string,mixed>  $positive  the style for the other numbers, read
     * @return array<string,mixed>
     */
    private function signedFormat(SimpleXMLElement $el, array $positive): array
    {
        if (!in_array($el->getName(), ['number-style', 'percentage-style'], true) || isset($positive['currency'])) {
            return $positive;
        }
        $maps = [];
        foreach ($el->children(Ns::STYLE) as $child => $map) {
            if ($child !== 'map') continue;
            $condition = preg_replace('/\s+/', '', (string) $map->attributes(Ns::STYLE)['condition']);
            $maps[$condition] ??= $this->dataStyles[(string) $map->attributes(Ns::STYLE)['apply-style-name']] ?? null;
        }
        $sections = isset($maps['value()>=0'])
            ? [$maps['value()>=0'], $el]
            : [$maps['value()>0'] ?? null, $maps['value()<0'] ?? null, $el];

        $codes = [];
        foreach ($sections as $i => $section) {
            $code = $section !== null && in_array($section->getName(), ['number-style', 'percentage-style'], true) ? self::codeOf($section) : null;
            if ($code === null || $code === '') return $positive;
            $props = $i > 0 ? self::child($section, Ns::STYLE, 'text-properties') : null;
            $red = $props !== null && strtolower((string) $props->attributes(Ns::FO)['color']) === '#ff0000';
            $codes[] = ($red ? '[Red]' : '').$code;
        }
        if (count($codes) === 2 && $codes[1] === '"-"'.$codes[0]) return $positive;
        $code = implode(';', $codes);

        return strlen($code) <= 255 ? ['formatCode' => $code, 'decimals' => $positive['decimals'] ?? 0] : $positive;
    }

    /**
     * A data style as the number-format code that shows the same thing: its texts
     * and sign as literals around the number, in the order they stand. Null for
     * one no code of this kind describes.
     *
     * @param  ?int  $places  the decimal places of a number that sets none; null shows it as General does
     */
    private static function codeOf(SimpleXMLElement $el, ?int $places = null): ?string
    {
        $percent = $el->getName() === 'percentage-style';
        $isPercent = false;
        $code = '';
        foreach ($el->children(Ns::NUMBER) as $name => $part) {
            if ($name === 'scientific-number' || $name === 'fraction') return null;
            if ($name === 'text' || $name === 'currency-symbol') {
                // A literal cannot hold a quote; nothing else in it is special.
                $text = str_replace('"', '', (string) $part);
                if ($percent && trim($text) === '%') {
                    $code .= $text === '%' ? '%' : '" "%';
                    $isPercent = true;
                    continue;
                }
                if ($name === 'currency-symbol' && in_array(trim($text), NumFmtParser::SHARED_SIGNS, true)) {
                    // Quoted, a `$` would be read back as US dollars.
                    $code .= '[$'.trim($text).']';
                } elseif ($text !== '') {
                    // Neighbouring texts are one literal.
                    $code = str_ends_with($code, '"') ? substr($code, 0, -1).$text.'"' : $code.'"'.$text.'"';
                }
            } elseif ($name === 'number') {
                $attrs = $part->attributes(Ns::NUMBER);
                $set = $attrs['decimal-places'] ?? $attrs['min-decimal-places'] ?? null;
                // Bounded: a file may ask for any number of digits.
                $decimals = $set !== null ? max(0, min(10, (int) (string) $set)) : $places;
                $digits = isset($attrs['min-integer-digits']) ? max(0, min(20, (int) (string) $attrs['min-integer-digits'])) : 1;
                $grouping = (string) $attrs['grouping'] === 'true';
                if ($decimals === null) {
                    if ($digits <= 1 && !$grouping) {
                        $code .= 'General';
                        continue;
                    }
                    $decimals = 0;
                }
                $integer = str_pad(str_repeat('0', $digits), $grouping ? 4 : 1, '#', STR_PAD_LEFT);
                $code .= $grouping ? substr($integer, 0, -3).','.substr($integer, -3) : $integer;
                $least = isset($attrs['min-decimal-places']) ? max(0, min($decimals, (int) (string) $attrs['min-decimal-places'])) : $decimals;
                if ($decimals > 0) $code .= '.'.str_repeat('0', $least).str_repeat('#', $decimals - $least);
            }
        }

        return strlen($code) <= 255 && $isPercent === $percent ? $code : null;
    }
}
