<?php

declare(strict_types=1);

use HolySheet\Agent;

/*
 * A sheet is known by its name alone. `rename_sheet` and `remove_sheet` take
 * everything that names it along: a formula left on the old name reads nothing.
 * tests/fixtures/sheet-references/cases.json is run by all three engines.
 */

function sheetReferenceCases(string $key): array
{
    $cases = json_decode((string) file_get_contents(__DIR__.'/../fixtures/sheet-references/cases.json'), true, flags: JSON_THROW_ON_ERROR)[$key];

    return array_combine(
        array_map(static fn (array $c, int $i): string => $i.' '.($c['name'] ?? $c['formula'] ?? $c['range']), $cases, array_keys($cases)),
        array_map(static fn (array $c): array => [$c], $cases),
    );
}

function sheetReferenceOp(array $case): array
{
    return $case['to'] === null
        ? ['type' => 'remove_sheet', 'sheet' => $case['from']]
        : ['type' => 'rename_sheet', 'sheet' => $case['from'], 'name' => $case['to']];
}

it('changes a formula that names the sheet', function (array $case) {
    $w = ['sheets' => [['name' => 'Here', 'cells' => ['A1' => ['formula' => $case['formula']]]], ['name' => $case['from']]]];
    $before = $w;

    expect(Agent::reduce($w, sheetReferenceOp($case))['sheets'][0]['cells']['A1'])->toBe(['formula' => $case['result']])
        ->and($w)->toBe($before);
})->with(sheetReferenceCases('formulas'));

it('changes a chart range that names the sheet', function (array $case) {
    $w = ['sheets' => [['name' => 'Here', 'charts' => [['series' => [['values' => $case['range']]]]]], ['name' => $case['from']]]];

    expect(Agent::reduce($w, sheetReferenceOp($case))['sheets'][0]['charts'][0]['series'][0]['values'])->toBe($case['result']);
})->with(sheetReferenceCases('ranges'));

it('changes every other place that names the sheet, and nothing else', function (array $case) {
    $after = Agent::reduce($case['schema'], $case['op']);

    expect($after)->toEqual($case['result'])
        ->and(Agent::validate($after) === [])->toBe($case['valid'])
        ->and(Agent::reduce($case['schema'], Agent::diff($case['schema'], $case['result'])))->toEqual($case['result']);
})->with(array_filter(sheetReferenceCases('workbooks'), static fn (array $c): bool => $c[0]['valid']));

it('leaves alone what is not a reference at all', function (array $case) {
    expect(Agent::reduce($case['schema'], $case['op']))->toEqual($case['result']);
})->with(array_filter(sheetReferenceCases('workbooks'), static fn (array $c): bool => ! $c[0]['valid']));

it('reads #REF! as the error it is', function (array $case) {
    $errors = Agent::lint(['sheets' => [['name' => 'One', 'cells' => ['A1' => ['value' => 5], 'B1' => ['formula' => $case['formula']]]], ['name' => 'Two']]]);

    expect($errors[0]['error'] ?? null)->toBe($case['error']);
    if ($case['error'] === '#REF!') {
        expect($errors[0]['hint'])->toContain('have since been removed');
    }
})->with(sheetReferenceCases('lint'));

it('a rename is one op, though formulas on other sheets change with it', function () {
    $case = sheetReferenceCases('workbooks')['0 rename: every place that names the sheet'][0];

    expect(Agent::diff($case['schema'], $case['result']))->toBe([$case['op']]);
});

it('writes a chart whose sheet was removed, and reads it back', function () {
    $case = sheetReferenceCases('workbooks')['1 remove: what read the sheet says so, and its old result is dropped'][0];
    $path = tempnam(sys_get_temp_dir(), 'hs');
    file_put_contents($path, Agent::toBytes(Agent::reduce($case['schema'], $case['op'])));
    $read = Agent::describe($path);
    unlink($path);

    expect($read['sheets'][0]['charts'][0]['categories'])->toBe('#REF!A1:A3')
        ->and($read['sheets'][0]['charts'][0]['series'][0]['values'])->toBe('#REF!B1:B3')
        ->and($read['sheets'][0]['cells']['A1']['formula'])->toBe('#REF!B1*2')
        ->and(Agent::validate($read))->toBe([]);
});

it('takes a long hostile formula in one pass', function (string $unit) {
    $formula = str_repeat($unit, intdiv(400_000, strlen($unit)));
    $start = microtime(true);
    Agent::reduce(['sheets' => [['name' => 'Here', 'cells' => ['A1' => ['formula' => $formula]]], ['name' => 'Two']]], ['type' => 'rename_sheet', 'sheet' => 'Two', 'name' => 'New']);

    expect(microtime(true) - $start)->toBeLessThan(3.0);
})->with(["'", "''", "'a", "'!", '"', '"!', 'a', 'a!', 'é', ':', ':!', 'Two!', '#REF!', '#', ']a!', "'''!", '$', 'Two!A1:']);
