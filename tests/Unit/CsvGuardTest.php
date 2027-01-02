<?php

declare(strict_types=1);

use HolySheet\Exchange\Csv;

$csvGuardCases = json_decode(file_get_contents(__DIR__.'/../fixtures/csv/tables.json'), true, flags: JSON_THROW_ON_ERROR)['guardCases'];

it('runs the complete shared CSV guard inventory', function () use ($csvGuardCases): void {
    expect($csvGuardCases)->toHaveCount(197);
});

foreach ($csvGuardCases as $case) {
    it('keeps the contract bytes and report: '.$case['name'], function () use ($case): void {
        expect(Csv::toCsv($case['table'], $case['options']))->toBe($case['expected']);
    });
}
