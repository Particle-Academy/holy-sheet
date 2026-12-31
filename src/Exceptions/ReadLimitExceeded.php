<?php

declare(strict_types=1);

namespace HolySheet\Exceptions;

/**
 * A read stopped because the spreadsheet is bigger than a read limit allows.
 *
 * `reason` is always `read_limit`; `limit` names which one (a key of
 * `Reader\ReadLimits::DEFAULTS`), `max` is its value and `actual` what the file
 * holds. The message says the same in plain words, for
 * showing to a person: "Spreadsheet refused: a sheet has 1,200,000 rows, over
 * the limit of 1,048,576 rows (maxRows) by 151,424."
 *
 * It extends `ArchiveRefused`, so a caller that already catches the archive
 * guard's refusals catches this one too. Like the archive guard it echoes no
 * sheet name and no content. The JS and Python ports build the same message.
 */
final class ReadLimitExceeded extends ArchiveRefused
{
    private const WHAT = [
        'maxRows' => ['a sheet has', 'row', 'rows', ''],
        'maxColumns' => ['a sheet has', 'column', 'columns', ''],
        'maxCells' => ['the workbook has at least', 'cell', 'cells', 'at least '],
        'maxSharedStrings' => ['the workbook has', 'shared string', 'shared strings', ''],
        'maxDataValidations' => ['the workbook has at least', 'data validation', 'data validations', 'at least '],
        'maxRepeatedCells' => ['the workbook repeats at least', 'cell', 'cells', 'at least '],
        'maxRepeatedTextBytes' => ['the workbook repeats at least', 'byte of text', 'bytes of text', 'at least '],
        'maxMergedRegions' => ['the workbook has at least', 'merged region', 'merged regions', 'at least '],
        'maxColumnDefinitions' => ['a sheet has', 'column definition', 'column definitions', ''],
        'maxSheets' => ['the workbook has', 'sheet', 'sheets', ''],
        'maxStyles' => ['the workbook has at least', 'style', 'styles', 'at least '],
        'maxStructureElements' => ['besides cells, strings and styles, the workbook has at least', 'XML element', 'XML elements', 'at least '],
        'maxOdsElements' => ['the ODS workbook has at least', 'XML element', 'XML elements', 'at least '],
        'maxOdsAttributes' => ['the ODS workbook has at least', 'XML attribute', 'XML attributes', 'at least '],
        'maxElements' => ['one part has at least', 'XML element', 'XML elements', 'at least '],
        'maxAttributes' => ['one XML element has', 'attribute', 'attributes', ''],
        'maxNamespaceLookups' => ['the workbook takes at least', 'namespace lookup', 'namespace lookups', 'at least '],
    ];

    public function __construct(
        string $limit,
        int $max,
        int $actual,
        ?string $subject = null,
    ) {
        parent::__construct('read_limit', $limit, $max, $actual);
        [$what, $one, $many, $by] = self::WHAT[$limit];
        if ($subject !== null) {
            [$what, $by] = [$subject, ''];
        }
        $unit = static fn (int $n): string => $n === 1 ? $one : $many;
        $this->message = 'Spreadsheet refused: '.$what.' '.number_format($actual).' '.$unit($actual)
            .', over the limit of '.number_format($max).' '.$unit($max).' ('.$limit.') by '.$by.number_format($actual - $max).'.';
    }
}
