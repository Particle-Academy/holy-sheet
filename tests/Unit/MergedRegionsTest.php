<?php

declare(strict_types=1);

use HolySheet\Agent;
use HolySheet\Exceptions\SchemaException;
use HolySheet\Toolkit\ArraySchemaStore;
use HolySheet\Toolkit\Toolkit;

function mergedRegionCases(): array
{
    $file = __DIR__.'/../fixtures/merged-regions/cases.json';
    $cases = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR)['cases'];
    if (count($cases) !== 40) {
        throw new RuntimeException('The shared merged-region inventory changed.');
    }

    return array_column($cases, null, 'what');
}

it('reports each malformed merged region and leaves repair to the caller', function (array $case) {
    expect(Agent::validate($case['schema']))->toBe($case['errors']);
    $repaired = Agent::validateAndRepair($case['schema']);
    expect($repaired['schema'])->toBe($case['schema'])
        ->and($repaired['repairs'])->toBe([])
        ->and($repaired['errors'])->toBe($case['errors']);
})->with(fn () => array_map(fn ($case) => [$case], mergedRegionCases()));

it('refuses invalid merges before changing an existing file or toolkit store', function (array $case) {
    $path = tempnam(sys_get_temp_dir(), 'merge-');
    file_put_contents($path, 'keep existing file');
    try {
        foreach ([fn () => Agent::toBytes($case['schema']), fn () => Agent::write($case['schema'], $path)] as $write) {
            $caught = null;
            try {
                $write();
            } catch (SchemaException $e) {
                $caught = $e;
            }
            expect($caught)->toBeInstanceOf(SchemaException::class);
            expect($caught->getErrors())->toBe($case['errors']);
        }
        expect(file_get_contents($path))->toBe('keep existing file');
        $stored = ['sheets' => [['name' => 'Stored', 'cells' => ['A1' => 'keep']]]];
        $store = new ArraySchemaStore($stored);
        $tools = Toolkit::for($store)->byName();
        $built = $tools['build_schema']->call(['schema' => $case['schema']]);
        expect($built['errors'])->toBe($case['errors'])
            ->and($built['schema'])->toBe($case['schema'])
            ->and($built['repairs'])->toBe([]);
        $written = $tools['write_xlsx']->call(['schema' => $case['schema']]);
        expect($written['ok'])->toBeFalse()
            ->and($written['stage'])->toBe('validate')
            ->and($written['errors'])->toBe($case['errors'])
            ->and($store->getSchema())->toBe($stored);
    } finally {
        unlink($path);
    }
})->with(fn () => array_map(fn ($case) => [$case], array_filter(mergedRegionCases(), fn ($case) => $case['errors'] !== [])));

it('reads merged-region objects that validate and survive another write', function (array $case) {
    $read = Agent::read(Agent::toBytes($case['schema']));
    $expected = $case['schema']['sheets'][1]['mergedRegions'] ?? [];
    expect(Agent::validate($read))->toBe([])
        ->and($read['sheets'][1]['mergedRegions'] ?? [])->toBe($expected);
    $again = Agent::read(Agent::toBytes($read));
    expect(Agent::validate($again))->toBe([])
        ->and($again['sheets'][1]['mergedRegions'] ?? [])->toBe($expected);
})->with(fn () => array_map(fn ($case) => [$case], array_filter(mergedRegionCases(), fn ($case) => $case['errors'] === [])));

it('does not return malformed merge addresses from an external file', function () {
    $path = tempnam(sys_get_temp_dir(), 'merge-');
    try {
        Agent::write(['sheets' => [['name' => 'S', 'cells' => ['A1' => 'Heading']]]], $path);
        $zip = new ZipArchive();
        $zip->open($path);
        $xml = $zip->getFromName('xl/worksheets/sheet1.xml');
        $merges = '<mergeCells count="3"><mergeCell ref="A1:D1"/><mergeCell ref="zz:D2"/><mergeCell ref="A0:D3"/></mergeCells>';
        $zip->addFromString('xl/worksheets/sheet1.xml', str_replace('</worksheet>', $merges.'</worksheet>', $xml));
        $zip->close();
        $read = Agent::read($path);
        expect($read['sheets'][0]['mergedRegions'])->toBe([['start' => 'A1', 'end' => 'D1']])
            ->and(Agent::validate($read))->toBe([]);
        expect(Agent::validate(Agent::read(Agent::toBytes($read))))->toBe([]);
    } finally {
        unlink($path);
    }
});
