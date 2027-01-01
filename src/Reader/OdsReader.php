<?php

declare(strict_types=1);

namespace HolySheet\Reader;

use HolySheet\Archive\OfficeTemplate;
use HolySheet\Archive\PartXml;
use HolySheet\Archive\SourceArchive;
use HolySheet\Exceptions\SheetNotFoundException;
use HolySheet\Reader\Ods\Ns;
use HolySheet\Reader\Ods\OdsFormula;
use HolySheet\Reader\Ods\OdsStyles;
use HolySheet\Reader\Ods\OdsText;
use HolySheet\Workbook\Cell;
use HolySheet\Workbook\CellAddress;
use HolySheet\Workbook\CellComment;
use HolySheet\Workbook\MergedRegion;
use HolySheet\Workbook\Sheet;
use HolySheet\Workbook\Workbook;
use RuntimeException;
use SimpleXMLElement;

/**
 * OpenDocument Spreadsheet (.ods) reader.
 *
 * Reads content.xml, styles.xml and meta.xml into the same `Workbook` value
 * objects the xlsx reader builds, so `describe()` returns the same schema for
 * either format and a caller needs no branch on the file type.
 *
 * Mapped:
 *   - every value type: float, percentage and currency as numbers, boolean,
 *     string (paragraphs joined with "\n"), date and time as ISO strings in UTC;
 *   - formulas, translated from OpenFormula to A1 (see OdsFormula), with the
 *     cached result as `computedValue`, typed as the xlsx reader types it (a date
 *     result is its serial number, which describe() turns into the ISO date it
 *     shows, as it does for a date-formatted xlsx formula);
 *   - repeated cells and rows, expanded only when they hold something: the
 *     million-row, 16384-column tails every producer writes to pad a sheet out
 *     are skipped, never materialised;
 *   - merged cells (`number-columns-spanned` / `number-rows-spanned`), and
 *     content that sits in a covered cell;
 *   - comments (`office:annotation`) with their author;
 *   - cell formatting and data styles (see OdsStyles);
 *   - document creator and creation date.
 *
 * Not mapped:
 *   - frozen panes and column widths. Panes live in settings.xml as VIEW state,
 *     which a headless conversion does not even write, so nothing here could be
 *     verified; widths are stored for every column whether or not anyone set
 *     one, so reporting them would mark every column as sized;
 *   - row heights, hidden rows and columns, charts, images, named ranges,
 *     conditional formatting, validation, and cells that carry formatting but
 *     no value (the xlsx reader drops those too).
 *
 * LibreOffice stores a typed TRUE or FALSE as the formula `TRUE()` / `FALSE()`;
 * that is read back as the boolean it was entered as, not as a formula.
 */
final class OdsReader
{
    /** Sheet bounds. A repeat past them is padding, and is not followed. */
    private const MAX_ROWS = 1048576;

    private const MAX_COLUMNS = 16384;

    /** Days from the spreadsheet epoch (1899-12-30) to the Unix epoch. */
    private const UNIX_EPOCH_SERIAL = 25569;

    /** The running read limits for this read; set by readArchive(). */
    private ?ReadLimits $limits = null;

    /** @return array<string,mixed> */
    public function describe(string $path, ?string $sheet = null, ?ReadLimits $limits = null): array
    {
        return WorkbookSchema::fromWorkbook($this->readWorkbook($path, $sheet, $limits));
    }

    public function readWorkbook(string $path, ?string $sheet = null, ?ReadLimits $limits = null): Workbook
    {
        return $this->readArchive(SourceArchive::fromPath($path, $limits?->archive() ?? []), $path, $sheet, $limits);
    }

    /**
     * The same read, from an already-opened (and already limit-checked) archive.
     * `$only` reads just the table of that name; an unknown name throws
     * SheetNotFoundException listing every table.
     */
    public function readArchive(SourceArchive $zip, string $path = '(bytes)', ?string $only = null, ?ReadLimits $limits = null): Workbook
    {
        $this->limits = ($limits ?? ReadLimits::from())->forOds();
        $counted = $this->limits;
        $sourceKind = OfficeTemplate::kind($zip, $path, $counted);
        $read = static function (string $part, bool $mixed = false) use ($zip, $counted): ?string {
            $xml = $zip->read($part);
            if ($xml !== null) {
                $counted->part($part, $xml, $mixed);
                $counted->odsPart($part, $xml);
            }

            return $xml;
        };
        $content = $read('content.xml', true);
        if ($content === null) {
            throw new RuntimeException("[holy-sheet] missing content.xml in {$path}");
        }
        // Its automatic styles and its structure, counted before the parse builds them.
        $counted->stylesPart('content.xml', $content);
        $contentXml = PartXml::simple($content);
        if ($contentXml === false) {
            throw new RuntimeException("[holy-sheet] failed to parse content.xml in {$path}");
        }
        $styles = $read('styles.xml', true);
        if (is_string($styles)) {
            $counted->stylesPart('styles.xml', $styles);
        }
        $stylesXml = is_string($styles) ? PartXml::simple($styles) : false;

        $styleIndex = new OdsStyles($contentXml, $stylesXml === false ? null : $stylesXml);

        $hiddenTableStyles = self::hiddenTableStyles($contentXml);

        $sheets = [];
        $body = OdsStyles::child($contentXml, Ns::OFFICE, 'body');
        $spreadsheet = $body === null ? null : OdsStyles::child($body, Ns::OFFICE, 'spreadsheet');
        $names = [];
        if ($spreadsheet !== null) {
            foreach ($spreadsheet->children(Ns::TABLE) as $name => $table) {
                if ($name === 'table') {
                    $names[] = (string) $table->attributes(Ns::TABLE)['name'];
                }
            }
        }
        if ($only !== null && ! in_array($only, $names, true)) {
            throw new SheetNotFoundException($only, $names);
        }
        $counted->sheets($only === null ? count($names) : count(array_keys($names, $only, true)));
        if ($spreadsheet !== null) {
            foreach ($spreadsheet->children(Ns::TABLE) as $name => $table) {
                if ($name === 'table') {
                    if ($only !== null && (string) $table->attributes(Ns::TABLE)['name'] !== $only) {
                        continue;
                    }
                    $sheet = $this->readSheet($table, $styleIndex);
                    if (isset($hiddenTableStyles[(string) $table->attributes(Ns::TABLE)['style-name']])) {
                        $sheet = $sheet->with(['state' => 'hidden']);
                    }
                    $sheets[] = $sheet;
                }
            }
        }

        // A read narrowed to one table is not the workbook, so it names no active sheet.
        $active = null;
        if ($only === null && $sheets !== []) {
            $settings = $read('settings.xml');
            $name = is_string($settings) ? self::activeTable($settings) : null;
            $index = $name === null ? false : array_search($name, array_map(static fn (Sheet $s): string => $s->name, $sheets), true);
            $active = $index === false ? 0 : $index;
        }

        $meta = $read('meta.xml');

        return new Workbook($sheets, is_string($meta) ? self::readMeta($meta) : [], $sourceKind,
            activeSheet: WorkbookSchema::visibleActiveSheet($sheets, $active));
    }

    private function readSheet(SimpleXMLElement $table, OdsStyles $styles): Sheet
    {
        $columns = [];
        $next = 0;
        $hiddenColumnRanges = [];
        self::collectColumns($table, $columns, $next, $hiddenColumnRanges);

        $state = ['row' => 0, 'cells' => [], 'merges' => [], 'hiddenRows' => []];
        $this->walkRows($table, $styles, $columns, $state);

        $sheet = new Sheet(
            name: (string) $table->attributes(Ns::TABLE)['name'],
            cells: $state['cells'],
            mergedRegions: $state['merges'],
        );

        // Hidden ranges, expanded only as far as the sheet holds anything: the
        // padding rows and columns every producer repeats to the sheet's edge
        // are often written hidden, and would otherwise expand to a million rows.
        [$maxRow, $maxCol] = $sheet->extent();

        return $sheet->with([
            'hiddenRows' => $this->expandRanges($state['hiddenRows'], 1, $maxRow),
            'hiddenColumns' => $this->expandRanges($hiddenColumnRanges, 0, $maxCol),
        ]);
    }

    /**
     * @param  list<array{0:int,1:int}>  $ranges  inclusive
     * @return list<int>
     */
    private function expandRanges(array $ranges, int $min, int $max): array
    {
        $clamped = [];
        foreach ($ranges as [$first, $last]) {
            $first = max($first, $min);
            $last = min($last, $max);
            if ($first <= $last) $clamped[] = [$first, $last];
        }
        $this->limits?->repeatedIndexes($clamped);
        $out = [];
        foreach ($clamped as [$first, $last]) {
            for ($i = $first; $i <= $last; $i++) {
                $out[$i] = $i;
            }
        }
        ksort($out);

        return array_values($out);
    }

    /**
     * Automatic table styles that hide their sheet (`table:display="false"`).
     *
     * @return array<string,true>
     */
    private static function hiddenTableStyles(SimpleXMLElement $content): array
    {
        $out = [];
        $auto = OdsStyles::child($content, Ns::OFFICE, 'automatic-styles');
        if ($auto === null) {
            return $out;
        }
        foreach ($auto->children(Ns::STYLE) as $name => $el) {
            if ($name !== 'style' || (string) $el->attributes(Ns::STYLE)['family'] !== 'table') {
                continue;
            }
            $props = OdsStyles::child($el, Ns::STYLE, 'table-properties');
            if ($props !== null && (string) $props->attributes(Ns::TABLE)['display'] === 'false') {
                $out[(string) $el->attributes(Ns::STYLE)['name']] = true;
            }
        }

        return $out;
    }

    /** `collapse` and `filter` both keep a row or column off the screen. */
    private static function isHiddenVisibility(SimpleXMLElement $el): bool
    {
        $v = (string) ($el->attributes(Ns::TABLE)['visibility'] ?? '');

        return $v === 'collapse' || $v === 'filter';
    }

    /**
     * Column default cell styles stay as disjoint runs, without expanding padding.
     *
     * @param  list<array{int,int,string}>  $columns
     */
    private static function collectColumns(SimpleXMLElement $container, array &$columns, int &$next, array &$hidden = []): void
    {
        foreach ($container->children(Ns::TABLE) as $name => $el) {
            if ($name === 'table-column') {
                $attrs = $el->attributes(Ns::TABLE);
                $repeat = max(1, (int) (string) ($attrs['number-columns-repeated'] ?? '1'));
                $style = (string) ($attrs['default-cell-style-name'] ?? '');
                if ($style !== '') {
                    $columns[] = [$next, min($next + $repeat, self::MAX_COLUMNS) - 1, $style];
                }
                if (self::isHiddenVisibility($el)) {
                    $hidden[] = [$next, $next + $repeat - 1];
                }
                $next += $repeat;
            } elseif (in_array($name, ['table-columns', 'table-header-columns', 'table-column-group'], true)) {
                self::collectColumns($el, $columns, $next, $hidden);
            }
            if ($next >= self::MAX_COLUMNS) return;
        }
    }

    /** Find the style of a column without materializing its repeated range. */
    private static function columnStyle(array $columns, int $column): ?string
    {
        $low = 0;
        $high = count($columns) - 1;
        while ($low <= $high) {
            $mid = intdiv($low + $high, 2);
            [$first, $last, $style] = $columns[$mid];
            if ($column < $first) $high = $mid - 1;
            elseif ($column > $last) $low = $mid + 1;
            else return $style;
        }
        return null;
    }

    /**
     * @param  list<array{int,int,string}>  $columns
     * @param  array{row:int,cells:array<string,Cell>,merges:list<MergedRegion>}  $state
     */
    private function walkRows(SimpleXMLElement $container, OdsStyles $styles, array $columns, array &$state): void
    {
        foreach ($container->children(Ns::TABLE) as $name => $el) {
            if ($state['row'] >= self::MAX_ROWS) return;

            if ($name === 'table-row') {
                $this->readRow($el, $styles, $columns, $state);
            } elseif (in_array($name, ['table-header-rows', 'table-rows', 'table-row-group'], true)) {
                $this->walkRows($el, $styles, $columns, $state);
            }
        }
    }

    /**
     * @param  list<array{int,int,string}>  $columns
     * @param  array{row:int,cells:array<string,Cell>,merges:list<MergedRegion>}  $state
     */
    private function readRow(SimpleXMLElement $row, OdsStyles $styles, array $columns, array &$state): void
    {
        $rowAttrs = $row->attributes(Ns::TABLE);
        $repeat = max(1, (int) (string) ($rowAttrs['number-rows-repeated'] ?? '1'));
        $rowStyle = (string) ($rowAttrs['default-cell-style-name'] ?? '');
        if (self::isHiddenVisibility($row)) {
            // 1-based, inclusive; clamped to the sheet's extent once it is known
            $state['hiddenRows'][] = [$state['row'] + 1, $state['row'] + $repeat];
        }

        // One pass over the cells, reading each one that holds anything ONCE,
        // however many columns and rows it repeats across.
        $runs = []; // [first column, columns, what was read, span, style name]
        $column = 0;
        foreach ($row->children(Ns::TABLE) as $name => $cell) {
            if ($name !== 'table-cell' && $name !== 'covered-table-cell') continue;

            $attrs = $cell->attributes(Ns::TABLE);
            $span = $name === 'table-cell'
                ? [max(1, (int) (string) ($attrs['number-columns-spanned'] ?? '1')), max(1, (int) (string) ($attrs['number-rows-spanned'] ?? '1'))]
                : [1, 1];
            $read = $this->readCell($cell);

            $count = max(1, (int) (string) ($attrs['number-columns-repeated'] ?? '1'));
            if ($read !== null || $span !== [1, 1]) {
                $style = (string) ($attrs['style-name'] ?? '');
                $runs[] = [$column, min($count, self::MAX_COLUMNS - $column), $read, $span, $style];
            }

            $column += $count;
            if ($column >= self::MAX_COLUMNS) break;
        }

        if ($runs === []) {
            $state['row'] += $repeat;
            return;
        }

        // The whole repeat block is counted before any of it is expanded: one
        // cell repeated across a sheet is billions of cells from one element,
        // and so is an empty one that spans its neighbours, as a merged region
        // for each.
        $rowsHere = min($repeat, self::MAX_ROWS - $state['row']);
        if ($this->limits !== null) {
            $width = $values = $stored = $spans = 0;
            foreach ($runs as [$first, $count, $read, $span]) {
                $width = max($width, $first + $count);
                if ($span !== [1, 1]) $spans += $count;
                if ($read !== null) {
                    $values += $count;
                    $stored++;
                }
            }
            $this->limits->sheet($state['row'] + $rowsHere, $width, $values * $rowsHere);
            $this->limits->repeatedCells($values * $rowsHere - $stored);
            $this->limits->mergedRegions($spans * $rowsHere);
            foreach ($runs as [, $count, $read]) {
                if ($read !== null && $count * $rowsHere > 1) {
                    $this->limits->repeatedText(($count * $rowsHere - 1) * self::textBytes($read));
                }
            }
        }

        // What is the same in every row the block repeats is worked out once.
        $entries = [];
        foreach ($runs as [$first, $count, $read, $span, $style]) {
            for ($col = $first; $col < $first + $count; $col++) {
                $until = $span === [1, 1] ? null : CellAddress::letter(min($col + $span[0], self::MAX_COLUMNS) - 1);
                $format = $value = null;
                if ($read !== null) {
                    $styleName = $style !== '' ? $style : ($rowStyle !== '' ? $rowStyle : (self::columnStyle($columns, $col) ?? 'Default'));
                    $format = $styles->cellFormat($styleName, $read['type'], $read['currency'], $read['dateHasTime']);
                    $value = $read['value'];
                    if ($read['seconds'] !== null) {
                        // A date or time value always has a date or datetime format by now.
                        $value = gmdate($format?->displayFormat === 'date' && $read['seconds'] % 86400 === 0 ? 'Y-m-d' : 'Y-m-d\TH:i:s\Z', $read['seconds']);
                    }
                }
                $entries[] = [CellAddress::letter($col), $until, $span[1] - 1, $read, $format, $value];
            }
        }

        for ($r = 0; $r < $rowsHere; $r++) {
            $rowNumber = $state['row'] + 1;
            foreach ($entries as [$letter, $until, $down, $read, $format, $value]) {
                $address = $letter.$rowNumber;

                if ($until !== null) {
                    $state['merges'][] = new MergedRegion($address, $until.min($rowNumber + $down, self::MAX_ROWS));
                }
                if ($read === null) continue;

                $state['cells'][$address] = new Cell(
                    address: $address,
                    value: $value,
                    formula: $read['formula'],
                    format: $format,
                    comment: $read['comment'],
                    cachedValue: $read['cached'],
                );
            }
            $state['row']++;
        }
    }

    /**
     * The bytes of text in one cell, as `ReadLimits::repeatedText()` counts them.
     *
     * @param  array<string,mixed>  $read
     */
    private static function textBytes(array $read): int
    {
        $bytes = 0;
        foreach ([$read['value'], $read['formula'], $read['cached'], $read['comment']?->text, $read['comment']?->author] as $text) {
            if (is_string($text)) $bytes += strlen($text);
        }

        return $bytes;
    }

    /**
     * Everything about a cell that does not depend on where it is, or null when
     * it holds nothing. A cell holds something when it has a value type, a
     * formula, a comment, or text; with only a style it is formatting over
     * nothing, as in xlsx.
     *
     * A date or time value becomes an ISO string only once the cell's format has
     * decided date or datetime, so it is carried as `seconds` (Unix, UTC) until
     * then, and `value` is null.
     *
     * @return array{value:string|int|float|bool|null,formula:?string,cached:string|int|float|bool|null,type:?string,currency:?string,dateHasTime:bool,comment:?CellComment,seconds:?int}|null
     */
    private function readCell(SimpleXMLElement $cell): ?array
    {
        $office = $cell->attributes(Ns::OFFICE);
        $type = isset($office['value-type']) ? (string) $office['value-type'] : null;
        $text = OdsText::paragraphs($cell, $this->limits);
        $formulaAttr = $cell->attributes(Ns::TABLE)['formula'] ?? null;
        $annotation = OdsStyles::child($cell, Ns::OFFICE, 'annotation');
        if ($type === null && $formulaAttr === null && $annotation === null && ($text ?? '') === '') {
            return null;
        }

        $seconds = null;
        $dateHasTime = false;
        switch ($type) {
            case 'float':
            case 'percentage':
            case 'currency':
                $value = self::number((string) ($office['value'] ?? ''));
                break;
            case 'boolean':
                $value = in_array(strtolower(trim((string) ($office['boolean-value'] ?? ''))), ['true', '1'], true);
                break;
            case 'date':
                $raw = trim((string) ($office['date-value'] ?? ''));
                $seconds = self::dateSeconds($raw);
                $dateHasTime = str_contains($raw, 'T');
                $value = null;
                break;
            case 'time':
                $seconds = self::durationSeconds((string) ($office['time-value'] ?? ''));
                $seconds = $seconds === null ? null : $seconds - self::UNIX_EPOCH_SERIAL * 86400;
                $value = null;
                break;
            case 'string':
                $error = (string) ($cell->attributes(Ns::CALCEXT)['value-type'] ?? '') === 'error';
                $value = isset($office['string-value']) && !$error ? (string) $office['string-value'] : ($text ?? '');
                break;
            default:
                $value = $text !== null && $text !== '' ? $text : null;
        }

        $formula = null;
        $cached = null;
        if ($formulaAttr !== null) {
            $translated = OdsFormula::toA1((string) $formulaAttr);
            $literalBoolean = $type === 'boolean' && preg_match('/^\s*(TRUE|FALSE)\(\)\s*$/i', $translated) === 1;
            if (!$literalBoolean) {
                $formula = $translated;
                $cached = $seconds !== null ? self::serial($seconds) : $value;
                $value = null;
                $seconds = null;
            }
        }

        $comment = null;
        if ($annotation !== null) {
            $creator = OdsStyles::child($annotation, Ns::DC, 'creator');
            $author = $creator === null ? '' : trim((string) $creator);
            $comment = new CellComment(OdsText::paragraphs($annotation, $this->limits) ?? '', $author === '' ? null : $author);
        }

        return [
            'value' => $value,
            'formula' => $formula,
            'cached' => $cached,
            'type' => $type,
            'currency' => isset($office['currency']) ? trim((string) $office['currency']) : null,
            'dateHasTime' => $dateHasTime,
            'comment' => $comment,
            'seconds' => $seconds,
        ];
    }

    /** `office:value` as the xlsx reader coerces `<v>`: an integer when it is one. */
    private static function number(string $raw): int|float|null
    {
        $raw = trim($raw);
        if ($raw === '') return null;
        // `+ 0`, not a cast: a cast makes 9223372036854775807 of anything larger.
        if (preg_match('/^-?\d+$/', $raw) === 1) return $raw + 0;

        return is_numeric($raw) ? (float) $raw : null;
    }

    /**
     * `office:date-value` -> whole seconds since the Unix epoch, in UTC.
     *
     * `2024-03-15`, `2024-03-15T10:30:00`, fractional seconds, and a trailing
     * `Z` or `+02:00`. A value with no zone is taken as written, which is how
     * both LibreOffice and Excel treat a cell's date. Fractions round to the
     * nearest second, as the xlsx reader rounds a serial.
     */
    private static function dateSeconds(string $raw): ?int
    {
        if (preg_match('/^(-?\d{4,})-(\d{2})-(\d{2})(?:T(\d{2}):(\d{2})(?::(\d{2})(\.\d+)?)?)?(Z|[+-]\d{2}:?\d{2})?$/', $raw, $m) !== 1) {
            return null;
        }
        $days = self::daysFromCivil((int) $m[1], (int) $m[2], (int) $m[3]);
        $seconds = $days * 86400
            + (int) ($m[4] ?? 0) * 3600
            + (int) ($m[5] ?? 0) * 60
            + (int) ($m[6] ?? 0);
        $fraction = isset($m[7]) && $m[7] !== '' ? (float) ('0'.$m[7]) : 0.0;

        $zone = $m[8] ?? '';
        if ($zone !== '' && $zone !== 'Z') {
            $digits = str_replace(':', '', substr($zone, 1));
            $offset = (int) substr($digits, 0, 2) * 3600 + (int) substr($digits, 2, 2) * 60;
            $seconds -= $zone[0] === '-' ? -$offset : $offset;
        }

        return $seconds + (int) round($fraction);
    }

    /** `office:time-value` (`PT10H30M00S`, `P1DT2H`, `-PT1H`) -> whole seconds. */
    private static function durationSeconds(string $raw): ?int
    {
        if (preg_match('/^(-)?P(?:(\d+)D)?(?:T(?:(\d+)H)?(?:(\d+)M)?(?:(\d+(?:\.\d+)?)S)?)?$/', trim($raw), $m) !== 1) {
            return null;
        }
        $seconds = (int) ($m[2] ?? 0) * 86400
            + (int) ($m[3] ?? 0) * 3600
            + (int) ($m[4] ?? 0) * 60
            + (float) (($m[5] ?? '') === '' ? 0 : $m[5]);
        $seconds = (int) round($seconds);

        return ($m[1] ?? '') === '-' ? -$seconds : $seconds;
    }

    /** Days since 1970-01-01 in the proleptic Gregorian calendar (Hinnant's algorithm). */
    private static function daysFromCivil(int $year, int $month, int $day): int
    {
        $year -= $month <= 2 ? 1 : 0;
        $era = intdiv($year >= 0 ? $year : $year - 399, 400);
        $yoe = $year - $era * 400;
        $doy = intdiv(153 * ($month + ($month > 2 ? -3 : 9)) + 2, 5) + $day - 1;
        $doe = $yoe * 365 + intdiv($yoe, 4) - intdiv($yoe, 100) + $doy;

        return $era * 146097 + $doe - 719468;
    }

    /** Unix seconds -> spreadsheet serial, an integer when it is a whole day. */
    private static function serial(int $seconds): int|float
    {
        $total = $seconds + self::UNIX_EPOCH_SERIAL * 86400;

        return $total % 86400 === 0 ? intdiv($total, 86400) : $total / 86400;
    }

    /** @return array<string,string> */
    private static function readMeta(string $xml): array
    {
        $doc = PartXml::simple($xml);
        if ($doc === false) return [];
        $meta = OdsStyles::child($doc, Ns::OFFICE, 'meta');
        if ($meta === null) return [];

        $out = [];
        $creator = OdsStyles::child($meta, Ns::META, 'initial-creator') ?? OdsStyles::child($meta, Ns::DC, 'creator');
        if ($creator !== null && trim((string) $creator) !== '') {
            $out['creator'] = trim((string) $creator);
        }
        $created = OdsStyles::child($meta, Ns::META, 'creation-date');
        if ($created !== null && trim((string) $created) !== '') {
            $value = trim((string) $created);
            // ODF dates carry no zone unless one is written; the schema's are UTC.
            $out['created'] = preg_match('/(Z|[+-]\d{2}:?\d{2})$/', $value) === 1 ? $value : $value.'Z';
        }

        return $out;
    }

    /**
     * The table the document opens on, by name: the `ActiveTable` item of the
     * first entry of the `Views` map in settings.xml's `ooo:view-settings`, as
     * LibreOffice writes it. Null when the part does not say. CC-fancy-0050.
     */
    private static function activeTable(string $xml): ?string
    {
        $doc = PartXml::simple($xml);
        if ($doc === false) return null;
        $settings = OdsStyles::child($doc, Ns::OFFICE, 'settings');
        if ($settings === null) return null;

        $view = self::configNamed($settings, 'config-item-set', 'ooo:view-settings');
        $views = $view === null ? null : self::configNamed($view, 'config-item-map-indexed', 'Views');
        $entry = $views === null ? null : OdsStyles::child($views, Ns::CONFIG, 'config-item-map-entry');
        $item = $entry === null ? null : self::configNamed($entry, 'config-item', 'ActiveTable');

        return $item === null ? null : (string) $item;
    }

    /** The first `config:<element>` child of `$parent` whose `config:name` is `$name`. */
    private static function configNamed(SimpleXMLElement $parent, string $element, string $name): ?SimpleXMLElement
    {
        foreach ($parent->children(Ns::CONFIG) as $local => $child) {
            if ($local === $element && (string) $child->attributes(Ns::CONFIG)['name'] === $name) {
                return $child;
            }
        }

        return null;
    }
}
