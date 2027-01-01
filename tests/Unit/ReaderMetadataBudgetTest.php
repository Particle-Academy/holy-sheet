<?php

declare(strict_types=1);

use HolySheet\Agent;
use HolySheet\Exceptions\ReadLimitExceeded;
use HolySheet\Reader\ReadLimits;

function readerMetadataFixture(): array
{
    return json_decode(file_get_contents(__DIR__.'/../fixtures/hidden-content.json'), true, flags: JSON_THROW_ON_ERROR);
}

function readerMetadataRefusal(string $bytes, int $maximum): void
{
    try {
        Agent::read($bytes, ['limits' => ['maxRepeatedCells' => $maximum]]);
        test()->fail('The configured workbook budget must refuse this read.');
    } catch (ReadLimitExceeded $error) {
        expect($error->limit)->toBe('maxRepeatedCells')->and($error->max)->toBe($maximum);
    }
}

it('uses the workbook metadata budget in both readers', function (string $format) {
    $fixture = readerMetadataFixture();
    readerMetadataRefusal(base64_decode($format === 'xlsx' ? $fixture['valid'][0]['xlsx'] : $fixture['ods']['bytes']), 1);
})->with(['xlsx', 'ods']);

it('keeps the ordinary ODS fixture readable at its exact metadata budget', function () {
    $bytes = base64_decode(readerMetadataFixture()['ods']['bytes']);
    expect(Agent::read($bytes, ['limits' => ['maxRepeatedCells' => 4]]))->toEqual(Agent::read($bytes));
});

it('shares the budget across worksheets without changing sheet selection', function () {
    $sheets = [];
    foreach (['One', 'Two', 'Three'] as $name) $sheets[] = ['name' => $name, 'cells' => ['B1' => 1], 'hiddenColumns' => [0]];
    $bytes = Agent::toBytes(['sheets' => $sheets]);
    readerMetadataRefusal($bytes, 2);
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
        readerMetadataRefusal(file_get_contents($file), 4);
    } finally {
        unlink($file);
    }
});

it('includes materialized column widths in the workbook budget', function () {
    $bytes = Agent::toBytes(['sheets' => [['name' => 'One', 'cells' => ['C1' => 1], 'columnWidths' => [100, 110, 120]]]]);
    readerMetadataRefusal($bytes, 2);
    expect(Agent::read($bytes, ['limits' => ['maxRepeatedCells' => 3]])['sheets'][0]['columnWidths'])->toEqual([100, 110, 120]);
});

it('counts row metadata before adding each new index', function () {
    $bytes = Agent::toBytes(['sheets' => [['name' => 'One', 'cells' => ['A3' => 1], 'hiddenRows' => [1, 2, 3]]]]);
    readerMetadataRefusal($bytes, 2);
    expect(Agent::read($bytes, ['limits' => ['maxRepeatedCells' => 3]])['sheets'][0]['hiddenRows'])->toBe([1, 2, 3]);
});

it('charges overlapping ranges once and shares later charges', function () {
    $limits = ReadLimits::from(['maxRepeatedCells' => 4]);
    $limits->expandedIndexes([[1, 3], [2, 4], [8, 7]]);
    expect(fn () => $limits->expandedIndexes([[1, 1]]))->toThrow(ReadLimitExceeded::class);
});
