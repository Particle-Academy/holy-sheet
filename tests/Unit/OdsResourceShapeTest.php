<?php

declare(strict_types=1);

use HolySheet\Archive\OdsBudget;
use HolySheet\Exceptions\ReadLimitExceeded;

function ods_shape_budget(): OdsBudget
{
    return new OdsBudget(array_fill_keys(['maxOdsElements', 'maxOdsAttributes'], 10000000));
}

function ods_shape_clock(): float
{
    if (function_exists('getrusage') && is_array($usage = getrusage())) {
        return ($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec'])
            + ($usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec']) / 1000000;
    }

    return hrtime(true) / 1000000000;
}

it('keeps all 32 supplied malformed shapes', function (): void {
    expect(json_decode((string) file_get_contents(__DIR__.'/../fixtures/reader-ods-shapes.json'), true, 512, JSON_THROW_ON_ERROR))->toHaveCount(32);
});

it('keeps malformed resource scans linear for every shape and encoding', function (string $unit, string $prefix, string $encoding): void {
    $elapsed = static function (int $size) use ($unit, $prefix, $encoding): float {
        $xml = '<w:document>'.$prefix.str_repeat($unit, $size);
        if ($encoding !== 'UTF-8') {
            $xml = ($encoding === 'UTF-16LE' ? "\xFF\xFE" : "\xFE\xFF").mb_convert_encoding($xml, $encoding, 'UTF-8');
        }
        $samples = [];
        for ($i = 0; $i < 2; $i++) {
            $budget = ods_shape_budget();
            $start = ods_shape_clock();
            $budget->check($xml, 'part.xml');
            $samples[] = ods_shape_clock() - $start;
        }

        return min($samples);
    };
    $small = $elapsed(5000);
    $large = $elapsed(20000);
    expect($large)->toBeLessThan(max(0.15, $small * 8));
})->with(function (): array {
    $cases = json_decode((string) file_get_contents(__DIR__.'/../fixtures/reader-ods-shapes.json'), true, 512, JSON_THROW_ON_ERROR);
    $rows = [];
    foreach ($cases as $name => [$unit, $prefix]) {
        foreach (['UTF-8', 'UTF-16LE', 'UTF-16BE'] as $encoding) {
            $rows[$name.' '.$encoding] = [$unit, $prefix, $encoding];
        }
    }

    return $rows;
});

it('counts an element immediately after broken closing tags', function (): void {
    $budget = new OdsBudget(['maxOdsElements' => 1, 'maxOdsAttributes' => 100]);
    expect(fn () => $budget->check('<root>'.str_repeat('</a', 21).'<p/>', 'part.xml'))
        ->toThrow(ReadLimitExceeded::class, 'maxOdsElements');
});

it('counts only markup and complete attributes, then charges a different part', function (): void {
    $budget = new OdsBudget(['maxOdsElements' => 2, 'maxOdsAttributes' => 1]);
    $xml = '<r><!-- <a b="2"/> --><![CDATA[<a b="2"/>]]><a b="x=y"/></r>';
    $budget->check($xml, 'content.xml');
    $budget->check($xml, 'content.xml');
    expect(fn () => $budget->check('<a/>', 'meta.xml'))->toThrow(ReadLimitExceeded::class, 'maxOdsElements');
});

it('counts attributes across parts, including declarations and after malformed markup', function (): void {
    $budget = new OdsBudget(['maxOdsElements' => 100, 'maxOdsAttributes' => 2]);
    $budget->check('<r xmlns="urn:test"/>', 'content.xml');
    expect(fn () => $budget->check('<r a="1" bad b="2"/>', 'meta.xml'))->toThrow(ReadLimitExceeded::class, 'maxOdsAttributes');
});
