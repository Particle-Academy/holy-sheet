<?php

declare(strict_types=1);

use HolySheet\Exceptions\ArchiveRefused;
use HolySheet\Exceptions\ReadLimitExceeded;
use HolySheet\HolySheet;
use HolySheet\Laravel\Facades\HolySheet as HolySheetFacade;
use HolySheet\Reader\ReadLimits;
use Illuminate\Support\Facades\Facade;

/** Re-resolve the singleton so it sees the config set by the test. */
function rebindHolySheet(): void
{
    app()->forgetInstance(HolySheet::class);
    Facade::clearResolvedInstance(HolySheet::class);
    Facade::clearResolvedInstance('holy-sheet');
}

it('ships the read limits in the package config at their defaults, with no env()', function () {
    $config = require __DIR__.'/../../config/holy-sheet.php';
    $source = (string) file_get_contents(__DIR__.'/../../config/holy-sheet.php');

    // These five follow another limit while nobody sets them, so the config only names them.
    $follow = ['maxCells', 'maxRepeatedTextBytes', 'maxColumnDefinitions', 'maxElements', 'maxNamespaceLookups'];
    foreach ($follow as $limit) {
        expect($source)->toContain("// '{$limit}' => ".ReadLimits::DEFAULTS[$limit].',');
    }

    expect($config['limits'])->toBe(array_diff_key(ReadLimits::ARCHIVE_DEFAULTS + ReadLimits::DEFAULTS, array_flip($follow)))
        ->and($config['query_limit'])->toBe(5000)
        ->and($source)->not->toContain('env(');
});

it('applies config limits to the facade', function () {
    config(['holy-sheet.limits.maxPartBytes' => 600]);
    rebindHolySheet();
    $path = __DIR__.'/../fixtures/read-options/two-sheets.xlsx';

    try {
        HolySheetFacade::describe($path);
        $this->fail('expected a refusal');
    } catch (ArchiveRefused $e) {
        expect($e->limit)->toBe('maxPartBytes');
    }
    expect(array_column(HolySheetFacade::describe($path, ['limits' => ['maxPartBytes' => 1000]])['sheets'], 'name'))
        ->toBe(['Data', 'Summary']);
});

it('refuses a bad config limit clearly', function () {
    config(['holy-sheet.limits.maxRows' => '1000000']);
    rebindHolySheet();

    expect(fn () => app(HolySheet::class))->toThrow(ArchiveRefused::class, 'read_limits (maxRows must be a positive integer)');
});

it('applies the ODS config budget and lets a trusted call override it', function () {
    config(['holy-sheet.limits.maxOdsElements' => 5]);
    rebindHolySheet();
    $path = __DIR__.'/../fixtures/read-options/resource-budget.ods';

    expect(fn () => HolySheetFacade::read($path))->toThrow(ReadLimitExceeded::class, 'maxOdsElements');
    expect(HolySheetFacade::read($path, ['limits' => ['maxOdsElements' => 6]])['sheets'][0]['cells']['A1']['value'])->toBe(7);
});

it('applies the config query limit to fromQuery()', function () {
    config(['holy-sheet.query_limit' => 2]);
    rebindHolySheet();

    $schema = HolySheetFacade::fromQuery([['a' => 1], ['a' => 2], ['a' => 3]]);
    expect($schema['sheets'][0]['rows'])->toHaveCount(2);
});
