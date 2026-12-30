<?php

declare(strict_types=1);

use HolySheet\Agent;

require_once __DIR__.'/../Support/ods.php';

/**
 * A date cell keeps the whole value the file has. The time of day of a number
 * formatted as a date was lost on reading and again on writing, and text in a
 * date-formatted cell was written as day zero.
 *
 * tests/fixtures/date-time/cases.json is run by all three engines.
 */

function dateTimeFixture(string $key): array
{
    return json_decode((string) file_get_contents(__DIR__.'/../fixtures/date-time/cases.json'), true, flags: JSON_THROW_ON_ERROR)[$key];
}

/** @return array<string,array{0:array<string,mixed>}> */
function dateTimeCases(): array
{
    $cases = dateTimeFixture('cases');

    return array_combine(array_column($cases, 'what'), array_map(static fn (array $c): array => [$c], $cases));
}

function dateTimeSheetXml(string $bytes): string
{
    $path = (string) tempnam(sys_get_temp_dir(), 'hsdt');
    file_put_contents($path, $bytes);
    $zip = new ZipArchive();
    $zip->open($path);
    $xml = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
    $zip->close();
    unlink($path);

    return $xml;
}

function dateTimeWrite(array $cell): string
{
    return Agent::toBytes(['sheets' => [['name' => 'S', 'cells' => ['A1' => $cell]]]]);
}

it('has the shared cases', fn () => expect(count(dateTimeCases()))->toBeGreaterThan(15));

it('keeps the value of a date cell, read and written again', function (array $case) {
    $read = Agent::read(dateTimeWrite(['value' => $case['write'], 'format' => ['formatCode' => $case['code']]]));

    expect($read['sheets'][0]['cells']['A1'])->toEqual(['value' => $case['read'], 'format' => $case['format']])
        ->and(is_string($read['sheets'][0]['cells']['A1']['value']))->toBe(is_string($case['read']))
        ->and(Agent::validate($read))->toBe([]);

    $again = Agent::toBytes($read);
    expect(Agent::read($again)['sheets'])->toEqual($read['sheets']);
    if ($case['serial'] !== null) {
        expect(dateTimeSheetXml($again))->toContain('<v>'.$case['serial'].'</v>');
    }
})->with(dateTimeCases());

it('keeps the stored result of a date formula the same way', function (array $case) {
    $read = Agent::read(dateTimeWrite(['value' => null, 'formula' => 'B1', 'computedValue' => $case['write'], 'format' => ['formatCode' => $case['code']]]));

    expect($read['sheets'][0]['cells']['A1']['computedValue'])->toEqual($case['read'])
        ->and(Agent::read(Agent::toBytes($read))['sheets'])->toEqual($read['sheets']);
})->with(dateTimeCases());

it('keeps the layout of a date in an .ods file', function (array $case) {
    $path = ods_package(
        '<table:table table:name="S"><table:table-row><table:table-cell table:style-name="ce1" '.$case['attrs'].'><text:p>x</text:p></table:table-cell></table:table-row></table:table>',
        $case['style'].'<style:style style:name="ce1" style:family="table-cell" style:data-style-name="N1"/>',
    );
    $read = Agent::describe($path);
    unlink($path);

    expect($read['sheets'][0]['cells']['A1'])->toEqual(['value' => $case['read'], 'format' => $case['format']])
        ->and(Agent::validate($read))->toBe([])
        // Saved as xlsx it says the same thing.
        ->and(Agent::read(Agent::toBytes($read))['sheets'][0]['cells']['A1'])->toEqual($read['sheets'][0]['cells']['A1']);
})->with(fn () => array_combine(array_column(dateTimeFixture('ods'), 'what'), array_map(static fn (array $c): array => [$c], dateTimeFixture('ods'))));

it('writes a date in the reader\'s own layout as Excel\'s own format', function () {
    $path = (string) tempnam(sys_get_temp_dir(), 'hsdt');
    file_put_contents($path, dateTimeWrite(['value' => '2024-05-05', 'format' => ['displayFormat' => 'date', 'builtinFormat' => 14]]));
    $zip = new ZipArchive();
    $zip->open($path);
    $styles = (string) $zip->getFromName('xl/styles.xml');
    $zip->close();
    unlink($path);

    expect($styles)->toContain('<xf numFmtId="14"')->not->toContain('<numFmt ');
});

it('refuses a builtinFormat that is not a date in the reader\'s own layout', function (mixed $id) {
    $errors = Agent::validate(['sheets' => [['name' => 'S', 'cells' => ['A1' => ['value' => 1, 'format' => ['builtinFormat' => $id]]]]]]);

    expect(array_column($errors, 'path'))->toBe(['sheets[0].cells.A1.format.builtinFormat']);
})->with([3, '14', null, true]);

it('writes a stored formula result with its type, and reads it back', function (mixed $value, string $type) {
    $bytes = dateTimeWrite(['value' => null, 'formula' => 'B1', 'computedValue' => $value]);

    expect(dateTimeSheetXml($bytes))->toContain('<c r="A1"'.($type === '' ? '' : ' t="'.$type.'"').'><f>')
        ->and(Agent::read($bytes)['sheets'][0]['cells']['A1']['computedValue'])->toBe($value);
})->with(fn () => array_map(static fn (array $r): array => [$r['value'], $r['type']], dateTimeFixture('results')));

it('returns what a formula in the file resulted in, as the same kind of value', function (string $formula, mixed $value, string $type) {
    $cells = ['A1' => ['value' => 7], 'B1' => ['formula' => $formula, 'computedValue' => $value]];
    $bytes = Agent::toBytes(['sheets' => [['name' => 'S', 'cells' => $cells]]]);
    $read = Agent::read($bytes);

    expect(dateTimeSheetXml($bytes))->toContain('<c r="B1" t="'.$type.'"')
        ->and($read['sheets'][0]['cells']['B1'])->toMatchArray(['formula' => $formula, 'computedValue' => $value])
        ->and($read['sheets'][0]['cells']['B1']['computedValue'])->toBe($value)
        // And once more, as a file that is opened and saved.
        ->and(Agent::read(Agent::toBytes($read))['sheets'])->toBe($read['sheets']);
})->with(fn () => array_map(static fn (array $r): array => [$r['formula'], $r['value'], $r['type']], dateTimeFixture('formulas')));

it('takes a bare compact date in a date column, and leaves the same text alone in an object cell', function () {
    $sheet = static fn (mixed $cell): array => ['sheets' => [['name' => 'S', 'columns' => [['header' => 'D', 'type' => 'date']], 'rows' => [[$cell]]]]];

    expect(Agent::read(Agent::toBytes($sheet('20240505')))['sheets'][0]['cells']['A2']['value'])->toBe('2024-05-05')
        ->and(Agent::read(Agent::toBytes($sheet(['value' => '20240505'])))['sheets'][0]['cells']['A2']['value'])->toBe('20240505');
});

it('gives document exchange the time of a date cell, shown as its day', function () {
    $read = Agent::read(dateTimeWrite(['value' => 1234.5, 'format' => ['formatCode' => 'yyyy-mm-dd']]));
    $cell = HolySheet\Exchange\Extractor::toPortable($read, 'S!A1')['content']['items'][0]['rows'][0]['cells'][0] ?? null;

    expect($cell)->toMatchArray(['t' => 'datetime', 'v' => '1903-05-18T12:00:00Z', 'format' => ['kind' => 'date'], 'text' => '1903-05-18']);
});
