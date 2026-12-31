<?php

declare(strict_types=1);

namespace HolySheet\Helpers;

/**
 * CsvBuilder — CSV string OR file path → Holy Sheet schema.
 *
 *   $schema = CsvBuilder::build("Name,Age\nAlice,30\nBob,42");
 *   $schema = CsvBuilder::build('/tmp/users.csv');
 *
 * First row is always treated as headers. Uses PHP's built-in
 * `str_getcsv()` so quoting + embedded newlines + commas-in-fields
 * round-trip correctly. No third-party CSV dependency.
 *
 * A field is a number only when that number is written the same way. Anything
 * else is text, and text a writer would turn into a number or a formula ("007",
 * "=A1") is an object cell, `['value' => '007']`, which it leaves alone.
 */
final class CsvBuilder
{
    /**
     * @param  array<string,mixed>  $options  passthrough to ArrayBuilder (theme, currency, totals, etc.) plus:
     *   - 'delimiter' (default ',')
     *   - 'enclosure' (default '"')
     *   - 'escape' (default none: a backslash is a character like any other)
     *   - 'sheetName' (default 'Sheet 1')
     *   - 'source' ('bytes' for CSV text, 'path' for a trusted local file; omitted guesses locally)
     */
    public static function build(string $csvOrPath, array $options = []): array
    {
        $csv = self::resolveContent($csvOrPath, $options);
        $options = InputSource::without($options);
        // A byte order mark is no part of the first header.
        if (str_starts_with($csv, "\xEF\xBB\xBF")) $csv = substr($csv, 3);
        // fgetcsv knows no lone carriage return; old Mac files end lines with one.
        if (!str_contains($csv, "\n")) $csv = str_replace("\r", "\n", $csv);

        $delimiter = $options['delimiter'] ?? ',';
        $enclosure = $options['enclosure'] ?? '"';
        $escape = $options['escape'] ?? '';
        $sheetName = $options['sheetName'] ?? 'Sheet 1';

        $rows = self::parseRows($csv, $delimiter, $enclosure, $escape);

        if ($rows === []) {
            return ['sheets' => [['name' => $sheetName, 'columns' => [], 'rows' => []]]];
        }

        $headers = array_map(fn ($v) => (string) $v, $rows[0]);
        $dataRows = array_slice($rows, 1);

        // The decimal places each number was written with: "3.00" is 3 with two.
        $places = [];
        foreach ($dataRows as $r => $row) {
            foreach ($row as $c => $cell) {
                if (!is_string($cell)) continue;
                $number = self::numberOf($cell);
                if ($number !== null) {
                    [$dataRows[$r][$c], $places[$c][$r]] = $number;
                } elseif (is_numeric($cell) || ($cell[0] ?? '') === '=') {
                    $dataRows[$r][$c] = ['value' => $cell];
                }
            }
        }

        $schema = ArrayBuilder::build($dataRows, $headers, $sheetName, $options);
        $sheet = &$schema['sheets'][0];
        foreach ($sheet['columns'] as $c => $column) {
            $most = max([0, ...($places[$c] ?? [])]);
            if ($most === 0) continue;
            if (in_array($column['type'], ['integer', 'number', 'currency'], true)) {
                if ($most > ($column['decimals'] ?? 0)) {
                    if ($column['type'] === 'integer') $sheet['columns'][$c]['type'] = 'number';
                    $sheet['columns'][$c]['decimals'] = min(10, $most);
                }
            } elseif ($column['type'] === 'auto') {
                foreach ($places[$c] as $r => $n) {
                    if ($n > 0) $sheet['rows'][$r][$c] = ['value' => $sheet['rows'][$r][$c], 'format' => ['decimals' => min(10, $n)]];
                }
            }
        }

        return $schema;
    }

    /**
     * The number a field is and the decimal places it is written with, or null
     * when writing that number would not give the field back: "007", "+5", "1e5",
     * " 12", more than the 15 digits or 14 decimal places a file holds.
     *
     * @return array{0:int|float,1:int}|null
     */
    private static function numberOf(string $field): ?array
    {
        if (preg_match('/^-?(0|[1-9][0-9]*)(?:\.([0-9]+))?$/D', $field, $m) !== 1) return null;
        $places = $m[2] ?? '';
        $fraction = rtrim($places, '0');
        $digits = ltrim($m[1].$fraction, '0');
        if ($digits === '' && $field[0] === '-') return null; // -0
        if (strlen($digits) > 15 || strlen($m[1]) > 15 || strlen($fraction) > 14) return null;
        if (strlen($places) > 10 && $places !== $fraction) return null; // zeros no format can show

        return [$field + 0, strlen($places)];
    }

    /**
     * Decide whether the input is a path or raw CSV content. A leading
     * "/" or drive letter ("C:\\"), the absence of newlines, AND a
     * readable file at that path → treat as path; otherwise as content.
     */
    private static function resolveContent(string $csvOrPath, array $options = []): string
    {
        $looksLikePath = !str_contains($csvOrPath, "\n") && strlen($csvOrPath) < 4096;
        if (InputSource::isPath($csvOrPath, $options, $looksLikePath) && is_readable($csvOrPath)) {
            $contents = @file_get_contents($csvOrPath);
            if ($contents === false) {
                throw new \RuntimeException("[holy-sheet] failed to read CSV at {$csvOrPath}");
            }
            return $contents;
        }
        if (InputSource::mode($options) === 'path') {
            throw new \RuntimeException('[holy-sheet] could not read the CSV source path.');
        }
        return $csvOrPath;
    }

    /**
     * @return list<list<string>>
     */
    private static function parseRows(string $csv, string $delimiter, string $enclosure, string $escape): array
    {
        // Normalize line endings and split into logical rows. `str_getcsv` on each
        // line handles embedded delimiters but not embedded newlines — so we use
        // fgetcsv via a memory stream to handle multi-line fields properly.
        $stream = fopen('php://memory', 'r+');
        if ($stream === false) {
            throw new \RuntimeException('[holy-sheet] failed to allocate memory stream for CSV parsing');
        }
        fwrite($stream, $csv);
        rewind($stream);

        $rows = [];
        while (($row = fgetcsv($stream, 0, $delimiter, $enclosure, $escape)) !== false) {
            // fgetcsv returns [null] for blank lines — skip those.
            if ($row === [null] || $row === false) continue;
            $rows[] = $row;
        }
        fclose($stream);
        return $rows;
    }
}
