<?php

declare(strict_types=1);

namespace HolySheet\Exchange;

/**
 * One portable table -> RFC 4180 CSV (SPEC 12).
 *
 * Formula-injection escaping is ON by default: a `string` or `error` field
 * beginning with a formula lead (also behind controls or invisible text) is prefixed with `'` before it
 * is quoted, and reported `csv-escaped`. Numbers are never escaped. Only the
 * HOST turns it off (`escapeFormulas: false`).
 */
final class Csv
{
    private const LEADS = ['=', '+', '-', '@', "\t", "\r", "\n"];

    /**
     * `toCsv(table, options?)`; options `{escapeFormulas?: bool = true, display?: bool = false}`.
     *
     * @param  array<string,mixed>  $table
     * @return array{text:string,report:array<string,mixed>}
     *
     * @throws OptionsInvalid
     */
    public static function toCsv(array $table, ?array $options = null): array
    {
        $options ??= [];
        foreach ($options as $k => $v) {
            if (! \in_array($k, ['escapeFormulas', 'display'], true) || ! \is_bool($v)) {
                throw new OptionsInvalid("bad csv option {$k}");
            }
        }
        $escape = ($options['escapeFormulas'] ?? true) !== false;
        $showDisplay = ($options['display'] ?? false) === true;

        $rep = new Report();
        $rows = array_values($table['rows'] ?? []);
        $g = Portable::layout($rows);
        $grid = array_fill(0, \count($rows), array_fill(0, $g['width'], ''));

        foreach ($rows as $ri => $r) {
            foreach (array_values($r['cells']) as $ci => $cell) {
                $cp = "/rows/{$ri}/cells/{$ci}";
                [$ar, $ac] = $g['anchors'][$ri][$ci];
                if (($cell['colSpan'] ?? 1) > 1 || ($cell['rowSpan'] ?? 1) > 1) {
                    $rep->add('merge-flattened', $cp);
                }
                $t = (string) $cell['t'];
                if ($showDisplay) {
                    $f = \is_string($cell['text'] ?? null)
                        ? $cell['text']
                        : (isset($cell['format']) ? Display::display($t, $cell['v'] ?? null, $cell['format']) : Display::canonical($t, $cell['v'] ?? null));
                } else {
                    $f = Display::canonical($t, $cell['v'] ?? null);
                }
                if ($escape && ($t === 'string' || $t === 'error') && self::needsFormulaEscape($f)) {
                    $f = "'".$f;
                    $rep->add('csv-escaped', $cp);
                }
                if (strpbrk($f, "\",\r\n") !== false) {
                    $f = '"'.str_replace('"', '""', $f).'"';
                }
                $grid[$ar][$ac] = $f;
            }
        }

        $text = '';
        foreach ($grid as $line) {
            $text .= implode(',', $line)."\r\n";
        }

        return ['text' => $text, 'report' => $rep->build()];
    }

    private static function needsFormulaEscape(string $text): bool
    {
        if ($text === '') {
            return false;
        }
        if (\in_array($text[0], self::LEADS, true)) {
            return true;
        }
        $space = false;
        $length = strlen($text);
        $at = 0;
        while ($at < $length) {
            $byte = ord($text[$at]);
            if ($byte < 32 || $byte === 127) {
                $at++;
                continue;
            }
            if ($byte === 32 || ($byte === 0xC2 && $at + 1 < $length && $text[$at + 1] === "\xA0")) {
                $space = true;
                $at += $byte === 32 ? 1 : 2;
                continue;
            }
            $width = self::invisibleWidth($text, $at, $length);
            if ($width === 0) {
                break;
            }
            $at += $width;
        }
        if ($at === $length) {
            return false;
        }

        // Inspect only this prefix: arbitrary bytes later in a CSV cell are kept.
        return $text[$at] === '=' || $text[$at] === '@'
            || (! $space && ($text[$at] === '+' || $text[$at] === '-'));
    }

    /** The known UTF-8 sequences in Guard::INVISIBLE; an invalid sequence is visible. */
    private static function invisibleWidth(string $text, int $at, int $length): int
    {
        if ($at + 1 >= $length) {
            return 0;
        }
        $first = ord($text[$at]);
        $second = ord($text[$at + 1]);
        if ($first === 0xD8 && $second === 0x9C) {
            return 2; // U+061C
        }
        if ($at + 2 >= $length) {
            return 0;
        }
        $third = ord($text[$at + 2]);
        if (($first === 0xE2 && $second === 0x80 && (($third >= 0x8B && $third <= 0x8F) || ($third >= 0xAA && $third <= 0xAE)))
            || ($first === 0xE2 && $second === 0x81 && (($third >= 0xA0 && $third <= 0xA4) || ($third >= 0xA6 && $third <= 0xA9)))
            || ($first === 0xEF && $second === 0xBB && $third === 0xBF)
            || ($first === 0xE1 && $second === 0xA0 && $third === 0x8E)) {
            return 3;
        }
        if ($first === 0xF3 && $second === 0xA0 && ($third === 0x80 || $third === 0x81) && $at + 3 < $length) {
            $fourth = ord($text[$at + 3]);
            if ($fourth >= 0x80 && $fourth <= 0xBF) {
                return 4; // U+E0000..U+E007F
            }
        }

        return 0;
    }
}
