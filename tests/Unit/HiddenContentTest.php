<?php

declare(strict_types=1);

use HolySheet\Agent;
use HolySheet\Schema\Normalizer;

function hiddenContentCases(): array
{
    return json_decode(file_get_contents(__DIR__.'/../fixtures/hidden-content.json'), true, flags: JSON_THROW_ON_ERROR);
}

function hiddenContentView(array $schema): array
{
    return ['activeSheet' => $schema['activeSheet'] ?? null, 'sheets' => array_map(static fn (array $s): array => [
        'name' => $s['name'], 'state' => $s['state'] ?? 'visible', 'hiddenRows' => $s['hiddenRows'] ?? [],
        'hiddenColumns' => $s['hiddenColumns'] ?? [], 'columnWidths' => $s['columnWidths'] ?? [],
        'cellAddresses' => array_keys($s['cells'] ?? []),
    ], $schema['sheets'])];
}

it('keeps visibility when the reader attaches a chart', function () {
    $schema = hiddenContentCases()['valid'][0]['schema'];
    $schema['sheets'][0] = array_replace($schema['sheets'][0], ['cells' => ['A1' => 3], 'hiddenRows' => [1], 'hiddenColumns' => [0], 'charts' => [
        ['type' => 'column', 'categories' => 'A1:A1', 'series' => [['values' => 'A1:A1']], 'position' => ['from' => 'C1', 'to' => 'F4']],
    ]]);
    $sheet = Agent::read(Agent::toBytes($schema))['sheets'][0];
    expect([$sheet['state'], $sheet['hiddenRows'], $sheet['hiddenColumns'], count($sheet['charts'])])->toBe(['hidden', [1], [0], 1]);
});

it('reads visibility from the reference workbook and keeps it after writing', function (array $case) {
    $read = Agent::read(base64_decode($case['xlsx'], true));
    expect(hiddenContentView($read))->toEqual($case['expected'])
        ->and(hiddenContentView(Agent::read(Agent::toBytes($read))))->toEqual($case['afterWrite'])
        ->and(Agent::equivalent($case['schema'], $read))->toBeTrue()
        ->and(Agent::diff($case['schema'], $read))->toBe([]);
})->with(fn () => array_map(fn ($c) => [$c], hiddenContentCases()['valid']));

it('writes visibility attributes and active tabs exactly like the reference', function (array $case) {
    $file = tempnam(sys_get_temp_dir(), 'hidden-content-');
    try {
        file_put_contents($file, Agent::toBytes($case['schema']));
        $zip = new ZipArchive();
        $zip->open($file);
        foreach ($case['parts'] as $name => $expected) {
            expect($zip->getFromName($name))->toBe($expected);
        }
        $zip->close();
    } finally {
        unlink($file);
    }
})->with(fn () => array_map(fn ($c) => [$c], hiddenContentCases()['valid']));

it('reports invalid visibility without repairing it into visible content', function (array $case) {
    expect(Agent::validate($case['schema']))->toBe($case['errors'])
        ->and(Agent::validateAndRepair($case['schema']))->toBe($case['repaired']);
})->with(fn () => array_map(fn ($c) => [$c], hiddenContentCases()['invalid']));

it('normalizes visibility indexes with the reference caps and index bases', function (array $case) {
    $sheet = (new Normalizer())->normalize(['sheets' => [$case['sheet']]])->sheets[0];
    expect(['state' => $sheet->state, 'hiddenRows' => $sheet->hiddenRows, 'hiddenColumns' => $sheet->hiddenColumns])->toBe($case['expected']);
})->with(fn () => array_map(fn ($c) => [$c], hiddenContentCases()['normalize']));

it('keeps hidden ODS tables and bounded collapse and filter ranges', function () {
    $case = hiddenContentCases()['ods'];
    $read = Agent::read(base64_decode($case['bytes'], true));
    expect(hiddenContentView($read))->toEqual($case['expected'])
        ->and(hiddenContentView(Agent::read(Agent::toBytes($read))))->toEqual($case['afterWrite']);
});

it('keeps rows output raw while describe carries its visibility metadata', function (array $case) {
    $read = Agent::read(base64_decode($case['xlsx'], true));
    expect(array_map(static fn (array $s): array => Agent::rows($s), $read['sheets']))->toBe($case['rows']);
})->with(fn () => array_map(fn ($c) => [$c], hiddenContentCases()['valid']));

it('selects the first visible sheet on read without changing an all-hidden answer', function (array $case) {
    $read = Agent::read(base64_decode($case['bytes'], true));
    expect($read['activeSheet'])->toBe($case['active']);
    if ($case['writable']) {
        expect(Agent::validate($read))->toBe([])
            ->and(Agent::read(Agent::toBytes($read))['activeSheet'])->toBe($case['active']);
    } else {
        expect(fn () => Agent::toBytes($read))->toThrow(\HolySheet\Exceptions\SchemaException::class);
    }
})->with(fn () => array_map(fn ($c) => [$c], hiddenContentCases()['activeRead']));
