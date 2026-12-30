<?php

declare(strict_types=1);

use HolySheet\Agent;

require_once __DIR__.'/../Support/ods.php';
use HolySheet\Reader\Format\NumFmtParser;

/**
 * A number format in a file is read back as what the file shows. An amount whose
 * currency the reader could not name used to come back as a currency with no
 * name, which every consumer (this package's own writer included) shows as US
 * dollars.
 *
 * tests/fixtures/num-fmt/cases.json is run by all three engines.
 */

/** @return list<array{code:string,format:array<string,mixed>,rewrites:string}> */
function numFmtCases(): array
{
    return json_decode((string) file_get_contents(__DIR__.'/../fixtures/num-fmt/cases.json'), true, flags: JSON_THROW_ON_ERROR)['cases'];
}

/** The custom codes in a written file's styles, unescaped. @return list<string> */
function numFmtCodesOf(string $bytes): array
{
    $path = (string) tempnam(sys_get_temp_dir(), 'hsnf');
    file_put_contents($path, $bytes);
    $zip = new ZipArchive();
    $zip->open($path);
    $styles = (string) $zip->getFromName('xl/styles.xml');
    $zip->close();
    unlink($path);
    preg_match_all('/<numFmt numFmtId="\d+" formatCode="([^"]*)"/', $styles, $m);

    return array_map(static fn (string $c): string => html_entity_decode($c, ENT_XML1 | ENT_QUOTES, 'UTF-8'), $m[1]);
}

function numFmtReadBack(string $code): array
{
    return Agent::read(Agent::toBytes(['sheets' => [['name' => 'S', 'cells' => [
        'A1' => ['value' => -1234.5, 'format' => ['formatCode' => $code]],
    ]]]]));
}

it('has the shared cases', function () {
    expect(count(numFmtCases()))->toBeGreaterThan(110);
});

it('reads the number format the file shows, and writes it back', function (string $code, array $format, string $rewrites) {
    $read = numFmtReadBack($code);

    expect($read['sheets'][0]['cells']['A1']['format'] ?? null)->toBe($format)
        ->and(Agent::validate($read))->toBe([])
        ->and(numFmtCodesOf(Agent::toBytes($read)))->toBe([$rewrites]);

    // A second pass changes nothing.
    expect(Agent::read(Agent::toBytes($read))['sheets'])->toBe($read['sheets']);
})->with(function () {
    foreach (numFmtCases() as $case) {
        yield $case['code'] => [$case['code'], $case['format'], $case['rewrites']];
    }
});

it('names the currency of an .ods cell only when the file does', function (string $style, string $attrs, array $format) {
    $path = ods_package(
        '<table:table table:name="S"><table:table-row><table:table-cell table:style-name="ce1" '.$attrs.' office:value="7.5"><text:p>x</text:p></table:table-cell></table:table-row></table:table>',
        $style.'<style:style style:name="ce1" style:family="table-cell" style:data-style-name="N1"/>',
    );
    $read = Agent::describe($path);
    unlink($path);

    expect($read['sheets'][0]['cells']['A1'])->toBe(['value' => 7.5, 'format' => $format])
        ->and(Agent::validate($read))->toBe([])
        // Saved as xlsx it says the same thing.
        ->and(Agent::read(Agent::toBytes($read))['sheets'][0]['cells']['A1']['format'])->toBe($format);
})->with(function () {
    foreach (json_decode((string) file_get_contents(__DIR__.'/../fixtures/num-fmt/cases.json'), true)['ods'] as $case) {
        yield $case['what'] => [$case['style'], $case['attrs'], $case['format']];
    }
});

it('returns every currency it wrote', function (string $currency, int $decimals) {
    $format = ['displayFormat' => 'currency', 'decimals' => $decimals, 'currency' => $currency];
    $read = Agent::read(Agent::toBytes(['sheets' => [['name' => 'S', 'cells' => ['A1' => ['value' => 1235, 'format' => $format]]]]]));

    expect($read['sheets'][0]['cells']['A1']['format'])->toBe($format);
})->with(['USD', 'EUR', 'GBP', 'JPY', 'CNY', 'INR', 'AUD', 'CAD', 'CHF', 'KRW', 'NZD', 'SEK', 'XAF', 'BTC'])->with([0, 2, 3]);

it('never reads a currency without naming it', function () {
    foreach (numFmtCases() as $case) {
        $parsed = NumFmtParser::parse($case['code']);
        if (($parsed['displayFormat'] ?? null) === 'currency') {
            expect($parsed)->toHaveKey('currency');
        }
    }
    expect(NumFmtParser::parse('"kr"#,##0'))->toBeNull();
});

it('leaves out a code longer than a format code can be, so what it returns validates', function () {
    // The validator refuses to write one, so the file is made by hand.
    $path = (string) tempnam(sys_get_temp_dir(), 'hsnf');
    file_put_contents($path, Agent::toBytes(['sheets' => [['name' => 'S', 'cells' => ['A1' => ['value' => -1234.5, 'format' => ['formatCode' => '0.0"LONG"']]]]]]));
    $zip = new ZipArchive();
    $zip->open($path);
    $styles = (string) $zip->getFromName('xl/styles.xml');
    $zip->addFromString('xl/styles.xml', str_replace('LONG', str_repeat('k', 300), $styles));
    $zip->close();
    $read = Agent::read((string) file_get_contents($path));
    unlink($path);

    expect($read['sheets'][0]['cells']['A1'])->toBe(['value' => -1234.5])
        ->and(Agent::validate($read))->toBe([]);
});

it('reads a hostile format code in linear time', function (string $unit) {
    $code = str_repeat($unit, 100_000);
    $start = hrtime(true);
    NumFmtParser::parse($code);
    NumFmtParser::currencyOf($code);

    expect((hrtime(true) - $start) / 1e9)->toBeLessThan(2.0);
})->with(['[', '"', '\\', '[$', '"NZD ', '0.', '#,##0', '[$-', ';-', "\u{A0}", '"$"']);
