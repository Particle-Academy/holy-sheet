<?php

declare(strict_types=1);

use HolySheet\Agent;

require_once __DIR__.'/../Support/ods.php';

/**
 * What the writer writes, the reader reads: every cell field and format, and
 * every sheet field. tests/fixtures/round-trip/cases.json is run by all three
 * engines, and says why for each thing that does not come back.
 */
function roundTripCases(string $key): array
{
    $cases = json_decode((string) file_get_contents(__DIR__.'/../fixtures/round-trip/cases.json'), true, flags: JSON_THROW_ON_ERROR)[$key];

    return array_combine(array_map(static fn (array $c): string => (string) ($c['what'] ?? $c['id']), $cases), array_map(static fn (array $c): array => [$c], $cases));
}

function roundTripCell(string $bytes): ?array
{
    $read = Agent::read($bytes);
    expect(Agent::validate($read))->toBe([]);
    // A second pass changes nothing.
    expect(Agent::read(Agent::toBytes($read))['sheets'])->toEqual($read['sheets']);
    $cell = $read['sheets'][0]['cells']['A1'] ?? null;
    if (($cell['format']['displayFormat'] ?? null) === 'auto') {
        unset($cell['format']['displayFormat']);
        if ($cell['format'] === []) unset($cell['format']);
    }

    return $cell;
}

it('reads a cell back', function (array $case) {
    $cell = roundTripCell(Agent::toBytes(['sheets' => [['name' => 'S', 'cells' => ['A1' => $case['cell']]]]]));

    expect($cell)->toEqual($case['reads']);
    foreach (['value', 'computedValue'] as $key) {
        expect(is_string($cell[$key] ?? null))->toBe(is_string($case['reads'][$key] ?? null));
    }
})->with(roundTripCases('cells'));

it('covers every cell format the schema has', function () {
    $schema = json_decode((string) file_get_contents(__DIR__.'/../../skills/holy-sheet.schema.json'), true);
    $covered = [];
    foreach (roundTripCases('cells') as [$case]) {
        $covered += ($case['cell']['format'] ?? []) + $case['cell'];
    }

    expect(array_diff([...array_keys($schema['definitions']['CellFormat']['properties']), ...array_keys($schema['definitions']['CellData']['properties'])], array_keys($covered)))->toBe([]);
});

it('reads a sheet field back', function (array $case) {
    $cells = ['A1' => ['value' => 'h'], 'A2' => ['value' => 1], 'B2' => ['value' => 2]];
    $read = Agent::read(Agent::toBytes(['sheets' => [['name' => 'S', 'cells' => $cells] + $case['sheet']]]));
    $sheet = $read['sheets'][0];
    unset($sheet['name'], $sheet['cells']);

    expect($sheet)->toEqual($case['reads'])->and(Agent::validate($read))->toBe([]);
})->with(roundTripCases('sheets'));

it('reads a built-in number format', function (array $case) {
    $path = (string) tempnam(sys_get_temp_dir(), 'hsrt');
    file_put_contents($path, Agent::toBytes(['sheets' => [['name' => 'S', 'cells' => ['A1' => ['value' => 1234.5, 'format' => ['formatCode' => '0.0"x"']]]]]]));
    $zip = new ZipArchive();
    $zip->open($path);
    $styles = str_replace('<xf numFmtId="164"', '<xf numFmtId="'.$case['id'].'"', (string) $zip->getFromName('xl/styles.xml'), $count);
    $zip->addFromString('xl/styles.xml', $styles);
    $zip->close();
    $bytes = (string) file_get_contents($path);
    unlink($path);

    expect($count)->toBe(1)->and(roundTripCell($bytes))->toEqual(['value' => $case['value'] ?? 1234.5, 'format' => $case['format']]);
})->with(roundTripCases('builtin'));

it('does not take an unbounded number of decimal places from an .ods', function () {
    $path = ods_package(
        '<table:table table:name="S"><table:table-row><table:table-cell table:style-name="ce1" office:value-type="float" office:value="7.5"><text:p>x</text:p></table:table-cell></table:table-row></table:table>',
        '<number:number-style style:name="N1"><number:number number:decimal-places="2000000000"/></number:number-style><style:style style:name="ce1" style:family="table-cell" style:data-style-name="N1"/>',
    );
    $read = Agent::describe($path);
    unlink($path);

    expect($read['sheets'][0]['cells']['A1']['format'])->toBe(['formatCode' => '0.0000000000']);
});
