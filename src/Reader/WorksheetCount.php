<?php

declare(strict_types=1);

namespace HolySheet\Reader;

use HolySheet\Exceptions\ReadLimitExceeded;
use HolySheet\Workbook\CellAddress;
use XMLReader;

/**
 * What one worksheet part holds, counted while it streams: see
 * {@see ReadLimits::worksheetPart()}. A class rather than a closure because it is
 * called for every cell of a sheet, and a closure over a dozen variables took a
 * third longer.
 *
 * @internal
 */
final class WorksheetCount
{
    /** What most cells hold, which is stepped over without a call (PartXml::stream). */
    public const PLAIN = ['v' => true, 'f' => true];

    public int $rows = 0;

    public int $columns = 0;

    public int $cells = 0;

    public int $definitions = 0;

    public int $merges = 0;

    /** @var array<string,true> the depth-1 elements met already: only the first of each is read */
    private array $seen = [];

    /** 'cols' | 'sheetData' | 'mergeCells' | null: the depth-1 element we are inside */
    private ?string $in = null;

    private bool $inRow = false;

    /** In a cell, or just after one in the same row: `$structure` knows the place. */
    private bool $inCell = false;

    /** Whether `$structure` knows what this cell holds so far. */
    private bool $told = false;

    /** @var array<string,int> column letters => index, bounded so a hostile part cannot grow it */
    private array $letterCache = [];

    /** @param  int  $before  the cells of the sheets before it */
    public function __construct(public readonly StructureCount $structure, private readonly int $before, private readonly int $maxCells) {}

    /**
     * One element, in document order. True for a cell, whose PLAIN children need no call.
     *
     * @param  XMLReader|array<string,string>  $attrs
     * @param  array<string,true>  $met  those of the cell it is in, when it is the first thing else there
     */
    public function element(int $depth, string $prefix, string $name, XMLReader|array $attrs, array $met = []): bool
    {
        if ($depth === 3 && $this->inCell && $name === 'c' && $prefix === '') {
            // Most of a sheet is cells after a cell.
            $this->told = false;
            $this->cell($attrs);

            return true;
        }
        $mine = $prefix === '';
        if ($depth > 3) {
            if ($this->inCell && ! $this->told) {
                $this->structure->cell(3, $met);
                $this->told = true;
            }
            $this->structure->element($depth, $mine ? $name : ':'.$name);

            return false;
        }
        $this->structure->element($depth, $mine ? $name : ':'.$name);
        $this->told = $this->inCell = false;
        if ($depth === 1) {
            $this->in = null;
            if ($mine && ($name === 'cols' || $name === 'sheetData' || $name === 'mergeCells') && ! isset($this->seen[$name])) {
                $this->in = $name;
                $this->seen[$name] = true;
            }
        } elseif ($depth === 2) {
            $this->inRow = false;
            if ($this->in === 'cols' && $mine && $name === 'col') {
                $this->definitions++;
                $this->columns = max($this->columns, ReadLimits::number(self::attribute($attrs, 'max')));
            } elseif ($this->in === 'sheetData' && $mine && $name === 'row') {
                $this->rows = max($this->rows, ReadLimits::number(self::attribute($attrs, 'r')));
                $this->inRow = true;
            } elseif ($this->in === 'mergeCells' && $mine && $name === 'mergeCell') {
                $this->merges++;
            }
        } elseif ($depth === 3 && $this->inRow && $mine && $name === 'c') {
            $this->inCell = true;
            $this->cell($attrs);

            return true;
        }

        return false;
    }

    /** @param  XMLReader|array<string,string>  $attrs */
    private function cell(XMLReader|array $attrs): void
    {
        // Refused the moment the workbook passes maxCells, rather than after
        // streaming the rest: the message already says "at least".
        if (++$this->cells + $this->before > $this->maxCells) {
            throw new ReadLimitExceeded('maxCells', $this->maxCells, $this->cells + $this->before);
        }
        $r = self::attribute($attrs, 'r');
        // The canonical form every writer emits; the same answer address() gives,
        // without a pattern for each cell.
        $letters = rtrim($r, '0123456789');
        $digits = strlen($r) - strlen($letters);
        $column = $this->letterCache[$letters] ?? null;
        if ($column === null && preg_match('/^[A-Z]{1,7}$/D', $letters) === 1) {
            $column = CellAddress::index($letters);
            if (count($this->letterCache) < 20000) {
                $this->letterCache[$letters] = $column;
            }
        }
        if ($column !== null && $digits >= 1 && $digits <= 15) {
            $row = (int) substr($r, -$digits);
        } else {
            $at = ReadLimits::address($r);
            if ($at === null) {
                return;
            }
            [$column, $row] = $at;
        }
        if ($column >= $this->columns) {
            $this->columns = $column + 1;
        }
        if ($row > $this->rows) {
            $this->rows = $row;
        }
    }

    /** @param  XMLReader|array<string,string>  $attrs */
    private static function attribute(XMLReader|array $attrs, string $name): string
    {
        return is_array($attrs) ? ($attrs[$name] ?? '') : (string) $attrs->getAttribute($name);
    }
}
