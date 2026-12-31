<?php

declare(strict_types=1);

use HolySheet\Reader\WorkbookSchema;
use HolySheet\Workbook\Cell;
use HolySheet\Workbook\Sheet;
use HolySheet\Workbook\Workbook;

it('keeps distinct floats when the application lowers serialization precision', function () {
    $precision = ini_get('serialize_precision');
    ini_set('serialize_precision', '2');
    try {
        $schema = WorkbookSchema::fromWorkbook(new Workbook([new Sheet('Data', [
            'A1' => new Cell('A1', 1.234),
            'A2' => new Cell('A2', 1.239),
            'A3' => new Cell('A3', -0.0),
            'A4' => new Cell('A4', 0.0),
        ])]));
        expect($schema['sheets'][0]['cells']['A1']['value'])->toBe(1.234)
            ->and($schema['sheets'][0]['cells']['A2']['value'])->toBe(1.239)
            ->and(pack('d', $schema['sheets'][0]['cells']['A3']['value']))->toBe(pack('d', -0.0))
            ->and(pack('d', $schema['sheets'][0]['cells']['A4']['value']))->toBe(pack('d', 0.0));
    } finally {
        ini_set('serialize_precision', $precision);
    }
});
