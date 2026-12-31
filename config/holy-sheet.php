<?php

declare(strict_types=1);

/**
 * Holy Sheet configuration.
 *
 * Published to `config/holy-sheet.php` via:
 *   php artisan vendor:publish --tag=holy-sheet-config
 *
 * The keys below are placeholders for the writing-API options that land
 * in upcoming commits (default writer, agent locale, sandbox path,
 * etc). Safe to leave at defaults during the scaffold phase.
 */
return [
    /*
    |--------------------------------------------------------------------------
    | Default writer
    |--------------------------------------------------------------------------
    |
    | Format Holy Sheet will write to when no format is specified at the
    | call site. Supported values land alongside the writer
    | implementations: `xlsx`, `csv`, `tsv`, `ods`, ...
    |
    */
    'default_writer' => 'xlsx',

    /*
    |--------------------------------------------------------------------------
    | Output directory
    |--------------------------------------------------------------------------
    |
    | Default disk-relative path where generated spreadsheets are
    | written. `null` means the call site must supply a path. Apps
    | targeting agentic flows usually point this at storage/app/sheets.
    |
    */
    'output_path' => null,

    /*
    |--------------------------------------------------------------------------
    | Agent locale
    |--------------------------------------------------------------------------
    |
    | When the agentic helpers infer column types, dates, and number
    | formats, this locale controls the parsing + formatting defaults.
    |
    */
    'locale' => 'en_US',

    /*
    |--------------------------------------------------------------------------
    | Read limits
    |--------------------------------------------------------------------------
    |
    | How big a spreadsheet `HolySheet::read()` / `describe()` will open,
    | through the facade or the container. A call's own `limits` option
    | overrides these key by key. Each must be a positive integer; a bad one
    | refuses (ArchiveRefused, naming it) when HolySheet is first resolved.
    |
    | The values below are the package defaults. Raise them for big exports:
    | the README's "Large workbooks" section has the measured memory and time
    | per row, and what a 1,000,000-row read needs. Memory is the real cost,
    | so check `memory_limit` before raising maxPartBytes.
    |
    | Archive (the bytes): the file, its member count, one part's size, every
    | part together, and one part's size over its compressed size.
    | Read (what the bytes become): rows and columns per sheet, cells in the
    | workbook, entries in the shared-strings table, and what a small file can
    | repeat: cells, text, merged regions, column definitions, sheets, styles, XML
    | elements, attributes and namespaces. maxRows and maxColumns default to Excel's own
    | sheet limits. The README says what each one counts.
    |
    */
    'limits' => [
        'maxArchiveBytes' => 67108864,       // 64 MiB
        'maxEntries' => 16384,
        'maxPartBytes' => 67108864,          // 64 MiB
        'maxExpandedBytes' => 268435456,     // 256 MiB
        'maxCompressionRatio' => 1000,
        'maxRows' => 1048576,
        'maxColumns' => 16384,
        'maxSharedStrings' => 20000000,
        'maxDataValidations' => 100000,
        'maxRepeatedCells' => 250000,
        'maxMergedRegions' => 100000,
        'maxSheets' => 10000,
        'maxStyles' => 50000,
        'maxStructureElements' => 500000,
        'maxOdsElements' => 2500000,
        'maxOdsAttributes' => 4000000,
        'maxAttributes' => 256,

        // Not set here, so that each grows when you raise the limit it follows.
        // Set one to fix its value.
        // 'maxCells' => 5368709,               // or 1 for 50 bytes of maxExpandedBytes, to 20,000,000
        // 'maxRepeatedTextBytes' => 268435456, // or maxExpandedBytes
        // 'maxColumnDefinitions' => 16384,     // or maxColumns
        // 'maxElements' => 8388608,            // or 1 for 8 bytes of maxPartBytes
        // 'maxNamespaceLookups' => 268435456,  // or 4 for a byte of maxPartBytes, or maxExpandedBytes
    ],

    /*
    |--------------------------------------------------------------------------
    | fromQuery() row cap
    |--------------------------------------------------------------------------
    |
    | The most rows `HolySheet::fromQuery()` materialises when a call passes
    | no `limit`. A query builder with more rows refuses rather than cuts.
    |
    */
    'query_limit' => 5000,
];
