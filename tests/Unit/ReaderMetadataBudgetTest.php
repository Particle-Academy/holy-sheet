<?php

declare(strict_types=1);

use HolySheet\Agent;
use HolySheet\Exceptions\ReadLimitExceeded;
use HolySheet\Reader\ReadLimits;

function readerMetadataFixture(): array
{
    return json_decode(file_get_contents(__DIR__.'/../fixtures/hidden-content.json'), true, flags: JSON_THROW_ON_ERROR);
}

function readerMetadataRefusal(string $bytes, int $maximum, string $limit = 'maxRepeatedCells'): void
{
    try {
        Agent::read($bytes, ['limits' => [$limit => $maximum]]);
        test()->fail('The configured workbook budget must refuse this read.');
    } catch (ReadLimitExceeded $error) {
        expect($error->limit)->toBe($limit)->and($error->max)->toBe($maximum);
    }
}

it('uses the workbook metadata budget in both readers', function (string $format) {
    $fixture = readerMetadataFixture();
    $bytes = $format === 'xlsx' ? base64_decode($fixture['valid'][0]['xlsx']) : file_get_contents(__DIR__.'/../fixtures/repeated-metadata.ods');
    readerMetadataRefusal($bytes, 1, $format === 'xlsx' ? 'maxCells' : 'maxRepeatedCells');
})->with(['xlsx', 'ods']);

it('keeps the ordinary ODS fixture readable at its exact metadata budget', function () {
    $bytes = base64_decode(readerMetadataFixture()['ods']['bytes']);
    expect(Agent::read($bytes, ['limits' => ['maxRepeatedCells' => 1]]))->toEqual(Agent::read($bytes));
});

it('shares the budget across worksheets without changing sheet selection', function () {
    $sheets = [];
    foreach (['One', 'Two', 'Three'] as $name) $sheets[] = ['name' => $name, 'cells' => ['B1' => 1], 'hiddenColumns' => [0]];
    $bytes = Agent::toBytes(['sheets' => $sheets]);
    readerMetadataRefusal($bytes, 3, 'maxCells');
    expect(Agent::read($bytes, ['sheet' => 'Two', 'limits' => ['maxRepeatedCells' => 1]])['sheets'][0]['hiddenColumns'])->toBe([0]);
});

it('counts a worksheet again when another sheet uses its part', function () {
    $sheets = [];
    foreach (['One', 'Two', 'Three'] as $name) $sheets[] = ['name' => $name, 'cells' => ['B1' => 1], 'hiddenColumns' => [0]];
    $file = tempnam(sys_get_temp_dir(), 'metadata-budget-');
    try {
        file_put_contents($file, Agent::toBytes(['sheets' => $sheets]));
        $zip = new ZipArchive();
        $zip->open($file);
        $name = 'xl/_rels/workbook.xml.rels';
        $xml = $zip->getFromName($name);
        $zip->addFromString($name, str_replace(['worksheets/sheet2.xml', 'worksheets/sheet3.xml'], 'worksheets/sheet1.xml', $xml));
        $zip->close();
        readerMetadataRefusal(file_get_contents($file), 5, 'maxCells');
    } finally {
        unlink($file);
    }
});

it('includes materialized column widths in the workbook budget', function () {
    $bytes = Agent::toBytes(['sheets' => [['name' => 'One', 'cells' => ['C1' => 1], 'columnWidths' => [100, 110, 120]]]]);
    readerMetadataRefusal($bytes, 3, 'maxCells');
    expect(Agent::read($bytes, ['limits' => ['maxCells' => 4, 'maxRepeatedCells' => 1]])['sheets'][0]['columnWidths'])->toEqual([100, 110, 120]);
});

it('does not charge stored row metadata as repeated cells', function () {
    $file = tempnam(sys_get_temp_dir(), 'filtered-rows-');
    try {
        file_put_contents($file, Agent::toBytes(['sheets' => [['name' => 'One', 'cells' => ['A1' => 'Value', 'A2' => 1, 'A3' => 2, 'A4' => 3], 'hiddenRows' => [2, 3, 4]]]]));
        $zip = new ZipArchive(); $zip->open($file); $part = 'xl/worksheets/sheet1.xml';
        $zip->addFromString($part, str_replace('</worksheet>', '<autoFilter ref="A1:A4"/></worksheet>', $zip->getFromName($part))); $zip->close();
        expect(Agent::read(file_get_contents($file), ['limits' => ['maxRepeatedCells' => 1]])['sheets'][0]['hiddenRows'])->toBe([2, 3, 4]);
    } finally { unlink($file); }
});

it('charges overlapping ranges once and shares later charges', function () {
    $limits = ReadLimits::from(['maxCells' => 4]);
    $limits->expandedIndexes([[1, 3], [2, 4], [8, 7]]);
    expect(fn () => $limits->expandedIndexes([[1, 1]]))->toThrow(ReadLimitExceeded::class);
});

it('charges only additional ODS index copies and retains their workbook total', function () {
    $limits = ReadLimits::from(['maxRepeatedCells' => 1]);
    $limits->repeatedIndexes([[2, 2], [3, 4]]);
    expect(fn () => $limits->repeatedIndexes([[1, 2]]))->toThrow(ReadLimitExceeded::class);
});

it('keeps independently stored widths out of the repeat budget', function () {
    $sheets = [];
    for ($i = 0; $i < 20; $i++) $sheets[] = ['name' => 'Sheet'.$i, 'cells' => ['A1' => 1], 'columnWidths' => [100, 110, 120]];
    expect(Agent::read(Agent::toBytes(['sheets' => $sheets]), ['limits' => ['maxCells' => 80, 'maxRepeatedCells' => 1]])['sheets'])->toHaveCount(20);
});

it('keeps stored ODS rows and columns out of the repeat budget', function () {
    $bytes = file_get_contents(__DIR__.'/../fixtures/stored-metadata.ods');
    $sheet = Agent::read($bytes, ['limits' => ['maxRepeatedCells' => 1]])['sheets'][0];
    expect($sheet['hiddenRows'])->toBe([1, 2, 3])->and($sheet['hiddenColumns'])->toBe([0, 1, 2]);
});

it('charges copied row metadata even without cells', function (string $field) {
    $sheets = [];
    foreach (['One', 'Two', 'Three'] as $name) $sheets[] = ['name' => $name, 'cells' => [], 'mergedRegions' => [['start' => 'A1', 'end' => 'A3']], $field => $field === 'hiddenRows' ? [1, 2, 3] : [1 => 32, 2 => 32, 3 => 32]];
    expect(Agent::read(Agent::toBytes(['sheets' => $sheets]), ['limits' => ['maxRepeatedCells' => 1]])['sheets'])->toHaveCount(3);
    foreach ([2, 3] as $count) {
        $file = tempnam(sys_get_temp_dir(), 'metadata-copy-');
        try {
            file_put_contents($file, Agent::toBytes(['sheets' => array_slice($sheets, 0, $count)]));
            $zip = new ZipArchive(); $zip->open($file); $part = 'xl/_rels/workbook.xml.rels';
            $zip->addFromString($part, str_replace(['worksheets/sheet2.xml', 'worksheets/sheet3.xml'], 'worksheets/sheet1.xml', $zip->getFromName($part))); $zip->close();
            $bytes = file_get_contents($file);
            if ($count === 2) {
                $read = Agent::read($bytes, ['limits' => ['maxRepeatedCells' => 3]])['sheets'];
                expect($read)->toHaveCount(2);
                foreach ($read as $sheet) expect($sheet[$field])->toEqual($sheets[0][$field]);
            } else readerMetadataRefusal($bytes, 3);
        } finally { unlink($file); }
    }
})->with(['hiddenRows', 'rowHeights']);
