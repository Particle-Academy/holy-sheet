<?php

declare(strict_types=1);

use HolySheet\Reader\ReadLimits;
use HolySheet\Reader\WorkbookSchema;
use HolySheet\Reader\WorksheetParser;
use HolySheet\Exceptions\UnsupportedFormatException;
use HolySheet\Tests\Support\BoundedXml;
use HolySheet\Workbook\Cell;
use HolySheet\Workbook\CellFormat;
use HolySheet\Workbook\Sheet;
use HolySheet\Workbook\Workbook;

function boundedWorksheet(string $body, bool $large = false, string $root = 'worksheet', string $attributes = ''): string
{
    return '<'.$root.' xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '.$attributes.'>'.$body
        .($large ? str_repeat('<!--'.str_repeat(' ', 65529).'-->', 257) : '').'</'.$root.'>';
}

it('does not build a whole large worksheet or row tree', function () {
    $row = '';
    for ($i = 1; $i <= 5000; $i++) {
        $row .= '<c r="A'.$i.'"><v>1</v></c>';
    }
    BoundedXml::$largest = 0;
    BoundedXml::$watch = true;
    try {
        $sheet = WorksheetParser::parse(boundedWorksheet('<sheetData><row>'.$row.'</row></sheetData>', true), 'Data', []);
        expect(count($sheet->cells))->toBe(5000)
            ->and(BoundedXml::$largest)->toBeLessThan(70000);
    } finally {
        BoundedXml::$watch = false;
    }
});

it('reuses identical plain cell records without sharing writable state', function () {
    $cells = [];
    for ($i = 1; $i <= 10000; $i++) {
        $cells['A'.$i] = new Cell('A'.$i, 7);
    }
    $workbook = new Workbook([new Sheet('Data', $cells)]);
    $before = memory_get_usage();
    $schema = WorkbookSchema::fromWorkbook($workbook);
    $allocated = memory_get_usage() - $before;
    expect($allocated)->toBeLessThan(2000000);
    $schema['sheets'][0]['cells']['A1']['value'] = 9;
    expect($schema['sheets'][0]['cells']['A2'])->toBe(['value' => 7]);
});

it('keeps cell types and nonplain records separate', function () {
    $values = [1, '1', 1.0, true, false, 0, -0.0, '', null];
    $cells = [];
    foreach ($values as $i => $value) {
        $cells['A'.($i + 1)] = new Cell('A'.($i + 1), $value);
    }
    $cells['B1'] = new Cell('B1', null, formula: 'A1', cachedValue: 4);
    $cells['B2'] = new Cell('B2', 1, format: new CellFormat(bold: true));
    $schema = WorkbookSchema::fromWorkbook(new Workbook([new Sheet('Data', $cells)]));
    foreach (array_slice($values, 0, -1) as $i => $value) {
        expect(serialize($schema['sheets'][0]['cells']['A'.($i + 1)]['value']))->toBe(serialize($value));
    }
    expect($schema['sheets'][0]['cells'])->not->toHaveKey('A9')
        ->and($schema['sheets'][0]['cells']['B1'])->toBe(['value' => null, 'formula' => 'A1', 'computedValue' => 4])
        ->and($schema['sheets'][0]['cells']['B2'])->toBe(['value' => 1, 'format' => ['bold' => true]]);
});

it('keeps large and small worksheet results identical', function (string $root, string $attributes) {
    $body = '<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr><sheetViews><sheetView><pane xSplit="1" ySplit="2"/></sheetView></sheetViews>'
        .'<cols><col min="1" max="2" width="12" customWidth="1" hidden="1"/></cols>'
        .'<sheetData><row r="1" ht="24" customHeight="1" hidden="true"><c r="A1"><v>2</v></c><c r="B1" t="inlineStr"><is><r><t>Rich </t></r><r><t>text</t></r></is></c>'
        .'<c r="C1" t="s"><v>0</v></c><c r="D1"><f>A1+1</f><v>3</v></c><c r="A1"><v>8</v></c></row></sheetData>'
        .'<sheetData><row><c r="Z9"><v>99</v></c></row></sheetData><mergeCells><mergeCell ref="A2:B2"/></mergeCells>'
        .'<pageSetup orientation="landscape" fitToWidth="1" fitToHeight="0"/><headerFooter><oddFooter>&amp;R&amp;P</oddFooter></headerFooter>'
        .'<dataValidations><dataValidation type="list" sqref="A3"><formula1>"Yes,No"</formula1></dataValidation></dataValidations>';
    $read = static fn (bool $large): array => WorkbookSchema::fromWorkbook(new Workbook([WorksheetParser::parse(
        boundedWorksheet($body, $large, $root, $attributes), 'Data', [], sharedStrings: ['Shared'], limits: ReadLimits::from(),
    )]));
    expect($read(true))->toBe($read(false));
})->with([['worksheet', ''], ['p:worksheet', 'xmlns:p="http://schemas.openxmlformats.org/spreadsheetml/2006/main"']]);

it('keeps malformed large sheets empty before charging repeated text', function () {
    $body = '<sheetData><row><c r="A1" t="s"><v>0</v></c></row></sheetData><broken>';
    $sheet = WorksheetParser::parse(boundedWorksheet($body, true), 'Data', [], sharedStrings: ['Shared'], limits: ReadLimits::from(['maxRepeatedTextBytes' => 1]));
    expect($sheet->cells)->toBe([]);
});

it('keeps namespace scopes, unusual cell bodies and empty containers unchanged', function (string $body) {
    $read = static fn (bool $large): array => WorkbookSchema::fromWorkbook(new Workbook([WorksheetParser::parse(
        boundedWorksheet($body, $large), 'Data', [], limits: ReadLimits::from(),
    )]));
    expect($read(true))->toBe($read(false));
})->with([
    ['<sheetData xmlns=""><row r="1" ht="24" customHeight="1"><c r="A1"><v>2</v></c></row></sheetData>'],
    ['<sheetData xmlns:q="urn:fixture"><row r="1" ht="24" customHeight="1" q:extra="x"><c r="A1"><v>2</v></c></row></sheetData>'],
    ['<sheetData xmlns:p="urn:fixture"><p:row><c r="A1"><v>99</v></c></p:row><row><p:c r="B1"><v>99</v></p:c><c r="A1"><v>2</v></c></row></sheetData>'],
    ['<sheetData/><sheetData><row><c r="A1"><v>99</v></c></row></sheetData>'],
    ['<sheetData><row/><row><c r="A1"><v>2</v></c></row><row/></sheetData>'],
    ['<sheetData><row><c r="A1" t="inlineStr"><is><t>'.str_repeat('x', 100000).'</t></is></c></row></sheetData>'],
]);

it('keeps the large-sheet DOCTYPE refusal for encoded input', function () {
    $xml = '<?xml version="1.0" encoding="UTF-16"?><!DOCTYPE worksheet [<!ENTITY x "blocked">]>'
        .boundedWorksheet('<sheetData><row><c r="A1"><v>&x;</v></c></row></sheetData>', true);
    expect(fn () => WorksheetParser::parse(mb_convert_encoding($xml, 'UTF-16LE', 'UTF-8'), 'Data', []))
        ->toThrow(UnsupportedFormatException::class, 'carries a DOCTYPE');
});

it('keeps XML that the original parser accepts with a namespace warning', function () {
    $body = '<sheetData><row><c r="A1"><v>2</v></c></row></sheetData>';
    $read = static fn (bool $large): array => WorkbookSchema::fromWorkbook(new Workbook([WorksheetParser::parse(
        str_replace('http://schemas.openxmlformats.org/spreadsheetml/2006/main', 'relative', boundedWorksheet($body, $large)), 'Data', [],
    )]));
    expect($read(true))->toBe($read(false));
});

it('keeps the same large-sheet limit refusal as the small path', function () {
    $body = '<sheetData><row r="3"><c r="A3"><v>2</v></c></row></sheetData>';
    $messages = [];
    foreach ([false, true] as $large) {
        try {
            WorksheetParser::parse(boundedWorksheet($body, $large), 'Data', [], limits: ReadLimits::from(['maxRows' => 2]));
            test()->fail('The row limit was not enforced.');
        } catch (HolySheet\Exceptions\ReadLimitExceeded $error) {
            $messages[] = $error->getMessage();
        }
    }
    expect($messages)->toHaveCount(2)->and($messages[1])->toBe($messages[0]);
});
