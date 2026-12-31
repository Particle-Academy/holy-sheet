<?php

declare(strict_types=1);

namespace HolySheet\Reader;

use HolySheet\Exceptions\ReadLimitExceeded;

/**
 * Counts the XML elements of a part that are neither cells, nor strings, nor
 * styles, while the part streams (`maxStructureElements`).
 *
 * Those three have limits of their own, which count a cell, a string or a style
 * once however many elements it takes. So what belongs to one is known by its
 * place, and everything else counts: an element nobody knows, a second `<v>` in
 * one cell, a row without a cell, and whatever is inside any of them. PLACES says
 * what is known: for each place the elements that may be in it, and the place each
 * is. An element that is known counts once in its parent, unless its place is in
 * MANY; the ones in FRAME only hold what is known, and count like the rest.
 *
 * It holds one entry for each level of nesting, and refuses at the element that
 * passes the limit. The ports in Node and Python carry the same tables.
 *
 * @internal
 */
final class StructureCount
{
    /** Place => local name => place. `*` is any other name. */
    private const PLACES = [
        // A worksheet part.
        'sheet' => ['sheetData' => 'sheetData'],
        'sheetData' => ['row' => 'row'],
        'row' => ['c' => 'cell'],
        'cell' => ['v' => 'leaf', 'f' => 'leaf', 'is' => 'string'],
        // The shared strings, and a string inside a cell.
        'strings' => ['si' => 'item'],
        'item' => self::STRING,
        'string' => self::STRING,
        'run' => ['rPr' => 'font', 't' => 'leaf'],
        'phonetic' => ['t' => 'leaf'],
        // xl/styles.xml, whose lists `maxStyles` counts.
        'styles' => [
            'cellXfs' => 'xfs', 'cellStyleXfs' => 'xfs', 'cellStyles' => 'plain', 'numFmts' => 'plain',
            'fonts' => 'fonts', 'fills' => 'fills', 'borders' => 'borders', 'dxfs' => 'dxfs',
        ],
        'xfs' => ['*' => 'xf'],
        'plain' => ['*' => 'bare'],
        'fonts' => ['*' => 'fontEntry'],
        'fills' => ['*' => 'fillEntry'],
        'borders' => ['*' => 'borderEntry'],
        'dxfs' => ['*' => 'dxf'],
        'xf' => ['alignment' => 'leaf', 'protection' => 'leaf'],
        'fontEntry' => self::FONT,
        'font' => self::FONT,
        'fillEntry' => self::FILL,
        'fill' => self::FILL,
        'pattern' => ['fgColor' => 'leaf', 'bgColor' => 'leaf'],
        'borderEntry' => self::BORDER,
        'border' => self::BORDER,
        'side' => ['color' => 'leaf'],
        'dxf' => ['font' => 'font', 'numFmt' => 'leaf', 'fill' => 'fill', 'alignment' => 'leaf', 'border' => 'border', 'protection' => 'leaf'],
        // content.xml and styles.xml of an .ods.
        'ods' => ['styles' => 'odsStyles', 'automatic-styles' => 'odsStyles', 'body' => 'body'],
        'odsStyles' => ['*' => 'odsStyle'],
        'odsStyle' => [
            'table-cell-properties' => 'leaf', 'text-properties' => 'leaf', 'paragraph-properties' => 'leaf',
            'table-properties' => 'leaf', 'table-column-properties' => 'leaf', 'table-row-properties' => 'leaf',
            'number' => 'leaf', 'scientific-number' => 'leaf', 'fraction' => 'leaf', 'currency-symbol' => 'leaf',
            'text' => 'leaf', 'text-content' => 'leaf', 'boolean' => 'leaf', 'era' => 'leaf', 'year' => 'leaf',
            'month' => 'leaf', 'day' => 'leaf', 'day-of-week' => 'leaf', 'hours' => 'leaf', 'minutes' => 'leaf',
            'seconds' => 'leaf', 'am-pm' => 'leaf',
        ],
        'body' => ['spreadsheet' => 'spreadsheet'],
        'spreadsheet' => ['table' => 'table'],
        'table' => self::ROWS,
        'rows' => self::ROWS,
        'odsRow' => ['table-cell' => 'odsCell', 'covered-table-cell' => 'odsCell'],
        'odsCell' => ['p' => 'text', 'h' => 'text'],
        'text' => ['span' => 'text', 'a' => 'text', 's' => 'text', 'tab' => 'text', 'line-break' => 'text'],
    ];

    private const STRING = ['t' => 'leaf', 'r' => 'run', 'rPh' => 'phonetic', 'phoneticPr' => 'leaf'];

    private const FONT = [
        'b' => 'leaf', 'i' => 'leaf', 'strike' => 'leaf', 'condense' => 'leaf', 'extend' => 'leaf', 'outline' => 'leaf',
        'shadow' => 'leaf', 'u' => 'leaf', 'vertAlign' => 'leaf', 'sz' => 'leaf', 'color' => 'leaf', 'name' => 'leaf',
        'rFont' => 'leaf', 'family' => 'leaf', 'charset' => 'leaf', 'scheme' => 'leaf',
    ];

    private const FILL = ['patternFill' => 'pattern', 'gradientFill' => 'leaf'];

    private const BORDER = [
        'left' => 'side', 'right' => 'side', 'top' => 'side', 'bottom' => 'side', 'diagonal' => 'side',
        'start' => 'side', 'end' => 'side', 'vertical' => 'side', 'horizontal' => 'side',
    ];

    private const ROWS = ['table-row' => 'odsRow', 'table-rows' => 'rows', 'table-header-rows' => 'rows', 'table-row-group' => 'rows'];

    /** Places there may be any number of in one parent. */
    private const MANY = [
        'row' => true, 'cell' => true, 'item' => true, 'run' => true, 'phonetic' => true,
        'xfs' => true, 'plain' => true, 'fonts' => true, 'fills' => true, 'borders' => true, 'dxfs' => true,
        'xf' => true, 'bare' => true, 'fontEntry' => true, 'fillEntry' => true, 'borderEntry' => true, 'dxf' => true,
        'odsStyles' => true, 'odsStyle' => true, 'table' => true, 'rows' => true, 'odsRow' => true, 'odsCell' => true, 'text' => true,
    ];

    /** Places that count although what is in them is known. */
    private const FRAME = [
        'sheetData' => true, 'xfs' => true, 'plain' => true, 'fonts' => true, 'fills' => true, 'borders' => true, 'dxfs' => true,
        'odsStyles' => true, 'body' => true, 'spreadsheet' => true, 'table' => true, 'rows' => true,
    ];

    /** @var list<string|null> the place of the element at each depth, null where it is not known */
    private array $at = [];

    /** @var array<int,array<string,true>> the names met once already in the element at each depth */
    private array $met = [];

    /** The depth of a row no cell was met in yet, or -1. */
    private int $emptyRow = -1;

    /**
     * @param  string  $root  the place of the part's root: `sheet`, `strings`, `styles` or `ods`
     * @param  int  $count  the elements of the parts before it
     */
    public function __construct(private readonly string $root, private int $count, private readonly int $max) {}

    /** One element, in document order, its root at depth 0. */
    public function element(int $depth, string $name): void
    {
        if ($depth <= $this->emptyRow) {
            $this->emptyRow = -1;
            $this->add();
        }
        if ($depth === 0) {
            $place = $this->root;
        } else {
            $parent = $this->at[$depth - 1];
            $place = $parent === null ? null : (self::PLACES[$parent][$name] ?? self::PLACES[$parent]['*'] ?? null);
        }
        if ($place !== null && ! isset(self::MANY[$place]) && $depth > 0) {
            if (isset($this->met[$depth - 1][$name])) {
                $place = null;
            } else {
                $this->met[$depth - 1][$name] = true;
            }
        }
        $this->at[$depth] = $place;
        if ($place === null) {
            $this->add();

            return;
        }
        if ($place === 'leaf') {
            return;
        }
        $this->met[$depth] = [];
        if ($place === 'cell' || $place === 'odsCell') {
            $this->emptyRow = -1;
        } elseif ($place === 'row' || $place === 'odsRow') {
            $this->emptyRow = $depth;
        } elseif ($depth === 0 || isset(self::FRAME[$place])) {
            $this->add();
        }
    }

    /**
     * Another cell of the row the last one was in, at the same depth, with the `<v>`
     * and `<f>` it holds up to here (`$met`): what element() was not told, said when it
     * has to know.
     *
     * @param  array<string,true>  $met
     */
    public function cell(int $depth, array $met): void
    {
        $this->met[$depth] = $met;
        // What comes next is another child of the cell, or inside the last of these.
        $this->at[$depth + 1] = 'leaf';
    }

    /** The count with this part's, once it has all been met. */
    public function total(): int
    {
        if ($this->emptyRow >= 0) {
            $this->emptyRow = -1;
            $this->add();
        }

        return $this->count;
    }

    private function add(): void
    {
        if (++$this->count > $this->max) {
            throw new ReadLimitExceeded('maxStructureElements', $this->max, $this->count);
        }
    }
}
