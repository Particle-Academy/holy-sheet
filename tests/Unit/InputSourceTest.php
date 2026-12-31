<?php

declare(strict_types=1);

use HolySheet\Agent;
use HolySheet\Exchange\ExportPolicy;
use HolySheet\HolySheet;

function sourceWorkbook(): string
{
    return Agent::toBytes(['sheets' => [['name' => 'Owned fixture', 'cells' => ['A1' => 'Made-up data']]]]);
}

function sourceRead(string $api, string $input, array $options): mixed
{
    return match ($api) {
        'read' => Agent::read($input, $options),
        'instance read' => (new HolySheet())->read($input, $options),
        'describe' => Agent::describe($input, $options),
        'catalog' => Agent::catalog($input, $options),
        'extract' => Agent::extract($input, null, $options),
        'export' => Agent::export($input, 'csv', $options, ExportPolicy::allow(['csv'])),
        'template' => Agent::convertTemplate($input, 'template', $options),
        'instance template' => (new HolySheet())->convertTemplate($input, 'template', $options),
    };
}

function sourceAccepted(mixed $result): void
{
    if (is_string($result)) {
        expect(str_starts_with($result, 'PK'))->toBeTrue();
    } elseif (isset($result['ok'])) {
        expect($result['ok'])->toBeTrue();
    } else {
        expect($result['sheets'][0]['name'])->toBe('Owned fixture');
    }
}

function sourceRefused(callable $read): void
{
    try {
        $result = $read();
    } catch (RuntimeException) {
        expect(true)->toBeTrue();

        return;
    }
    expect(is_array($result) && (($result['ok'] ?? null) === false || isset($result['error'])))->toBeTrue();
}

function withSourceFiles(callable $test): void
{
    $dir = sys_get_temp_dir().'/source-input-'.bin2hex(random_bytes(8));
    mkdir($dir);
    mkdir($dir.'/nested');
    foreach ([$dir, $dir.'/nested'] as $folder) {
        file_put_contents($folder.'/owned.xlsx', sourceWorkbook());
        file_put_contents($folder.'/owned.csv', "Name,Value\nSynthetic,17\n");
    }
    $cwd = getcwd();
    try {
        chdir($dir.'/nested');
        $test($dir, ['absolute' => $dir.'/owned.xlsx', 'relative' => 'owned.xlsx', 'parent relative' => '../owned.xlsx']);
    } finally {
        chdir($cwd);
        foreach ([$dir, $dir.'/nested'] as $folder) {
            unlink($folder.'/owned.xlsx');
            unlink($folder.'/owned.csv');
        }
        rmdir($dir.'/nested');
        rmdir($dir);
    }
}

dataset('source workbook APIs', ['read', 'instance read', 'describe', 'catalog', 'extract', 'export', 'template', 'instance template']);

it('reads contents and explicit paths without changing legacy local guessing', function (string $api): void {
    withSourceFiles(function (string $dir, array $paths) use ($api): void {
        sourceAccepted(sourceRead($api, sourceWorkbook(), ['source' => 'bytes']));
        foreach ($paths as $path) {
            sourceAccepted(sourceRead($api, $path, ['source' => 'path']));
            sourceAccepted(sourceRead($api, $path, []));
        }
    });
})->with('source workbook APIs');

it('never opens a filename passed as contents', function (string $api): void {
    withSourceFiles(function (string $dir, array $paths) use ($api): void {
        foreach ($paths as $path) {
            sourceRefused(fn () => sourceRead($api, $path, ['source' => 'bytes']));
        }
    });
})->with('source workbook APIs');

it('does not guess a local file for CSV text from an upload', function (): void {
    withSourceFiles(function (string $dir): void {
        foreach ([$dir.'/owned.csv', 'owned.csv', '../owned.csv'] as $path) {
            $literal = Agent::fromCsv($path, ['source' => 'bytes']);
            expect($literal['sheets'][0]['columns'][0]['header'])->toBe($path)
                ->and($literal['sheets'][0]['rows'])->toBe([]);
            $fromPath = Agent::fromCsv($path, ['source' => 'path']);
            expect($fromPath['sheets'][0]['rows'][0])->toBe(['Synthetic', 17])
                ->and(Agent::fromCsv($path))->toBe($fromPath);
            expect((new HolySheet())->fromCsv($path, ['source' => 'bytes']))->toBe($literal);
        }
    });
});

it('does not parse contents when an explicit path was requested', function (string $api): void {
    sourceRefused(fn () => sourceRead($api, sourceWorkbook(), ['source' => 'path']));
})->with('source workbook APIs');

it('refuses a missing explicit path instead of parsing it as CSV', function (): void {
    $missing = sys_get_temp_dir().'/not-present-'.bin2hex(random_bytes(8)).'.csv';
    expect(fn () => Agent::fromCsv($missing, ['source' => 'path']))->toThrow(RuntimeException::class);
    expect(fn () => Agent::fromCsv("Name,Value\nSynthetic,17\n", ['source' => 'path']))->toThrow(RuntimeException::class);
    expect(fn () => Agent::read($missing, ['source' => 'path']))->toThrow(RuntimeException::class);
    expect(Agent::catalog($missing, ['source' => 'path'])['ok'])->toBeFalse();
});

final class SourceFtpProbe
{
    public mixed $context;
    public static int $calls = 0;

    public function url_stat(string $path, int $flags): false
    {
        self::$calls++;

        return false;
    }
}

it('does not probe scheme URLs in any source mode', function (string $api): void {
    $hadFtp = in_array('ftp', stream_get_wrappers(), true);
    if ($hadFtp) stream_wrapper_unregister('ftp');
    stream_wrapper_register('ftp', SourceFtpProbe::class);
    try {
        foreach ([[], ['source' => 'bytes'], ['source' => 'path']] as $options) {
            clearstatcache();
            SourceFtpProbe::$calls = 0;
            sourceRefused(fn () => sourceRead($api, 'ftp://example.com/owned.xlsx', $options));
            expect(SourceFtpProbe::$calls)->toBe(0);
        }
        foreach ([[], ['source' => 'bytes']] as $options) {
            SourceFtpProbe::$calls = 0;
            $csv = Agent::fromCsv('ftp://example.com/owned.csv', $options);
            expect($csv['sheets'][0]['columns'][0]['header'])->toBe('ftp://example.com/owned.csv')
                ->and(SourceFtpProbe::$calls)->toBe(0);
        }
        expect(fn () => Agent::fromCsv('ftp://example.com/owned.csv', ['source' => 'path']))->toThrow(RuntimeException::class);
        expect(SourceFtpProbe::$calls)->toBe(0);
    } finally {
        stream_wrapper_unregister('ftp');
        if ($hadFtp) stream_wrapper_restore('ftp');
    }
})->with('source workbook APIs');

it('refuses an invalid source option before reading', function (mixed $mode): void {
    expect(fn () => Agent::read(sourceWorkbook(), ['source' => $mode]))->toThrow(InvalidArgumentException::class);
    expect(fn () => Agent::fromCsv("Name\nSynthetic", ['source' => $mode]))->toThrow(InvalidArgumentException::class);
    expect(fn () => Agent::catalog(sourceWorkbook(), ['source' => $mode]))->toThrow(InvalidArgumentException::class);
})->with(['auto' => ['auto'], 'null' => [null], 'false' => [false], 'number' => [7]]);
