<?php

declare(strict_types=1);

use HolySheet\Agent;
use HolySheet\Ops\SheetDiff;
use HolySheet\Ops\SheetReducer;

/*
 * An op that changes an input takes the stored result of every formula that reads
 * it, and a diff brings the results `$b` has. The cases are in
 * tests/fixtures/formula-result-cases.json, one file with one content for the PHP,
 * Node and Python packages. Its expected results are worked out by hand.
 */

function formulaResultFixture(): string
{
    return str_replace("\r\n", "\n", (string) file_get_contents(__DIR__.'/../fixtures/formula-result-cases.json'));
}

function formulaResultCases(string $key): array
{
    $cases = json_decode(formulaResultFixture(), true, flags: JSON_THROW_ON_ERROR)[$key];

    return array_combine(array_column($cases, 'name'), array_map(static fn (array $case): array => [$case], $cases));
}

/** Every formula's stored result, as the writer takes it. */
function storedResults(array $workbook): array
{
    $out = [];
    foreach ($workbook['sheets'] as $sheet) {
        $cells = $sheet['cells'] ?? [];
        foreach ($sheet['rows'] ?? [] as $r => $row) {
            foreach ($row as $c => $cell) {
                $cells["rows.$r.$c"] = $cell;
            }
        }
        foreach ($cells as $address => $cell) {
            if (is_string($cell) && str_starts_with($cell, '=')) {
                $out[$sheet['name'].'!'.$address] = null;
            } elseif (is_array($cell) && isset($cell['formula'])) {
                $out[$sheet['name'].'!'.$address] = $cell['computedValue'] ?? $cell['value'] ?? null;
            }
        }
    }
    ksort($out);

    return $out;
}

function withStoredResults(array $workbook, array $results): array
{
    foreach ($workbook['sheets'] as &$sheet) {
        foreach ($sheet['cells'] as $address => $cell) {
            if (array_key_exists($sheet['name'].'!'.$address, $results)) {
                $sheet['cells'][$address] = ['value' => null, 'formula' => $cell['formula'], 'computedValue' => $results[$sheet['name'].'!'.$address]];
            }
        }
    }

    return $workbook;
}

it('runs the fixture the other packages run', function () {
    expect(hash('sha256', formulaResultFixture()))->toBe('d9a46b9690f89625aee7fe2fc4ad5d91901649097c9c435f0ac94144f05915c4');
});

it('keeps only results that are still right', function (array $case) {
    $expected = $case['results'];
    ksort($expected);
    $after = SheetReducer::applyAll($case['workbook'], $case['ops']);

    expect(storedResults($after))->toBe($expected)
        ->and(storedResults($case['workbook']) === $expected)->toBe($case['control'] ?? false)
        ->and(SheetDiff::same(SheetReducer::applyAll($case['workbook'], SheetDiff::diff($case['workbook'], $after)), $after))->toBeTrue();
})->with(fn () => formulaResultCases('reduce'));

it('brings the results the reducer would drop', function (array $case) {
    $ops = SheetDiff::diff($case['a'], $case['b']);

    expect($ops)->toBe($case['ops'])
        ->and(SheetDiff::same(SheetReducer::applyAll($case['a'], $ops), $case['b']))->toBeTrue();
})->with(fn () => formulaResultCases('diff'));

it('writes a file without the old number', function () {
    $workbook = ['sheets' => [['name' => 'One', 'cells' => [
        'A1' => ['value' => 1],
        'B1' => ['value' => null, 'formula' => 'A1*2', 'computedValue' => 2],
        'C1' => ['value' => null, 'formula' => 'C2+7', 'computedValue' => 7],
    ]]]];
    $after = SheetReducer::apply($workbook, ['type' => 'set_cell', 'sheet' => 'One', 'address' => 'A1', 'value' => 10]);
    $cells = Agent::read(Agent::toBytes($after))['sheets'][0]['cells'];

    expect($cells['B1']['formula'])->toBe('A1*2')
        ->and($cells['B1']['computedValue'] ?? null)->toBeNull()
        ->and($cells['B1']['value'] ?? null)->toBeNull()
        ->and($cells['C1']['computedValue'])->toBe(7);
});

/** The same numbers in the three packages. */
function formulaResultRandom(int $state): Closure
{
    return static function (int $n) use (&$state): int {
        $state = ($state * 1103515245 + 12345) % 2147483648;

        return intdiv($state, 65536) % $n;
    };
}

/** Formulas read the rows above them only, so a pass from the top calculates all. */
function generatedWorkbook(Closure $below): array
{
    $sheets = [];
    foreach (['One', 'Two'] as $name) {
        $cells = [];
        for ($row = 1; $row <= 10; $row++) {
            foreach (['A', 'B', 'C', 'D'] as $column) {
                $kind = $below(10);
                if ($kind < 2) {
                    continue;
                }
                $cells[$column.$row] = $row < 3 || $kind < 5 ? ['value' => $below(50)] : generatedFormula($below, $row);
            }
        }
        $sheets[] = ['name' => $name, 'cells' => $cells];
    }

    return calculatedWorkbook(['sheets' => $sheets]);
}

function generatedFormula(Closure $below, int $row): array
{
    $sheet = static fn (): string => ['One', 'Two'][$below(2)];
    $address = static fn (): string => 'ABCD'[$below(4)].(1 + $below($row - 1));

    return ['value' => null, 'formula' => "{$sheet()}!{$address()}+SUM({$sheet()}!{$address()}:{$address()})"];
}

function calculatedWorkbook(array $workbook): array
{
    $values = $computed = [];
    for ($row = 1; $row <= 10; $row++) {
        foreach ($workbook['sheets'] as $sheet) {
            foreach (['A', 'B', 'C', 'D'] as $column) {
                $cell = $sheet['cells'][$column.$row] ?? null;
                if ($cell === null) {
                    continue;
                }
                $key = $sheet['name'].'!'.$column.$row;
                if (! isset($cell['formula'])) {
                    $values[$key] = $cell['value'];

                    continue;
                }
                expect(preg_match('/^(\w+!\w+)\+SUM\((\w+)!([A-D])(\d+):([A-D])(\d+)\)$/', $cell['formula'], $m))->toBe(1);
                $total = $values[$m[1]] ?? 0;
                foreach (range(min($m[3], $m[5]), max($m[3], $m[5])) as $c) {
                    foreach (range(min((int) $m[4], (int) $m[6]), max((int) $m[4], (int) $m[6])) as $r) {
                        $total += $values["$m[2]!$c$r"] ?? 0;
                    }
                }
                $values[$key] = $computed[$key] = $total;
            }
        }
    }

    return withStoredResults($workbook, $computed);
}

it('keeps right results and round-trips generated workbooks', function () {
    $below = formulaResultRandom(20261231);
    $kept = $dropped = 0;

    for ($n = 0; $n < 150; $n++) {
        $a = generatedWorkbook($below);
        $ops = [];
        for ($left = 1 + $below(3); $left > 0; $left--) {
            $row = 1 + $below(10);
            $op = ['type' => 'set_cell', 'sheet' => ['One', 'Two'][$below(2)], 'address' => 'ABCD'[$below(4)].$row];
            $kind = $below(4);
            if ($kind === 0) {
                $op['type'] = 'clear_cell';
            } elseif ($kind === 1 && $row > 1) {
                $op += generatedFormula($below, $row);
            } else {
                $op['value'] = $below(50);
            }
            $ops[] = $op;
        }

        $after = SheetReducer::applyAll($a, $ops);
        $b = calculatedWorkbook($after);
        $right = storedResults($b);
        $wrong = [];
        foreach (storedResults($after) as $name => $result) {
            if ($result === null) {
                $dropped++;

                continue;
            }
            $kept++;
            if ($result !== $right[$name]) {
                $wrong[$name] = [$result, $right[$name]];
            }
        }

        expect($wrong)->toBe([])
            ->and(SheetDiff::same(SheetReducer::applyAll($a, SheetDiff::diff($a, $b)), $b))->toBeTrue();
    }

    expect($kept)->toBeGreaterThan(1000)->and($dropped)->toBeGreaterThan(300);
});

it('ends on long chains, circles and many overlapping ranges', function () {
    $n = 10_000;
    $cells = ['A1' => ['value' => 1], 'D1' => ['value' => 1]];
    for ($i = 2; $i <= $n; $i++) {
        $cells["A$i"] = ['value' => null, 'formula' => 'A'.($i - 1).'+1', 'computedValue' => $i];
        $cells["B$i"] = ['value' => null, 'formula' => 'B'.($i - 1), 'computedValue' => 0];
        $cells["C$i"] = ['value' => null, 'formula' => "SUM(D\$1:D$i)", 'computedValue' => 1];
    }
    $cells['B2'] = ['value' => null, 'formula' => "B$n+A1", 'computedValue' => 1];
    $a = ['sheets' => [['name' => 'One', 'cells' => $cells]]];

    $start = hrtime(true);
    $after = SheetReducer::applyAll($a, [
        ['type' => 'set_cell', 'sheet' => 'One', 'address' => 'A1', 'value' => 5],
        ['type' => 'set_cell', 'sheet' => 'One', 'address' => 'D1', 'value' => 5],
    ]);
    expect(array_filter(storedResults($after), static fn (mixed $result): bool => $result !== null))->toBe([]);

    $b = withStoredResults($after, array_map(static fn (): int => 7, storedResults($after)));
    expect(count(SheetDiff::diff($a, $b)))->toBe(3 * ($n - 1) + 2)
        ->and((hrtime(true) - $start) / 1e9)->toBeLessThan(60.0);
});
