<?php

declare(strict_types=1);

use HolySheet\Exchange\CodeFormat;
use HolySheet\Exchange\Extractor;
use HolySheet\Exchange\Portable;

/**
 * A cell with a raw `formatCode` in document exchange: the closest portable
 * format, what the file shows, and a report only where the two differ.
 */
function exchanged(mixed $value, array $format): array
{
    $got = Extractor::toPortable(['sheets' => [['name' => 'S', 'cells' => ['A1' => ['value' => $value, 'format' => $format]]]]], 'S!A1');
    expect($got['ok'])->toBeTrue();
    expect(Portable::validateContent($got['content']))->toBe(['ok' => true]);
    $cell = $got['content']['items'][0]['rows'][0]['cells'][0];

    return [$cell['format'] ?? null, $cell['text'] ?? null, array_column($got['content']['report']['approximated'], 'kind') === ['format-approximated']];
}

it('gives a number the closest portable format and the text the file shows', function (string $code, ?string $currency, int|float $value, array $format, ?string $text, bool $reported) {
    expect(exchanged($value, ['formatCode' => $code] + ($currency === null ? [] : ['currency' => $currency])))->toBe([$format, $text, $reported]);
})->with(function () {
    $n = static fn (int $d): array => ['kind' => 'number', 'decimals' => $d];
    $c = static fn (string $iso, int $d): array => ['kind' => 'currency', 'decimals' => $d, 'currency' => $iso];
    $none = ['kind' => 'number'];

    return [
        'exact: decimals' => ['0.00', null, 12.5, $n(2), '12.50', false],
        'exact: nothing to group' => ['0', null, 999, $n(0), null, false],
        'no separator' => ['0.00', null, 1234.56, $n(2), '1234.56', true],
        'a year' => ['0', null, 2024, $n(0), null, true],
        'brackets, positive' => ['#,##0.00;(#,##0.00)', null, 1234.5, $n(2), '1,234.50', false],
        'brackets, negative' => ['#,##0.00;(#,##0.00)', null, -1234.5, $n(2), '(1,234.50)', true],
        'currency, positive' => ['"$"#,##0.00_);[Red]("$"#,##0.00)', 'USD', 1234.56, $c('USD', 2), '$1,234.56', false],
        'currency, negative' => ['"$"#,##0.00_);[Red]("$"#,##0.00)', 'USD', -1234.56, $c('USD', 2), '($1,234.56)', true],
        'colour alone' => ['#,##0;[Red]-#,##0', null, -5, $n(0), null, true],
        'sign with a locale' => ['[$NZ$-1409]#,##0.00', 'NZD', 5, $c('NZD', 2), 'NZ$5.00', true],
        'sign after' => ['#,##0.00 "€"', 'EUR', 1234.5, $c('EUR', 2), '1,234.50 €', true],
        'a sign nobody can name' => ['"kr"#,##0', null, 1234, $n(0), 'kr1,234', true],
        'words' => ['0 "kg"', null, 5, $n(0), '5 kg', true],
        'escaped character' => ['0\ \k\g', null, 5, $n(0), '5 kg', true],
        'accounting' => ['_(* #,##0.00_);_(* \(#,##0.00\);_(* "-"??_);_(@_)', null, 1234.5, $n(2), '1,234.50', false],
        'accounting, zero' => ['_(* #,##0.00_);_(* \(#,##0.00\);_(* "-"??_);_(@_)', null, 0, $n(2), '-', true],
        'percentage' => ['0.00 %', null, 0.125, ['kind' => 'percent', 'decimals' => 2], '12.50 %', true],
        'percentage, exact' => ['0.0%;-0.0%', null, -0.125, ['kind' => 'percent', 'decimals' => 1], '-12.5%', false],
        'optional digits' => ['0.##', null, 1.5, $n(2), null, true],
        'optional digits, all shown' => ['0.##', null, 1.25, $n(2), null, false],
        'leading zeros' => ['00000', null, 42, $n(0), '00042', true],
        'more decimals than there are' => ['0.000000000000', null, 0.5, $n(10), '0.500000000000', true],
        'no minus on nothing' => ['0.0', null, -0.04, $n(1), '0.0', false],
        'a hidden value stays visible' => ['0;;', null, -5, $n(0), null, true],
        'condition' => ['[>=1000]0.0;0.00', null, 5, $n(1), '5.0', true],
        'exponent' => ['0.00E+00', null, 1234.5, $none, null, true],
        'fraction' => ['# ?/?', null, 0.5, $none, null, true],
        'scaling' => ['0.0,', null, 1234, $none, null, true],
        'digits split by text' => ['000\-000', null, 123456, $none, null, true],
        'no digits' => ['"Paid"', null, 5, $none, null, true],
        'General and a word' => ['General "kg"', null, 5, $none, null, true],
        'unclosed text' => ['0.00"kg', null, 5, $none, null, true],
        'not UTF-8' => ["0.00\xFF", null, 5, $none, null, true],
    ];
});

it('uses displayFormat when a cell has both, as the writer does', function () {
    expect(exchanged(1234.5, ['displayFormat' => 'number', 'decimals' => 1, 'formatCode' => '0.000']))
        ->toBe([['kind' => 'number', 'decimals' => 1], '1,234.5', false]);
});

it('reports a date whose own layout is not carried', function () {
    expect(exchanged('2026-10-27', ['displayFormat' => 'date', 'formatCode' => 'dd/mm/yyyy']))->toBe([['kind' => 'date'], null, true]);
    expect(exchanged('2026-10-27', ['displayFormat' => 'date']))->toBe([['kind' => 'date'], null, false]);
});

it('takes invisible characters out of the words of a format', function () {
    expect(exchanged(5, ['formatCode' => "0\" k\u{200B}g\""])[1])->toBe('5 kg');
});

it('reads a hostile code in time that grows with its length', function (string $piece) {
    $start = hrtime(true);
    CodeFormat::of(str_repeat($piece, 200_000), null, -1.5);
    expect((hrtime(true) - $start) / 1e9)->toBeLessThan(3.0);
})->with(['[', '"', '0', '#,', ';', '[Red]', '_', '\\', '*', '.', '"a"']);
