<?php

declare(strict_types=1);

namespace HolySheet\Exchange;

/**
 * A number shown through a raw number format code (SPEC 6.3): the closest
 * portable format, and the text the file shows.
 *
 * Portable content has three number formats. A file has as many as people
 * invent: `0.00` has no thousands separator, `#,##0.00;(#,##0.00)` puts
 * negatives in brackets, `0 "kg"` adds a word. The closest portable format
 * keeps the decimals, the percent sign and the currency, and `text` keeps the
 * rest.
 *
 * What is not a plain number is not guessed at: exponents, fractions, scaling
 * (`0,` shows thousands), digits split by text (`000-000`), a section with no
 * digits at all. For those `of()` returns null.
 *
 * Codes come from untrusted files: one pass over the characters, and nothing
 * here grows with anything but the code and the number.
 */
final class CodeFormat
{
    /** The most decimals a portable format has (SPEC 3.2). */
    private const MAX_DECIMALS = 10;

    /**
     * @param  ?string  $currency  the ISO code the reader is certain of, when there is one
     * @return array{format:array{kind:string,decimals:int,currency?:string},text:string,exact:bool}|null
     *         `text` is what the file shows, or the portable format's own text when that
     *         cannot be worked out or is nothing; `exact` when the two show the same
     */
    public static function of(string $code, ?string $currency, int|float $value): ?array
    {
        $sections = self::sections($code);
        $first = $sections[0] ?? null;
        if ($first === null || ! $first['number']) {
            return null;
        }
        $kind = $first['percent'] ? 'percent' : ($currency !== null ? 'currency' : 'number');
        $format = ['kind' => $kind, 'decimals' => min(self::MAX_DECIMALS, \strlen($first['places']))];
        if ($kind === 'currency') {
            $format['currency'] = $currency;
        }

        $portable = Display::display('number', $value, $format);
        $section = self::section($sections, $value);
        $text = $section === null ? '' : self::text($section, $value, \count($sections) === 1);

        return [
            'format' => $format,
            'text' => $text === '' ? $portable : $text,
            'exact' => $text === $portable && ! $section['colour'],
        ];
    }

    /**
     * The section that shows this value; null when that is not worked out.
     *
     * @param  list<array<string,mixed>|null>  $sections
     * @return array<string,mixed>|null
     */
    private static function section(array $sections, int|float $value): ?array
    {
        foreach ($sections as $s) {
            // `[>100]` chooses the section by the value.
            if ($s !== null && $s['condition']) {
                return null;
            }
        }
        $n = \count($sections);

        return $sections[$n > 1 && $value < 0 ? 1 : ($n > 2 && $value == 0 ? 2 : 0)];
    }

    /**
     * What a section shows, without the spaces it pads the ends with.
     *
     * @param  array<string,mixed>  $section
     */
    private static function text(array $section, int|float $value, bool $only): string
    {
        $shown = $section['number'] ? self::digits($section, $value) : '';
        // Only a code with one section puts the minus there itself.
        $minus = $only && $value < 0 && strpbrk($shown, '123456789') !== false ? '-' : '';

        return trim($minus.$section['before'].$shown.$section['after'], ' ');
    }

    /** @param array<string,mixed> $s */
    private static function digits(array $s, int|float $value): string
    {
        $d = Display::plainDecimal($value);
        if ($s['percent']) {
            $d = Display::shiftTwo($d);
        }
        $parts = explode('.', Display::roundHalfAway($d, \strlen($s['places'])), 2);

        $whole = ltrim($parts[0], '0');
        $whole = str_pad($whole, $s['zeros'], '0', STR_PAD_LEFT);
        if ($s['grouped']) {
            $whole = ltrim(strrev(chunk_split(strrev($whole), 3, ',')), ',');
        }
        if (! $s['point']) {
            return $whole;
        }

        $fraction = $parts[1] ?? '';
        // `#` and `?` show a trailing zero as nothing and as a space.
        for ($i = \strlen($fraction) - 1; $i >= 0 && $fraction[$i] === '0' && $s['places'][$i] !== '0'; $i--) {
            $fraction = substr($fraction, 0, $i).($s['places'][$i] === '?' ? ' ' : '').substr($fraction, $i + 1);
        }

        return $whole.'.'.$fraction;
    }

    /**
     * The sections of a code; null for one that is not worked out.
     *
     * @return list<array<string,mixed>|null>
     */
    private static function sections(string $code): array
    {
        $chars = preg_split('//u', $code, -1, PREG_SPLIT_NO_EMPTY);
        if ($chars === false) {
            return [];
        }
        $blank = ['before' => '', 'after' => '', 'places' => '', 'zeros' => 0, 'point' => false,
            'grouped' => false, 'percent' => false, 'number' => false, 'condition' => false, 'colour' => false];
        $out = [];
        $s = $blank;
        $bad = false;
        $comma = false;   // a comma after a digit: a separator if another digit follows, scaling if not
        $ended = false;   // text after the digits: another digit would be split by it
        $literal = static function (string $text) use (&$s, &$ended): void {
            if ($s['number'] || $s['point']) {
                $s['after'] .= $text;
                $ended = true;
            } else {
                $s['before'] .= $text;
            }
        };

        $n = \count($chars);
        for ($i = 0; $i <= $n; $i++) {
            $ch = $chars[$i] ?? ';';
            if ($ch === ';') {
                $out[] = $bad || $comma || ($s['point'] && ! $s['number']) ? null : $s;
                $s = $blank;
                $bad = $comma = $ended = false;
            } elseif ($ch === '"' || $ch === '[') {
                $close = $ch === '"' ? '"' : ']';
                $text = '';
                for ($i++; $i < $n && $chars[$i] !== $close; $i++) {
                    $text .= $chars[$i];
                }
                if ($i >= $n) {
                    return [...$out, null];
                }
                if ($ch === '"') {
                    $literal($text);
                } elseif (str_starts_with($text, '$')) {
                    // `[$kr-41D]`: the sign, then the locale. `[$-409]` is a locale alone.
                    $literal(explode('-', substr($text, 1), 2)[0]);
                } elseif ($text !== '' && strpbrk($text[0], '<>=') !== false) {
                    $s['condition'] = true;
                } elseif (preg_match('/^(h+|m+|s+)$/iD', $text) === 1) {
                    $bad = true;
                } else {
                    $s['colour'] = true;
                }
            } elseif ($ch === '\\') {
                $literal($chars[++$i] ?? '');
            } elseif ($ch === '_') {
                $i++;
                $literal(' ');
            } elseif ($ch === '*') {
                // Fills the column's width with the next character.
                $i++;
                $bad = $bad || ($chars[$i] ?? ' ') !== ' ';
            } elseif ($ch === '0' || $ch === '#' || $ch === '?') {
                $bad = $bad || $ended;
                $s['number'] = true;
                if ($s['point']) {
                    $s['places'] .= $ch;
                } else {
                    $s['grouped'] = $s['grouped'] || $comma;
                    // `0###` pads to four digits as `0000` does.
                    $s['zeros'] += $ch === '0' || $s['zeros'] > 0 ? 1 : 0;
                }
                $comma = false;
            } elseif ($ch === ',') {
                $bad = $bad || ! $s['number'] || $s['point'] || $ended;
                $comma = true;
            } elseif ($ch === '.') {
                $bad = $bad || $s['point'] || $comma || $ended;
                $s['point'] = true;
            } elseif ($ch === '%') {
                $bad = $bad || $s['percent'];
                $s['percent'] = true;
                $literal('%');
            } elseif ($ch === '@' || ($ch === '/' && $s['number']) || preg_match('/^[A-Za-z]$/D', $ch) === 1) {
                $bad = true; // text, a fraction, an exponent, a date, General
            } else {
                $literal($ch);
            }
        }

        return $out;
    }
}
