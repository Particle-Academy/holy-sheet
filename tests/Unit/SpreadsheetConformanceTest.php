<?php

declare(strict_types=1);

use HolySheet\Agent;
use HolySheet\Exchange\Display;
use HolySheet\Exchange\Extractor;
use ParticleAcademy\Conformance\Conformance;

/**
 * Every `spreadsheet/*` suite in fancy-conformance that names this package:
 * what a file says is what read() returns, and what is written again. The
 * Node and Python engines run the same rows, and fancy-sheets two of the suites.
 *
 * The pinned version is asserted in ConformanceTest.php.
 */
const SPREADSHEET_SUITES = [
    'spreadsheet/number-format' => 53,
    'spreadsheet/date-value' => 32,
    'spreadsheet/formula-result' => 11,
    'spreadsheet/round-trip' => 49,
    'spreadsheet/from-csv' => 31,
    'spreadsheet/open-csv' => 27,
    'spreadsheet/shown-number' => 27,
];

/** @param array<string,mixed> $cell */
function spreadsheetWrite(array $cell): string
{
    return Agent::toBytes(['sheets' => [['name' => 'S', 'cells' => ['A1' => $cell]]]]);
}

function spreadsheetPart(string $bytes, string $part): string
{
    $path = (string) tempnam(sys_get_temp_dir(), 'hssc');
    file_put_contents($path, $bytes);
    $zip = new ZipArchive();
    $zip->open($path);
    $xml = (string) $zip->getFromName($part);
    $zip->close();
    unlink($path);

    return $xml;
}

/** @return array<string,mixed> A1 as read, and valid */
function spreadsheetRead(string $bytes): array
{
    $read = Agent::read($bytes);
    if (Agent::validate($read) !== []) {
        throw new RuntimeException('read() returned something validate() refuses');
    }

    return $read['sheets'][0]['cells']['A1'];
}

/** @param array<string,mixed> $in */
function spreadsheetRun(string $fn, array $in): mixed
{
    switch ($fn) {
        case 'readFormat':
            $cell = spreadsheetRead(spreadsheetWrite(['value' => -1234.5, 'format' => ['formatCode' => $in['code']]]));
            preg_match_all('/<numFmt numFmtId="\d+" formatCode="([^"]*)"/', spreadsheetPart(spreadsheetWrite($cell), 'xl/styles.xml'), $m);

            return ['format' => $cell['format'] ?? null, 'rewrites' => html_entity_decode(implode('|', $m[1]), ENT_XML1 | ENT_QUOTES, 'UTF-8')];
        case 'readDate':
            return spreadsheetRead(spreadsheetWrite(['value' => $in['value'], 'format' => ['formatCode' => $in['code']]]));
        case 'writeDate':
            preg_match('~<v>([^<]*)</v>~', spreadsheetPart(spreadsheetWrite($in), 'xl/worksheets/sheet1.xml'), $m);

            return $m[1] ?? null;
        case 'storeResult':
            $bytes = spreadsheetWrite(['value' => null, 'formula' => 'B1', 'computedValue' => $in['value']]);
            preg_match('~<c r="A1"(?: t="([^"]*)")?>~', spreadsheetPart($bytes, 'xl/worksheets/sheet1.xml'), $m);

            return ['type' => $m[1] ?? '', 'value' => spreadsheetRead($bytes)['computedValue'] ?? null];
        case 'roundTrip':
            $cell = spreadsheetRead(spreadsheetWrite($in['cell']));
            if (($cell['format']['displayFormat'] ?? null) === 'auto') {
                unset($cell['format']['displayFormat']);
                if ($cell['format'] === []) {
                    unset($cell['format']);
                }
            }

            return $cell;
        case 'fromCsv':
            $sheet = Agent::fromCsv($in['csv'], $in['options'] ?? [])['sheets'][0];

            return ['columns' => $sheet['columns'], 'rows' => $sheet['rows']];
        case 'openCsv':
            $cells = Agent::read(Agent::toBytes(Agent::fromCsv($in['csv'])))['sheets'][0]['cells'];

            return array_filter(array_map(static fn (array $c): mixed => $c['value'] ?? null, $cells), static fn (mixed $v): bool => $v !== null && $v !== '');
        case 'show':
            $cell = Extractor::toPortable(['sheets' => [['name' => 'S', 'cells' => ['A1' => $in]]]], 'S!A1')['content']['items'][0]['rows'][0]['cells'][0];

            return $cell['text'] ?? Display::canonical($cell['t'], $cell['v'] ?? null);
    }
    throw new RuntimeException("no runner for {$fn}");
}

it('runs every spreadsheet suite that names holy-sheet PHP', function () {
    $named = array_values(array_filter(Conformance::listSuites(), static fn (string $suite): bool => str_starts_with($suite, 'spreadsheet/')
        && array_filter(Conformance::manifest($suite)['contract']['implementations'], static fn (array $i): bool => $i['language'] === 'php' && $i['package'] === 'particle-academy/holy-sheet') !== []));
    $ours = array_keys(SPREADSHEET_SUITES);
    sort($named);
    sort($ours);

    expect($named)->toBe($ours);
});

it('agrees with the shared rows', function (string $suite, int $rows) {
    $summary = Conformance::runTable($suite, static fn (array $case): mixed => spreadsheetRun($case['fn'], $case['input']));
    fwrite(STDOUT, "\n".Conformance::formatSummary($summary)."\n");

    expect($summary['ok'])->toBeTrue(Conformance::formatSummary($summary));
    expect([$summary['passed'], $summary['skipped']])->toBe([$rows, 0]);
})->with(array_map(static fn (string $s, int $n): array => [$s, $n], array_keys(SPREADSHEET_SUITES), SPREADSHEET_SUITES));
