<?php

declare(strict_types=1);

use HolySheet\Agent;
use HolySheet\Exceptions\ReadLimitExceeded;

/**
 * Data validations come back from read() in the shape the writer takes. Until
 * now a file's dropdowns and bounds were gone after one read and write.
 *
 * tests/fixtures/data-validations/cases.json is run by all three engines.
 */
function readValidationCases(string $key): array
{
    $cases = json_decode((string) file_get_contents(__DIR__.'/../fixtures/data-validations/cases.json'), true, flags: JSON_THROW_ON_ERROR)[$key];

    return array_combine(array_column($cases, 'what'), array_map(static fn (array $c): array => [$c], $cases));
}

/** @param array<string,mixed> $case */
function validationFile(array $case): string
{
    $path = (string) tempnam(sys_get_temp_dir(), 'hsdv');
    file_put_contents($path, Agent::toBytes(['sheets' => [
        ['name' => 'My sheet', 'cells' => ['A1' => 'Kind']],
        ['name' => 'Lists', 'cells' => ['A1' => 'x']],
    ]]));
    $zip = new ZipArchive();
    $zip->open($path);
    $rules = $case['validations'] ?? [];
    $xml = ($rules === [] ? '' : '<dataValidations count="'.count($rules).'">'.implode('', $rules).'</dataValidations>').($case['ext'] ?? '');
    $sheet = str_replace('</worksheet>', $xml.'</worksheet>', (string) $zip->getFromName('xl/worksheets/sheet1.xml'), $count);
    expect($count)->toBe(1);
    $zip->addFromString('xl/worksheets/sheet1.xml', $sheet);
    $workbook = (string) $zip->getFromName('xl/workbook.xml');
    if (isset($case['definedNames'])) {
        $workbook = str_replace('</sheets>', '</sheets><definedNames>'.$case['definedNames'].'</definedNames>', $workbook);
    }
    if ($case['date1904'] ?? false) {
        $workbook = (string) preg_replace('/<sheets>/', '<workbookPr date1904="1"/><sheets>', $workbook);
    }
    $zip->addFromString('xl/workbook.xml', $workbook);
    $zip->close();
    $bytes = (string) file_get_contents($path);
    unlink($path);

    return $bytes;
}

it('reads data validations', function (array $case) {
    $read = Agent::read(validationFile($case));

    expect($read['sheets'][0]['dataValidations'] ?? [])->toBe($case['reads'])
        ->and(array_key_exists('dataValidations', $read['sheets'][0]))->toBe($case['reads'] !== [])
        ->and($read['sheets'][1])->not->toHaveKey('dataValidations')
        ->and(Agent::validate($read))->toBe([]);
    if (! ($case['once'] ?? false)) {
        expect(Agent::read(Agent::toBytes($read))['sheets'][0]['dataValidations'] ?? [])->toBe($case['reads']);
    }
})->with(readValidationCases('cases'));

it('bounds how many it reads', function (array $case) {
    $bytes = validationFile($case);
    if (! isset($case['refused'])) {
        expect(Agent::read($bytes, ['limits' => $case['limits']])['sheets'][0]['dataValidations'])->toBe($case['reads']);

        return;
    }
    try {
        Agent::read($bytes, ['limits' => $case['limits']]);
        $this->fail('read');
    } catch (ReadLimitExceeded $e) {
        expect(['reason' => $e->reason, 'limit' => $e->limit, 'max' => $e->max, 'actual' => $e->actual, 'message' => $e->getMessage()])->toBe($case['refused']);
    }
})->with(readValidationCases('limits'));

it('leaves out a list on a sheet that is not being read', function () {
    $bytes = validationFile(['validations' => [
        '<dataValidation type="list" sqref="A2" showErrorMessage="1"><formula1>Lists!$A$1:$A$3</formula1></dataValidation>',
        '<dataValidation type="list" sqref="A3" showErrorMessage="1"><formula1>$C$1</formula1></dataValidation>',
    ]]);
    $read = Agent::read($bytes, ['sheet' => 'My sheet']);

    expect(array_column($read['sheets'][0]['dataValidations'], 'range'))->toBe(['A3'])->and(Agent::validate($read))->toBe([]);
});

it('keeps a line break in a message it writes', function () {
    $rule = ['range' => 'A2', 'type' => 'list', 'values' => ['x'], 'prompt' => ['text' => "One\nTwo _x000a_\tThree"]];
    $read = Agent::read(Agent::toBytes(['sheets' => [['name' => 'S', 'cells' => ['A1' => 'x'], 'dataValidations' => [$rule]]]]));

    expect($read['sheets'][0]['dataValidations'])->toBe([$rule]);
});

it('is not slowed by a hostile rule', function (string $attributes, string $formula) {
    $bytes = validationFile(['validations' => ["<dataValidation type=\"list\" {$attributes}><formula1>{$formula}</formula1></dataValidation>"]]);
    $started = microtime(true);
    try {
        expect(Agent::read($bytes, ['limits' => ['maxCompressionRatio' => 100000]])['sheets'][0])->not->toHaveKey('dataValidations');
    } catch (ReadLimitExceeded $e) {
        expect($e->limit)->toBe('maxDataValidations');
    }
    expect(microtime(true) - $started)->toBeLessThan(5.0);
})->with([
    'cells' => ['sqref="'.str_repeat('A1 ', 500000).'"', '"x"'],
    'one long cell' => ['sqref="'.str_repeat('A', 1000000).'1"', '"x"'],
    'spaces' => ['sqref="'.str_repeat(' ', 1000000).'"', '"x"'],
    'choices' => ['sqref="A1"', '"'.str_repeat('a,', 300000).'"'],
    'quotes' => ['sqref="A1"', str_repeat('"', 1000001)],
    'digits' => ['sqref="A1"', str_repeat('9', 1000000)],
    'marks' => ['sqref="A1"', str_repeat('$A$1:', 300000)],
    'message' => ['sqref="A1" error="'.str_repeat('_x000', 300000).'"', 'NOPE()'],
]);
