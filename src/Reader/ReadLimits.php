<?php

declare(strict_types=1);

namespace HolySheet\Reader;

use HolySheet\Archive\SourceArchive;
use HolySheet\Archive\TagLimit;
use HolySheet\Exceptions\ArchiveRefused;
use HolySheet\Exceptions\ReadLimitExceeded;
use HolySheet\Archive\PartXml;
use HolySheet\Workbook\CellAddress;

/**
 * How big a spreadsheet a read will expand, beyond the archive guard's byte
 * limits. The archive guard bounds the bytes of each part; these bound what
 * those bytes turn into, which is where a read spends its memory: a 64 MiB
 * part can hold millions of `<c>` elements, and one ODS cell can repeat
 * across a whole sheet.
 *
 * - `maxRows`, `maxColumns`: per sheet, the highest row and column it uses (a
 *   cell, or a `<row>` / `<col>` element). Default: Excel's own sheet limits.
 * - `maxCells`: the whole workbook, counted sheet by sheet.
 * - `maxSharedStrings`: entries in xl/sharedStrings.xml.
 * - `maxDataValidations`: the whole workbook, every range a data validation covers.
 * - `maxRepeatedCells`: the whole workbook, the cells a file repeats instead of
 *   storing: ODS repeat counts, and a sheet part a second `<sheet>` names too.
 *   They count toward `maxCells` as well. A stored cell costs its writer bytes,
 *   so the byte limits bound it; a repeated one costs nothing.
 * - `maxRepeatedTextBytes`: the whole workbook, the bytes (UTF-8) of text cells
 *   share or repeat, once for every cell that has it: shared strings, the text
 *   of repeated ODS cells, and the spaces an ODS `text:s` stands for.
 * - `maxMergedRegions`: the whole workbook, a repeated ODS span once for each repeat.
 * - `maxColumnDefinitions`: per sheet, its `<col>` elements.
 * - `maxSheets`: the sheets the read is asked for.
 * - `maxStyles`: the whole workbook, every entry of its style lists (STYLE_LISTS):
 *   in xl/styles.xml the cell formats, cell style formats, named styles, fonts,
 *   fills, borders, number formats and differential formats, added up; in an ODS
 *   file the common and automatic styles of styles.xml and content.xml.
 * - `maxElements`: per part, its XML elements, used or not: each becomes a node.
 * - `maxAttributes`: per XML element. libxml compares each attribute with all
 *   before it, so 100,000 of them on one element ran for minutes.
 * - `maxNamespaceLookups`: the whole file, the namespace declarations in scope
 *   added up over its XML elements and attributes (TagLimit). libxml looks
 *   through them for each name, at some 6 ns each. A part read again counts again.
 *
 * Every check runs before the thing it bounds is built: a part's elements are
 * counted before it is parsed, a worksheet from its text before one Cell
 * exists, the shared-strings table before one string is rendered, an ODS repeat
 * before it is expanded. A refusal is a `ReadLimitExceeded` naming the limit,
 * its value and the count.
 *
 * Why these defaults: a cell takes some 500 to 700 bytes once read, in every
 * port, so `maxCells` keeps the cells of a read under 4 GB, and
 * `maxRepeatedCells` those a tiny file can ask for under some 200 MB. Five defaults
 * are at least a share of an archive limit, see from(), so an app that raised the
 * byte limits for a big workbook has raised these.
 *
 * Since 2.14.0 the same `limits` option also carries the archive guard's five
 * limits (ARCHIVE_DEFAULTS), so every limit a read enforces is one setting:
 * positive integers keyed by name. An unknown key or a bad read limit refuses
 * with `ArchiveRefused('read_limits')`, a bad archive limit with
 * `ArchiveRefused('archive_limits')`, each naming the setting. The read
 * defaults and their measurements are in the 2.13.0 CHANGELOG entry; the
 * measured ceilings per port are in the README's "Large workbooks".
 *
 * @internal one instance per read; it carries the running cell count
 */
final class ReadLimits
{
    public const DEFAULTS = [
        'maxRows' => 1048576,
        'maxColumns' => 16384,
        'maxCells' => 5368709,
        'maxSharedStrings' => 20000000,
        'maxDataValidations' => 100000,
        'maxRepeatedCells' => 250000,
        'maxRepeatedTextBytes' => 268435456,
        'maxMergedRegions' => 100000,
        'maxColumnDefinitions' => 16384,
        'maxSheets' => 10000,
        'maxStyles' => 50000,
        'maxElements' => 8388608,
        'maxAttributes' => 256,
        'maxNamespaceLookups' => 268435456,
    ];

    /** The most `maxCells` grows to by itself. An app can still set more. */
    public const MOST_CELLS = 20000000;

    /** The lists whose entries are styles, by local name, directly under the root of a part: .xlsx, then .ods. */
    private const STYLE_LISTS = [
        'cellXfs' => true, 'cellStyleXfs' => true, 'cellStyles' => true, 'fonts' => true, 'fills' => true,
        'borders' => true, 'numFmts' => true, 'dxfs' => true,
        'styles' => true, 'automatic-styles' => true,
    ];

    /** What a part used again counts for at least, so that tiny ones are bounded too. */
    private const LEAST_REUSED_BYTES = 4096;

    /**
     * The archive guard's limits, which the same `limits` option sets (since
     * 2.14.0): `maxArchiveBytes`, `maxEntries`, `maxPartBytes`,
     * `maxExpandedBytes`, `maxCompressionRatio`.
     */
    public const ARCHIVE_DEFAULTS = SourceArchive::DEFAULTS;

    private int $cells = 0;

    private int $validations = 0;

    private int $repeatedCells = 0;

    private int $textBytes = 0;

    private int $merges = 0;

    /** @var array<string,int> the styles of each part counted so far, by name */
    private array $styles = [];

    private int $reusedBytes = 0;

    private int $namespaceLookups = 0;

    /** @var array<string,int> the namespace lookups of each part read so far, by name */
    private array $partsRead = [];

    /** @var array<string,int> column letters => index, bounded so a hostile part cannot grow it */
    private array $letterCache = [];

    /**
     * @param  array<string,int>  $limits
     * @param  array<string,int>  $archive
     */
    private function __construct(private readonly array $limits, private readonly array $archive) {}

    /**
     * Any of the limits, by name. A read limit that is not a positive
     * integer, or a name that is no limit, is `ArchiveRefused('read_limits')`;
     * a bad archive limit is `ArchiveRefused('archive_limits')`. The message
     * names the setting. Every key is checked before anything is opened.
     *
     * A limit that is not given has its default, and five defaults are at least
     * a share of an archive limit: `maxCells` one for 50 bytes of
     * `maxExpandedBytes` (to 20,000,000), `maxRepeatedTextBytes` all of it,
     * `maxElements` one for 8 bytes of `maxPartBytes`, `maxNamespaceLookups` 4
     * for each byte of `maxPartBytes` or 1 for each of `maxExpandedBytes`,
     * whichever is more. No ordinary file is that dense, so these stop a crafted one without asking an app that raised the
     * byte limits for more. `maxColumnDefinitions` is at least `maxColumns`.
     *
     * @param  array<mixed>  $limits
     */
    public static function from(array $limits = []): self
    {
        $read = $archive = [];
        foreach ($limits as $key => $value) {
            if (array_key_exists($key, self::ARCHIVE_DEFAULTS)) {
                $archive[$key] = $value;

                continue;
            }
            if (! array_key_exists($key, self::DEFAULTS) || ! is_int($value) || $value < 1) {
                throw ArchiveRefused::badSetting('read_limits', $key, array_key_exists($key, self::DEFAULTS));
            }
            $read[$key] = $value;
        }

        $bytes = SourceArchive::resolveLimits($archive);
        $least = [
            'maxCells' => min(self::MOST_CELLS, intdiv($bytes['maxExpandedBytes'], 50)),
            'maxRepeatedTextBytes' => $bytes['maxExpandedBytes'],
            'maxElements' => intdiv($bytes['maxPartBytes'], 8),
            'maxColumnDefinitions' => $read['maxColumns'] ?? 0,
            'maxNamespaceLookups' => max(4 * $bytes['maxPartBytes'], $bytes['maxExpandedBytes']),
        ];
        $resolved = $read + self::DEFAULTS;
        foreach ($least as $key => $value) {
            if (! isset($read[$key])) {
                $resolved[$key] = max($resolved[$key], $value);
            }
        }

        return new self($resolved, $bytes);
    }

    public function max(string $limit): int
    {
        return $this->limits[$limit] ?? $this->archive[$limit];
    }

    /** @return array<string,int> the archive limits, resolved over their defaults */
    public function archive(): array
    {
        return $this->archive;
    }

    public function sharedStrings(int $count): void
    {
        self::check('maxSharedStrings', $this->limits['maxSharedStrings'], $count);
    }

    /** The ranges one more data validation covers, before a rule is built for each. */
    public function dataValidations(int $ranges): void
    {
        $this->validations += $ranges;
        self::check('maxDataValidations', $this->limits['maxDataValidations'], $this->validations);
    }

    /** The sheets a read is about to build. */
    public function sheets(int $count): void
    {
        self::check('maxSheets', $this->limits['maxSheets'], $count);
    }

    /**
     * Count the styles of a part BEFORE it is parsed, and add them to those of
     * the workbook's other parts. A part is counted once, however many times it
     * is parsed. Every entry of every list counts, whatever its name or prefix
     * and whether the read uses it or not: each becomes a node, and most a value.
     */
    public function stylesPart(string $name, string $xml): void
    {
        if (isset($this->styles[$name])) {
            return;
        }
        $count = 0;
        $inList = false;
        $visit = static function (int $depth, string $prefix, string $element) use (&$count, &$inList): void {
            if ($depth === 1) {
                $inList = isset(self::STYLE_LISTS[$element]);
            } elseif ($depth === 2 && $inList) {
                $count++;
            }
        };
        if (! PartXml::stream($xml, 2, $visit)) {
            // Malformed: recounted without libxml, as worksheetPart() does.
            $count = 0;
            $inList = false;
            PartXml::scanTags($xml, 2, $visit);
        }
        $this->styles[$name] = $count;
        self::check('maxStyles', $this->limits['maxStyles'], array_sum($this->styles));
    }

    /** Merged regions about to be built. */
    public function mergedRegions(int $count): void
    {
        $this->merges += $count;
        self::check('maxMergedRegions', $this->limits['maxMergedRegions'], $this->merges);
    }

    /** Cells about to be built that the file does not store one by one; `sheet()` counts them too. */
    public function repeatedCells(int $count): void
    {
        $this->repeatedCells += $count;
        self::check('maxRepeatedCells', $this->limits['maxRepeatedCells'], $this->repeatedCells);
    }

    /** Bytes of text (UTF-8) one more use of a shared or repeated text comes to, before it is made. */
    public function repeatedText(int $bytes): void
    {
        $this->textBytes += $bytes;
        self::check('maxRepeatedTextBytes', $this->limits['maxRepeatedTextBytes'], $this->textBytes);
    }

    /**
     * One part of the package, BEFORE it is parsed. Refuses more elements, or
     * more attributes on one element, than the limits allow: every element of a
     * part becomes a node, used or not. A part read a second time (many sheets
     * may name one part) costs its bytes again, and those count against
     * `maxExpandedBytes` as the first reading's did, and its namespace lookups
     * count again. True when it was read before.
     */
    public function part(string $name, string $xml): bool
    {
        if (isset($this->partsRead[$name])) {
            $this->reusedBytes += max(strlen($xml), self::LEAST_REUSED_BYTES);
            if ($this->reusedBytes > $this->archive['maxExpandedBytes']) {
                throw ArchiveRefused::overLimit('maxExpandedBytes', $this->archive['maxExpandedBytes'], $this->reusedBytes);
            }
            $this->namespaceLookups += $this->partsRead[$name];
            self::check('maxNamespaceLookups', $this->limits['maxNamespaceLookups'], $this->namespaceLookups);

            return true;
        }
        $before = $this->namespaceLookups;
        $this->elements($xml);
        $this->partsRead[$name] = $this->namespaceLookups - $before;

        return false;
    }

    /**
     * The elements of one part, the attributes of each and the namespace lookups
     * of the file with it, against the limits, before it is parsed.
     */
    public function elements(string $xml): void
    {
        $this->namespaceLookups = TagLimit::check(
            $xml,
            $this->limits['maxAttributes'],
            $this->limits['maxNamespaceLookups'],
            $this->namespaceLookups,
        );
        PartXml::count($xml, $this->limits['maxElements'], fn (int $count) => self::check('maxElements', $this->limits['maxElements'], $count));
    }

    /** One sheet's extent and cell count, in the order the checks are made: rows, columns, cells. */
    public function sheet(int $rows, int $columns, int $cells): void
    {
        self::check('maxRows', $this->limits['maxRows'], $rows);
        self::check('maxColumns', $this->limits['maxColumns'], $columns);
        $this->cells += $cells;
        self::check('maxCells', $this->limits['maxCells'], $this->cells);
    }

    /**
     * Count a worksheet part BEFORE it is parsed: the highest row a `<row r>`
     * or a cell uses, the highest column a cell or a `<col max>` uses, and
     * every `<c>` element. It streams the part (PartXml::stream), so it holds
     * nothing: until 2.14.0 this walked the parsed tree, and by then the tree
     * was built, so a limit could refuse a 10,000,000-cell sheet only after
     * libxml had spent gigabytes on it (and PHP's memory_limit, which does not
     * see libxml's allocations, never stopped it).
     *
     * It matches what the parse reads: the first unprefixed `cols` and
     * `sheetData` under the root, their unprefixed `col` / `row` children, and
     * a row's unprefixed `c` children, as SimpleXML property access does. A
     * part that turns out malformed is counted up to the error, so a limit
     * still refuses it.
     */
    public function worksheetPart(string $xml, bool $again = false): void
    {
        $rows = $columns = $cells = $definitions = $merges = 0;
        $seenCols = $seenSheetData = $seenMerges = false;
        $in = null;      // 'cols' | 'sheetData' | 'mergeCells' | null: the depth-1 element we are inside
        $inRow = false;
        $visit = function (int $depth, string $prefix, string $name, \XMLReader|array $attrs) use (&$rows, &$columns, &$cells, &$definitions, &$merges, &$seenCols, &$seenSheetData, &$seenMerges, &$in, &$inRow): void {
            $mine = $prefix === '';
            if ($depth === 1) {
                $in = null;
                if ($mine && $name === 'cols' && ! $seenCols) {
                    [$in, $seenCols] = ['cols', true];
                } elseif ($mine && $name === 'sheetData' && ! $seenSheetData) {
                    [$in, $seenSheetData] = ['sheetData', true];
                } elseif ($mine && $name === 'mergeCells' && ! $seenMerges) {
                    [$in, $seenMerges] = ['mergeCells', true];
                }

                return;
            }
            if ($depth === 2) {
                $inRow = false;
                if ($in === 'cols' && $mine && $name === 'col') {
                    $definitions++;
                    $columns = max($columns, self::number(self::attribute($attrs, 'max')));
                } elseif ($in === 'sheetData' && $mine && $name === 'row') {
                    $rows = max($rows, self::number(self::attribute($attrs, 'r')));
                    $inRow = true;
                } elseif ($in === 'mergeCells' && $mine && $name === 'mergeCell') {
                    $merges++;
                }

                return;
            }
            if ($depth === 3 && $inRow && $mine && $name === 'c') {
                // Refused the moment the workbook passes maxCells, rather than
                // after streaming the rest: the message already says "at least".
                if (++$cells + $this->cells > $this->limits['maxCells']) {
                    throw new ReadLimitExceeded('maxCells', $this->limits['maxCells'], $cells + $this->cells);
                }
                [$columns, $rows] = $this->cellExtent(self::attribute($attrs, 'r'), $columns, $rows);
            }
        };
        if (! PartXml::stream($xml, 3, $visit)) {
            // Malformed: what XMLReader delivered depends on the libxml version
            // (PartXml::scanTags says why), so count again without it.
            $rows = $columns = $cells = $definitions = $merges = 0;
            $seenCols = $seenSheetData = $seenMerges = $inRow = false;
            $in = null;
            PartXml::scanTags($xml, 3, $visit);
        }
        $this->sheet($rows, $columns, $cells);
        if ($again) {
            $this->repeatedCells($cells);
        }
        self::check('maxColumnDefinitions', $this->limits['maxColumnDefinitions'], $definitions);
        $this->mergedRegions($merges);
    }

    /** @param  \XMLReader|array<string,string>  $attrs */
    private static function attribute(\XMLReader|array $attrs, string $name): string
    {
        return is_array($attrs) ? ($attrs[$name] ?? '') : (string) $attrs->getAttribute($name);
    }

    /**
     * Count a shared-strings part BEFORE it is parsed: its root's unprefixed
     * `si` children, streamed, so a table too big to parse is refused without
     * being parsed. A malformed part is counted up to the error.
     */
    public function sharedStringsPart(string $xml): void
    {
        $count = 0;
        $visit = function (int $depth, string $prefix, string $name) use (&$count): void {
            if ($depth === 1 && $prefix === '' && $name === 'si') {
                $count++;
            }
        };
        if (! PartXml::stream($xml, 1, $visit)) {
            // Malformed: recounted without libxml, as worksheetPart() does.
            $count = 0;
            PartXml::scanTags($xml, 1, $visit);
        }
        $this->sharedStrings($count);
    }

    /**
     * The extent one cell address adds: `[columns, rows]` after it.
     *
     * @return array{0:int,1:int}
     */
    private function cellExtent(string $r, int $columns, int $rows): array
    {
        // Fast path for the canonical form every writer emits; the same answer
        // address() gives, without a regex per cell.
        $n = strspn($r, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ');
        $d = strspn($r, '0123456789', $n);
        if ($n >= 1 && $n <= 7 && $d >= 1 && $d <= 15 && $n + $d === strlen($r)) {
            $letters = substr($r, 0, $n);
            $col = $this->letterCache[$letters] ?? null;
            if ($col === null) {
                $col = CellAddress::index($letters);
                if (count($this->letterCache) < 20000) {
                    $this->letterCache[$letters] = $col;
                }
            }

            return [max($columns, $col + 1), max($rows, (int) substr($r, $n))];
        }
        $at = self::address($r);

        return $at === null ? [$columns, $rows] : [max($columns, $at[0] + 1), max($rows, $at[1])];
    }

    /**
     * `[column index, row]` of an A1 address, or null. Bounded to seven letters
     * and fifteen digits, so the numbers stay exact integers in all three
     * ports; an address outside that is not one any sheet has, and is not
     * counted toward rows or columns (it still counts as a cell).
     *
     * @return array{0:int,1:int}|null
     */
    public static function address(string $address): ?array
    {
        if (preg_match('/^([A-Z]{1,7})([0-9]{1,15})$/', strtoupper(trim($address)), $m) !== 1) {
            return null;
        }

        return [CellAddress::index($m[1]), (int) $m[2]];
    }

    /**
     * A row or column number from an attribute: digits only, after trimming.
     * Sixteen digits or more is 10^15, past every limit and still exact in all
     * three ports; anything that is not digits counts as 0, as it uses no row.
     */
    private static function number(string $value): int
    {
        $value = trim($value);
        if (preg_match('/^[0-9]+$/', $value) !== 1) {
            return 0;
        }

        return strlen(ltrim($value, '0')) > 15 ? 1000000000000000 : (int) $value;
    }

    private static function check(string $limit, int $max, int $actual): void
    {
        if ($actual > $max) {
            throw new ReadLimitExceeded($limit, $max, $actual);
        }
    }
}
