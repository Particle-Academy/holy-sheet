<?php

declare(strict_types=1);

use HolySheet\Laravel\Facades\HolySheet;

it('forwards the CSV source option through the Laravel facade', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'source-facade-');
    file_put_contents($path, "Name\nSynthetic\n");
    try {
        $literal = HolySheet::fromCsv($path, ['source' => 'bytes']);
        expect($literal['sheets'][0]['columns'][0]['header'])->toBe($path)
            ->and(HolySheet::fromCsv($path, ['source' => 'path'])['sheets'][0]['rows'][0])->toBe(['Synthetic']);
    } finally {
        unlink($path);
    }
});
