<?php

declare(strict_types=1);

use HolySheet\Agent;
use HolySheet\Exceptions\ArchiveRefused;
use HolySheet\Exceptions\ReadLimitExceeded;
use HolySheet\HolySheet;
use HolySheet\Reader\ReadLimits;

/*
 * How many styles a workbook may define (`maxStyles`), counted before one is
 * built. The cases are in `styleLimits` of tests/fixtures/read-options/cases.json,
 * which the three ports of Holy Sheet share; each says how many styles its
 * parts hold, so each is refused one below that and read at it.
 */

function slShared(): array
{
    return json_decode((string) file_get_contents(__DIR__.'/../fixtures/read-options/cases.json'), true, 512, JSON_THROW_ON_ERROR)['styleLimits'];
}

/** A shared file with other parts, each its pieces as often as said. */
function slFile(string $file, array $parts): string
{
    $path = (string) tempnam(sys_get_temp_dir(), 'styles-');
    copy(__DIR__.'/../fixtures/read-options/'.$file, $path);
    $zip = new ZipArchive();
    $zip->open($path);
    foreach ($parts as $part => $pieces) {
        expect($zip->locateName($part))->not->toBeFalse($part);
        $zip->addFromString($part, implode('', array_map(static fn (array $p): string => str_repeat($p[0], $p[1]), $pieces)));
        $zip->setCompressionName($part, ZipArchive::CM_DEFLATE, 6);
    }
    $zip->close();
    $bytes = (string) file_get_contents($path);
    unlink($path);

    return $bytes;
}

/** An .xlsx with that many cell formats. */
function slFormats(int $count): string
{
    return slFile('every-part.xlsx', ['xl/styles.xml' => [
        ['<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><cellXfs>', 1],
        ['<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>', $count],
        ['</cellXfs></styleSheet>', 1],
    ]]);
}

/** @return list<mixed>|string what refused it, or "read" */
function slAnswer(callable $work): array|string
{
    try {
        $work();
    } catch (ArchiveRefused $e) {
        return [$e::class, $e->reason, $e->limit, $e->max, $e->actual];
    }

    return 'read';
}

it('counts the styles of a workbook over all its lists and parts', function (array $case): void {
    $bytes = slFile($case['file'], $case['parts']);
    $n = $case['styles'];

    expect(slAnswer(static fn () => Agent::read($bytes, ['limits' => ['maxStyles' => $n - 1]])))
        ->toBe([ReadLimitExceeded::class, 'read_limit', 'maxStyles', $n - 1, $n])
        ->and(slAnswer(static fn () => Agent::read($bytes, ['limits' => ['maxStyles' => $n]])))->toBe('read');
})->with(fn () => array_map(fn (array $c) => [$c], array_column(slShared()['cases'], null, 'name')));

it('says so in the words the ports share', function (): void {
    expect(fn () => Agent::read(slFormats(3), ['limits' => ['maxStyles' => 1]]))
        ->toThrow(ReadLimitExceeded::class, slShared()['message']);
});

it('refuses more styles than the default before it builds one, and reads that many', function (): void {
    $default = ReadLimits::DEFAULTS['maxStyles'];
    $many = slFormats(5 * $default);
    memory_reset_peak_usage();
    $before = memory_get_usage();
    $start = microtime(true);

    expect(slAnswer(static fn () => Agent::read($many)))->toBe([ReadLimitExceeded::class, 'read_limit', 'maxStyles', $default, 5 * $default])
        ->and(microtime(true) - $start)->toBeLessThan(5.0)
        // The part itself is 15 MB, held once or twice.
        ->and(memory_get_peak_usage() - $before)->toBeLessThan(48 * 1048576);

    unset($many);
    expect(slAnswer(static fn () => Agent::read(slFormats($default + 1))))->toBe([ReadLimitExceeded::class, 'read_limit', 'maxStyles', $default, $default + 1])
        ->and(slAnswer(static fn () => Agent::read(slFormats($default))))->toBe('read');
});

it('holds every way to read a file to it', function (): void {
    $bytes = slFormats(ReadLimits::DEFAULTS['maxStyles'] + 1);
    $path = tempnam(sys_get_temp_dir(), 'styles-').'.xlsx';
    file_put_contents($path, $bytes);
    $over = [ReadLimitExceeded::class, 'read_limit', 'maxStyles', 50000, 50001];
    $raised = ['limits' => ['maxStyles' => 50001]];

    try {
        expect(slAnswer(static fn () => Agent::read($bytes)))->toBe($over)
            ->and(slAnswer(static fn () => Agent::describe($path)))->toBe($over)
            ->and(slAnswer(static fn () => Agent::describe($path, $raised)))->toBe('read')
            ->and(slAnswer(static fn () => (new HolySheet($raised['limits']))->read($bytes)))->toBe('read')
            ->and(Agent::catalog($bytes)['refused'] ?? null)->toBe(['reason' => 'read_limit'])
            ->and(Agent::extract($bytes)['refused'] ?? null)->toBe(['reason' => 'read_limit'])
            ->and(Agent::export($bytes, 'csv', null, ['allow' => ['csv']])['refused']['cause'] ?? null)->toBe('read_limit');
    } finally {
        @unlink($path);
    }
});

it('holds a template conversion to it, which parses the styles of an .ots', function (): void {
    $default = ReadLimits::DEFAULTS['maxStyles'];
    foreach ([$default, $default + 1] as $count) {
        $case = slShared()['template'];
        $case['parts']['content.xml'][1][1] = $count;
        $bytes = slFile($case['file'], $case['parts']);
        expect(slAnswer(static fn () => Agent::convertTemplate($bytes)))
            ->toBe($count === $default ? 'read' : [ReadLimitExceeded::class, 'read_limit', 'maxStyles', $default, $count]);
    }
});
