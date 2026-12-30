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

    /** @var array<string,array<string,?string>> what each parent style says with all it inherits */
    private array $said = [];

    /** @var array<string,array<string,mixed>|false> data styles by depth and name, false for one that says nothing */
    private array $dataFormats = [];

    /** @var array<string,CellFormat|false> */
    private array $formats = [];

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
        $key = implode("\0", [$valueType ?? '', $valueType === 'currency' ? (string) $currency : '', (int) $dateHasTime, $styleName]);
        $format = $this->formats[$key] ??= $this->buildFormat($styleName, $valueType, $currency, $dateHasTime) ?? false;

        return $format === false ? null : $format;
    }

    private function buildFormat(string $styleName, ?string $valueType, ?string $currency, bool $dateHasTime): ?CellFormat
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
     * What the style a cell names says with all it inherits. It is normally
     * automatic; a parent is always common.
     *
     * @return array<string,?string>
     */
    private function sayings(string $name): array
    {
        $el = $this->automatic[$name] ?? null;
        if ($el === null || !isset($this->common[$name])) return $this->inherited($name);

        return self::own($el) + $this->inherited(self::parentOf($el));
    }

    /**
     * What a parent style says with all it inherits itself: each value from the
     * nearest style that sets it, ending with the default style. Every style is
     * worked out once, from its parent's answer. Walking each cell's ancestors
     * to the end instead took time that grew with the square of a chain of styles.
     *
     * @return array<string,?string>
     */
    private function inherited(string $name): array
    {
        // The ancestors no answer is known for yet, nearest first.
        $chain = [];
        $place = [];
        $said = $this->said[$name] ?? null;
        while ($said === null) {
            if (isset($place[$name])) {
                // Styles that are each other's ancestors: each has what the
                // others say from where it stands, so the loop is gone through twice.
                foreach (array_slice($chain, $place[$name]) as $again) $chain[] = $again;
                break;
            }
            $el = $this->common[$name] ?? $this->automatic[$name] ?? null;
            if ($el === null) break;
            $place[$name] = count($chain);
            $chain[] = [$name, $el];
            $name = self::parentOf($el);
            $said = $this->said[$name] ?? null;
        }
        $said ??= $this->default !== null ? self::own($this->default) : [];
        for ($i = count($chain) - 1; $i >= 0; $i--) {
            [$style, $el] = $chain[$i];
            $this->said[$style] = $said = self::own($el) + $said;
        }

        return $said;
    }

    private static function parentOf(SimpleXMLElement $style): string
    {
        return (string) $style->attributes(Ns::STYLE)['parent-style-name'];
    }

    /**
     * What one style element says itself. A key is only there when it says
     * something, which may be null: "no colour" is said too.
     *
     * @return array<string,?string>
     */
    private static function own(SimpleXMLElement $el): array
    {
        $out = [];
        $dataStyle = (string) $el->attributes(Ns::STYLE)['data-style-name'];
        if ($dataStyle !== '') $out['dataStyle'] = $dataStyle;

        $text = self::child($el, Ns::STYLE, 'text-properties');
        $cell = self::child($el, Ns::STYLE, 'table-cell-properties');
        $paragraph = self::child($el, Ns::STYLE, 'paragraph-properties');
        foreach ([
            'weight' => [$text, Ns::FO, 'font-weight'],
            'slant' => [$text, Ns::FO, 'font-style'],
            'size' => [$text, Ns::FO, 'font-size'],
            'align' => [$paragraph, Ns::FO, 'text-align'],
            'alignSource' => [$cell, Ns::STYLE, 'text-align-source'],
            'background' => [$cell, Ns::FO, 'background-color'],
        ] as $key => [$props, $ns, $attribute]) {
            if ($props !== null && isset($props->attributes($ns)[$attribute])) {
                $out[$key] = trim((string) $props->attributes($ns)[$attribute]);
            }
        }

        if ($text !== null) {
            // "Automatic" colour: whatever the viewer's window text is. No fixed colour.
            if ((string) $text->attributes(Ns::STYLE)['use-window-font-color'] === 'true') {
                $out['color'] = null;
            } elseif (isset($text->attributes(Ns::FO)['color'])) {
                $out['color'] = self::hex((string) $text->attributes(Ns::FO)['color']);
            }
        }
        if ($cell !== null) {
            $fo = $cell->attributes(Ns::FO);
            foreach (['top', 'right', 'bottom', 'left'] as $side) {
                $raw = $fo['border-'.$side] ?? $fo['border'] ?? null;
                if ($raw !== null) $out[$side] = self::border((string) $raw);
            }
        }

        return $out;
    }

    /** @return array<string,mixed> */
    private function properties(string $name): array
    {
        if (isset($this->resolved[$name])) {
            return $this->resolved[$name];
        }

        $said = $this->sayings($name);
        $weight = $said['weight'] ?? null;
        $slant = $said['slant'] ?? null;
        $background = $said['background'] ?? null;

        return $this->resolved[$name] = [
            'bold' => $weight !== null && ($weight === 'bold' || (is_numeric($weight) && (int) $weight >= 600)),
            'italic' => $slant === 'italic' || $slant === 'oblique',
            'textAlign' => self::textAlign($said),
            'color' => $said['color'] ?? null,
            'backgroundColor' => $background === null || $background === 'transparent' ? null : self::hex($background),
            'fontSize' => preg_match('/^([0-9]*\.?[0-9]+)pt$/', $said['size'] ?? '', $m) === 1 ? (int) (float) $m[1] : null,
            'borderTop' => $said['top'] ?? null,
            'borderRight' => $said['right'] ?? null,
            'borderBottom' => $said['bottom'] ?? null,
            'borderLeft' => $said['left'] ?? null,
            'data' => $this->dataFormat($said['dataStyle'] ?? null),
        ];
    }

    private static function border(string $raw): ?string
    {
        $value = strtolower(trim($raw));
        if ($value === '' || preg_match('/\b(none|hidden)\b/', $value) === 1) return null;

        return preg_match('/#([0-9a-f]{6})\b/', $value, $m) === 1 ? '#'.strtoupper($m[1]) : '#000000';
    }

    /** @param  array<string,?string>  $said */
    private static function textAlign(array $said): ?string
    {
        // text-align-source="value-type" means "align by what the value is"
        // (numbers right, text left): the stored fo:text-align is not in effect.
        if (($said['alignSource'] ?? null) === 'value-type') {
            return null;
        }

        return match ($align = $said['align'] ?? null) {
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
        // Once for each style and depth: styles whose maps name each other would
        // otherwise be read again for every way through them.
        $format = $this->dataFormats[$depth.' '.$name] ??= $this->readDataFormat($this->dataStyles[$name], $depth) ?? false;

        return $format === false ? null : $format;
    }

    /** @return array{displayFormat?:string,decimals?:int,currency?:string,formatCode?:string,builtinFormat?:int}|null */
    private function readDataFormat(SimpleXMLElement $el, int $depth): ?array
    {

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
