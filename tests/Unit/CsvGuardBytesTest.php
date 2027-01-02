<?php

declare(strict_types=1);

use HolySheet\Exchange\Csv;

it('decides from the leading bytes and preserves the complete field', function (string $value, bool $escape): void {
    $result = Csv::toCsv(['rows' => [['cells' => [['t' => 'string', 'v' => $value]]]]]);
    expect($result['text'])->toBe(($escape ? "'" : '').$value."\r\n")
        ->and($result['report']['approximated'])->toBe($escape
            ? [['kind' => 'csv-escaped', 'count' => 1, 'where' => ['/rows/0/cells/0']]]
            : []);
})->with([
    'control prefix and an invalid tail' => ["\x01=A1\xFF", true],
    'invisible prefix and an invalid tail' => ["\xE2\x80\x8B=A1\xFF", true],
    'space prefix and an invalid tail' => ["\xC2\xA0@name\xE9", true],
    'mixed prefix and an invalid tail' => [" \x01=A1\xFF", true],
    'signed prefix and an invalid tail' => ["\x01+A1\xFF", true],
    'direct formula and an invalid tail' => ["=A1\xFF", true],
    'ordinary text with an invalid byte' => ["caf\xE9", false],
    // An invalid byte before a lead is visible text, not an invisible prefix.
    'invalid leading byte' => ["\xFF=A1", false],
    'invalid byte after a control' => ["\x01\xFF=A1", false],
    'incomplete leading sequence' => ["\xE2\x80=A1", false],
]);

it('handles a long prefix without depending on a valid tail', function (string $prefix, string $suffix, bool $escape): void {
    $value = str_repeat($prefix, 100_000).$suffix;
    $start = microtime(true);
    $result = Csv::toCsv(['rows' => [['cells' => [['t' => 'string', 'v' => $value]]]]]);
    expect($result['text'])->toBe(($escape ? "'" : '').$value."\r\n")
        ->and(microtime(true) - $start)->toBeLessThan(1.0);
})->with([
    'controls' => ["\x01", "=1\xFF", true],
    'word joiners' => ["\xE2\x81\xA0", "=1\xFF", true],
    'spaced prose' => [' ', "- item\xE9", false],
    'prefix without a formula' => ["\xE2\x81\xA0", "plain\xE9", false],
]);
