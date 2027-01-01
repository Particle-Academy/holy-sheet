<?php

declare(strict_types=1);

use HolySheet\Agent;
use HolySheet\Ops\SheetDiff;
use HolySheet\Workbook\CellAddress;

function structuralParityCases(): array
{
    return json_decode(file_get_contents(__DIR__.'/../fixtures/structural-parity.json'), true, flags: JSON_THROW_ON_ERROR);
}

it('moves positional metadata while referring metadata and formula text stay unchanged', function (array $case) {
    $input = structuralParityCases()['schema'];
    $out = Agent::reduce($input, $case['op']);
    $sheet = $out['sheets'][0];
    foreach (['hiddenRows', 'hiddenColumns', 'rowHeights', 'columnWidths'] as $field) {
        expect($sheet[$field])->toEqual($case['expected'][$field]);
    }
    expect($sheet['charts'][0]['position'])->toBe($case['expected']['chart'])
        ->and($sheet['mergedRegions'][0])->toBe($case['expected']['merge'])
        ->and(array_column($sheet['dataValidations'], 'range'))->toBe($case['expected']['validationRanges']);
    foreach (['categories', 'series'] as $field) {
        expect($sheet['charts'][0][$field])->toBe($input['sheets'][0]['charts'][0][$field]);
    }
    foreach (['tables', 'conditionalFormats', 'autoFilter', 'printArea', 'frozenRows', 'frozenCols'] as $field) {
        expect($sheet[$field])->toBe($input['sheets'][0][$field]);
    }
    expect($out['definedNames'])->toBe($input['definedNames'])
        ->and($out['sheets'][1]['charts'])->toBe($input['sheets'][1]['charts'])
        ->and($out['sheets'][1]['dataValidations'])->toBe($input['sheets'][1]['dataValidations'])
        ->and($out['sheets'][1]['cells']['A1']['formula'])->toBe('Data!B3')
        ->and(SheetDiff::same(Agent::reduce($input, Agent::diff($input, $out)), $out))->toBeTrue();
})->with(fn () => array_map(fn ($case) => [$case], structuralParityCases()['positions']));

it('ignores a numeric-only cell key without losing valid cells', function (string $key) {
    $schema = ['sheets' => [['name' => 'Data', 'cells' => [$key => 'ignored', 'A1' => 4]]]];
    $read = Agent::read(Agent::toBytes($schema));
    expect(array_keys($read['sheets'][0]['cells']))->toBe(['A1'])
        ->and($read['sheets'][0]['cells']['A1']['value'])->toBe(4);
})->with(fn () => structuralParityCases()['numericKeys']);

it('keeps the existing bounded address grammar', function (array $case) {
    expect(CellAddress::parse($case['value']))->toBe($case['expected']);
})->with(fn () => array_map(fn ($case) => [$case], structuralParityCases()['addresses']));

it('lints valid Unicode sheet references and scientific constants', function (array $case) {
    $schema = ['sheets' => [['name' => $case['name'], 'cells' => ['A1' => 2]],
        ['name' => 'Calc', 'cells' => ['A1' => ['formula' => $case['formula']]]]]];
    expect(Agent::lint($schema))->toBe([]);
})->with(fn () => array_map(fn ($case) => [$case], structuralParityCases()['lint']));

it('keeps positional boundary and deletion cases exact', function (array $case) {
    $out = Agent::reduce($case['schema'], $case['op']);
    expect(SheetDiff::same($out, $case['expected']))->toBeTrue()
        ->and(SheetDiff::same(Agent::reduce($case['schema'], Agent::diff($case['schema'], $out)), $out))->toBeTrue();
})->with(fn () => array_map(fn ($case) => [$case], structuralParityCases()['edges']));

it('replays mixed structural edits and cell edits exactly', function () {
    $fixture = structuralParityCases();
    $seed = $fixture['property']['seed'];
    for ($i = 0; $i < $fixture['property']['edits']; $i++) {
        $seed = ($seed * 1664525 + 1013904223) & 0xffffffff;
        $op = $fixture['positions'][$i % 4]['op'];
        $op['at'] = 2 + $seed % 6;
        $op['count'] = 1 + $seed % 3;
        $out = Agent::reduce($fixture['schema'], [$op, ['type' => 'set_cell', 'sheet' => 'Data', 'address' => 'A1', 'value' => 1000 + $i]]);
        expect(SheetDiff::same(Agent::reduce($fixture['schema'], Agent::diff($fixture['schema'], $out)), $out))->toBeTrue();
    }
});

it('keeps unsupported numeric and Unicode expression forms refused', function (array $case) {
    $schema = ['sheets' => [['name' => 'Data', 'cells' => ['A1' => ['formula' => $case['formula']]]]]];
    expect(array_column(Agent::lint($schema), 'error'))->toBe($case['errors']);
})->with(fn () => array_map(fn ($case) => [$case], structuralParityCases()['invalidLint']));

it('retains the same-written-workbook exception for metadata on an empty row', function () {
    $case = structuralParityCases()['equivalence'];
    $b = Agent::reduce($case['schema'], $case['op']);
    $diff = Agent::diff($case['schema'], $b);
    expect($b['sheets'][0]['hiddenRows'])->toBe($case['expectedHiddenRows'])
        ->and($diff)->toBe($case['expectedDiff']);
    $replayed = Agent::reduce($case['schema'], $diff);
    expect(Agent::reduce($replayed, $case['reveal'])['sheets'][0]['hiddenRows'])->toBe([3])
        ->and(Agent::reduce($b, $case['reveal'])['sheets'][0]['hiddenRows'])->toBe([4]);
});
