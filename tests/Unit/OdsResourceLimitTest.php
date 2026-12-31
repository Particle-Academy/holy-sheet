<?php

declare(strict_types=1);

use HolySheet\Agent;
use HolySheet\Exceptions\ReadLimitExceeded;
use HolySheet\Reader\ReadLimits;

function ods_resource_content(string $body = 'spreadsheet'): string
{
    return '<o:document-content xmlns:o="urn:oasis:names:tc:opendocument:xmlns:office:1.0" xmlns:t="urn:oasis:names:tc:opendocument:xmlns:table:1.0" xmlns:x="urn:oasis:names:tc:opendocument:xmlns:text:1.0"><o:body><o:'.$body.'><t:table t:name="Data"><t:table-row><t:table-cell o:value-type="float" o:value="7"/></t:table-row></t:table></o:'.$body.'></o:body></o:document-content>';
}

function ods_resource_bytes(array $extra = [], bool $template = false, string $body = 'spreadsheet'): string
{
    $path = tempnam(sys_get_temp_dir(), 'ods-budget-');
    try {
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('mimetype', 'application/vnd.oasis.opendocument.spreadsheet'.($template ? '-template' : ''));
        $zip->addFromString('content.xml', ods_resource_content($body));
        foreach ($extra as $name => $xml) $zip->addFromString($name, $xml);
        $zip->close();

        return (string) file_get_contents($path);
    } finally {
        unlink($path);
    }
}

it('refuses ODS elements and attributes before building the content tree', function (string $limit): void {
    try {
        Agent::read(ods_resource_bytes(), ['limits' => [$limit => 5]]);
        test()->fail('the sixth resource must be refused');
    } catch (ReadLimitExceeded $e) {
        expect([$e->limit, $e->max, $e->actual])->toBe([$limit, 5, 6]);
    }
})->with(['maxOdsElements', 'maxOdsAttributes']);

it('accepts the exact ODS budget and a caller override', function (): void {
    $schema = Agent::read(ods_resource_bytes(), ['limits' => ['maxOdsElements' => 6, 'maxOdsAttributes' => 6]]);
    expect($schema['sheets'][0]['cells']['A1']['value'])->toBe(7);
});

it('adds metadata and styles to the ODS budget', function (string $limit, array $parts, int $maximum): void {
    expect(fn () => Agent::read(ods_resource_bytes($parts), ['limits' => [$limit => $maximum]]))
        ->toThrow(ReadLimitExceeded::class, $limit);
})->with([
    'metadata elements' => ['maxOdsElements', ['meta.xml' => '<m><p/></m>'], 7],
    'metadata attributes' => ['maxOdsAttributes', ['meta.xml' => '<m a="1"/>'], 6],
    'styles elements' => ['maxOdsElements', ['styles.xml' => '<s/>'], 6],
]);

it('checks a template before its first family tree and charges content only once', function (): void {
    expect(fn () => Agent::read(ods_resource_bytes([], true, 'text'), ['limits' => ['maxOdsElements' => 1]]))
        ->toThrow(ReadLimitExceeded::class, 'maxOdsElements');
    expect(Agent::read(ods_resource_bytes([], true), ['limits' => ['maxOdsElements' => 6, 'maxOdsAttributes' => 6]])['sourceKind'])->toBe('template');
});

it('keeps XLSX limits and defaults independent of the ODS budget', function (): void {
    $bytes = Agent::toBytes(['sheets' => [['name' => 'Data', 'cells' => ['A1' => 7]]]]);
    expect(Agent::read($bytes, ['limits' => ['maxOdsElements' => 1, 'maxOdsAttributes' => 1]])['sheets'])->toHaveCount(1);
    expect(ReadLimits::from()->max('maxElements'))->toBe(8388608)
        ->and(ReadLimits::from()->max('maxOdsElements'))->toBe(2500000)
        ->and(ReadLimits::from()->max('maxOdsAttributes'))->toBe(4000000);
});
