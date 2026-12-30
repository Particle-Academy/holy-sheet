<?php

declare(strict_types=1);

use HolySheet\Agent;

/**
 * What a .csv field becomes. tests/fixtures/from-csv/cases.json is run by all
 * three engines: a field is a number only when writing it gives the field back.
 */
it('reads the fields of a .csv', function (array $case) {
    $schema = Agent::fromCsv($case['csv'], $case['options'] ?? []);

    expect($schema['sheets'][0]['columns'])->toEqual($case['columns'])
        ->and($schema['sheets'][0]['rows'])->toEqual($case['rows'])
        ->and(Agent::validate($schema))->toBe([]);
    array_walk_recursive($case['rows'], function ($v, $k) use (&$types) { $types[] = is_string($v); });
    array_walk_recursive($schema['sheets'][0]['rows'], function ($v, $k) use (&$got) { $got[] = is_string($v); });
    expect($got)->toBe($types);

    $cells = Agent::read(Agent::toBytes($schema))['sheets'][0]['cells'];
    foreach ($case['cells'] ?? [] as $address => $value) {
        expect($cells[$address]['value'])->toEqual($value)
            ->and(is_string($cells[$address]['value']))->toBe(is_string($value))
            ->and($cells[$address])->not->toHaveKey('formula');
    }
})->with(function () {
    foreach (json_decode((string) file_get_contents(__DIR__.'/../fixtures/from-csv/cases.json'), true, flags: JSON_THROW_ON_ERROR)['cases'] as $case) {
        yield $case['what'] => [$case];
    }
});

it('reads a long hostile field quickly', function () {
    $start = hrtime(true);
    foreach (['1', '0', '.', '-', '1.0'] as $unit) Agent::fromCsv("v\n".str_repeat($unit, 200_000).'x');
    expect((hrtime(true) - $start) / 1e9)->toBeLessThan(2.0);
});
