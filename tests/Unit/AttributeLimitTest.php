<?php

declare(strict_types=1);

use HolySheet\Agent;
use HolySheet\Archive\TagLimit;
use HolySheet\Exceptions\ArchiveRefused;
use HolySheet\Exceptions\ReadLimitExceeded;
use HolySheet\Exceptions\UnsupportedFormatException;

/*
 * How many attributes one XML element of a file may have, and how much work its namespaces
 * may be. The cases are in
 * tests/fixtures/attribute-limit-cases.json, one file for the PHP, Node and Python
 * engines of Last Word, Dark Slide and Holy Sheet. What a whole file is held to is in `tagLimits`
 * of tests/fixtures/read-options/cases.json, which the three ports of Holy Sheet share.
 */

function alFixture(): array
{
    return json_decode((string) file_get_contents(__DIR__ . '/../fixtures/attribute-limit-cases.json'), true, 512, JSON_THROW_ON_ERROR);
}

function alPart(array $case, int $count): string
{
    $attributes = implode('', array_map(static fn (int $i): string => str_replace('#', (string) $i, $case['attribute']), range(1, $count)));
    $xml = $case['before'] . str_repeat($case['open'] . $attributes . $case['close'], $case['elements']) . $case['after'];

    return match ($case['encoding']) {
        'utf-8' => $xml,
        'latin-1' => mb_convert_encoding($xml, 'ISO-8859-1', 'UTF-8'),
        'utf-16le' => "\xFF\xFE" . mb_convert_encoding($xml, 'UTF-16LE', 'UTF-8'),
        'utf-16be' => "\xFE\xFF" . mb_convert_encoding($xml, 'UTF-16BE', 'UTF-8'),
    };
}

function alEntry(string $bytes, string $part, ?string $xml = null): string
{
    $path = (string) tempnam(sys_get_temp_dir(), 'attributes-');
    file_put_contents($path, $bytes);
    $zip = new ZipArchive();
    $zip->open($path);
    $found = (string) $zip->getFromName($part);
    if ($xml !== null) {
        $zip->addFromString($part, $xml);
    }
    $zip->close();
    $bytes = (string) file_get_contents($path);
    @unlink($path);

    return $xml === null ? $found : $bytes;
}

/** The file with other bytes for one part. */
function alReplace(string $bytes, string $part, string $xml): string
{
    return alEntry($bytes, $part, $xml);
}

/** @return array{?string, ?string, ?int, ?int} reason, limit, max, actual */
function alAnswer(callable $do): array
{
    try {
        $do();
    } catch (ArchiveRefused $e) {
        return [$e->reason, $e->limit, $e->max, $e->actual];
    } catch (UnsupportedFormatException) {
        return AL_ENCODING;
    }

    return [null, null, null, null];
}

const AL_ENCODING = ['encoding', null, null, null];

const AL_OVER = ['read_limit', 'maxAttributes', 256, 257];

it('counts the attributes of one element as they are written', function (array $case): void {
    $answers = ['ok' => [null, null, null, null], 'limit' => AL_OVER, 'encoding' => AL_ENCODING];

    expect(alAnswer(static fn () => TagLimit::check(alPart($case, 256), 256, PHP_INT_MAX)))->toBe($answers[$case['at256']])
        ->and(alAnswer(static fn () => TagLimit::check(alPart($case, 257), 256, PHP_INT_MAX)))->toBe($answers[$case['at257']]);
    if ($case['at257'] === 'limit') {
        expect(alAnswer(static fn () => TagLimit::check(alPart($case, 257), 257, PHP_INT_MAX)))->toBe($answers['ok']);
    }
})->with(fn () => array_column(array_map(static fn (array $c): array => [$c['name'], [$c]], alFixture()['cases']), 1, 0));

it('says which limit, its value and what the file needs', function (): void {
    expect(static fn () => TagLimit::check('<a' . str_repeat(' a="1"', 1500) . '/>', 1000, PHP_INT_MAX))
        ->toThrow(ReadLimitExceeded::class, 'Spreadsheet refused: one XML element has 1,500 attributes, over the limit of 1,000 attributes (maxAttributes) by 500.');
});

it('checks a long part in the time its length takes', function (string $part): void {
    $start = hrtime(true);
    alAnswer(static fn () => TagLimit::check($part, 256, PHP_INT_MAX));
    expect((hrtime(true) - $start) / 1e9)->toBeLessThan(3.0);
})->with([
    'attributes' => [fn () => '<a' . str_repeat(' a="1"', 1000000) . '/>'],
    'tags in a comment' => [fn () => '<r><!--' . str_repeat('<a' . str_repeat(' a="1"', 300) . '/>', 3000) . '--></r>'],
    'tags in CDATA sections' => [fn () => '<r>' . str_repeat('<![CDATA[<a' . str_repeat(' a="1"', 300) . '/>]]>', 3000) . '</r>'],
    'blanks' => [fn () => '<a' . str_repeat(' ', 5000000) . '/>'],
    'a name' => [fn () => '<a ' . str_repeat('a', 5000000) . '/>'],
    'an open quote' => [fn () => '<a' . str_repeat(' a="1"', 200) . ' a="' . str_repeat(' ', 5000000)],
    'signs' => [fn () => str_repeat('<', 5000000)],
    'elements that declare' => [fn () => '<r>' . str_repeat('<a xmlns="u"><b xmlns:p="u"/></a>', 150000) . '</r>'],
    'elements in elements that declare' => [fn () => '<r xmlns="u">' . str_repeat(str_repeat('<a xmlns:p="u">', 200) . str_repeat('</a>', 200), 1500) . '</r>'],
    'elements that never end' => [fn () => str_repeat('<a xmlns="u">', 400000)],
    'a declaration in a very long element' => [fn () => '<r>' . str_repeat('<a xmlns="u">' . str_repeat('<b>x = y</b>', 90000) . '</a>', 4) . '</r>'],
    'comments that never end' => [fn () => '<r xmlns="u">' . str_repeat('<b/><!-- x', 400000)],
    'declarations without names' => [fn () => '<r>' . str_repeat(' xmlns="u"', 200000) . str_repeat('<', 400000)],
    'UTF-16' => [fn () => "\xFF\xFE<\0a\0" . str_repeat(" \0a\0=\0\"\0\x22\x6F\"\0", 400000) . "/\0>\0"],
]);

/** @param list<array{string, int}> $pieces */
function alPieces(array $pieces, string $encoding = 'utf-8'): string
{
    $xml = '';
    foreach ($pieces as [$text, $times]) {
        $xml .= str_contains($text, '#')
            ? implode('', array_map(static fn (int $i): string => str_replace('#', (string) $i, $text), range(1, $times)))
            : str_repeat($text, $times);
    }

    return $encoding === 'utf-8' ? $xml : "\xFF\xFE" . mb_convert_encoding($xml, 'UTF-16LE', 'UTF-8');
}

it('adds up the namespace declarations in scope', function (array $case): void {
    $part = alPieces($case['pieces'], $case['encoding']);
    $lookups = $case['lookups'];

    expect(TagLimit::check($part, 256, $lookups))->toBe($lookups)
        ->and(TagLimit::check($part, 256, $lookups + 5, 5))->toBe($lookups + 5)
        ->and(alAnswer(static fn () => TagLimit::check($part, 256, $lookups - 1)))->toBe(['read_limit', 'maxNamespaceLookups', $lookups - 1, $lookups]);
})->with(fn () => array_column(array_map(static fn (array $c): array => [$c['name'], [$c]], alFixture()['namespaces']), 1, 0));

it('adds them up the same when a pattern may do little work', function (): void {
    $before = ini_set('pcre.backtrack_limit', '3000');
    try {
        foreach (alFixture()['namespaces'] as $case) {
            expect(TagLimit::check(alPieces($case['pieces'], $case['encoding']), 256, PHP_INT_MAX))->toBe($case['lookups'], $case['name']);
        }
    } finally {
        ini_set('pcre.backtrack_limit', (string) $before);
    }
});

function alShared(): array
{
    return json_decode((string) file_get_contents(__DIR__ . '/../fixtures/read-options/cases.json'), true, 512, JSON_THROW_ON_ERROR)['tagLimits'];
}

function alFile(string $name): string
{
    return (string) file_get_contents(__DIR__ . '/../fixtures/read-options/' . $name);
}

/** The file with `$count` attributes on the first element of one part, its own included. */
function alWiden(string $file, string $part, int $count): string
{
    $xml = alEntry(alFile($file), $part);
    expect(preg_match('/<[A-Za-z][^>]*?(?=\/?>)/', $xml, $tag, PREG_OFFSET_CAPTURE))->toBe(1, $part);
    $more = '';
    for ($i = substr_count($tag[0][0], '='); $i < $count; $i++) {
        $more .= " more{$i}=\"1\"";
    }

    return alReplace(alFile($file), $part, substr_replace($xml, $more, $tag[0][1] + strlen($tag[0][0]), 0));
}

function alParts(): array
{
    $out = [];
    foreach (alShared()['parts'] as $file => $parts) {
        foreach ($parts as $part) {
            $out["{$file} {$part}"] = [$file, $part];
        }
    }

    return $out;
}

it('holds every part it reads to the limit, and reads past it when told', function (string $file, string $part): void {
    $past = alWiden($file, $part, 257);

    expect(Agent::read(alWiden($file, $part, 256)))->toBe(Agent::read(alFile($file)))
        ->and(alAnswer(static fn () => Agent::read($past)))->toBe(AL_OVER)
        ->and(Agent::read($past, ['limits' => ['maxAttributes' => 257]]))->toBe(Agent::read(alFile($file)));
})->with(fn () => alParts());

it('refuses any part that would keep the parser busy, in the time its length takes', function (string $file, string $part): void {
    $bytes = alReplace(alFile($file), $part, alPieces(alFixture()['hostile']['pieces']));
    $start = hrtime(true);

    expect(array_slice(alAnswer(static fn () => Agent::read($bytes)), 0, 3))->toBe(['read_limit', 'maxNamespaceLookups', 268_435_456])
        ->and((hrtime(true) - $start) / 1e9)->toBeLessThan(3.0);
})->with(fn () => alParts());

it('holds a conversion to both limits', function (string $file, string $part): void {
    expect(alAnswer(static fn () => Agent::convertTemplate(alWiden($file, $part, 257))))->toBe(AL_OVER)
        ->and(alAnswer(static fn () => Agent::convertTemplate(alWiden($file, $part, 256))))->toBe([null, null, null, null])
        ->and(alAnswer(static fn () => Agent::convertTemplate(alReplace(alFile($file), $part, alPieces(alFixture()['hostile']['pieces']))))[1])->toBe('maxNamespaceLookups');
})->with(fn () => alShared()['converted']);

it('finds a wide element whatever is before it', function (array $case): void {
    $bytes = alReplace(alFile('every-part.xlsx'), 'xl/worksheets/sheet1.xml', alPieces($case['pieces'], $case['encoding'] ?? 'utf-8'));

    expect(alAnswer(static fn () => Agent::read($bytes)))->toBe($case['refused'] === 'encoding' ? AL_ENCODING : ['read_limit', 'maxAttributes', 256, 300]);
})->with(fn () => array_map(static fn (array $c): array => [$c], array_column(alShared()['hidden'], null, 'name')));

it('says that a part is in an encoding it cannot count', function (): void {
    $bytes = alReplace(alFile('every-part.xlsx'), 'xl/styles.xml', '<?xml version="1.0" encoding="UTF-7"?><r>' . str_repeat(' ', 2000) . '</r>');

    expect(static fn () => Agent::read($bytes))
        ->toThrow(UnsupportedFormatException::class, 'one of its XML parts is in an encoding that spreadsheet files do not use');
});

it('ends a comment that begins <!--> where the parser does, before a DOCTYPE', function (): void {
    $doctype = '<!--><r a="--><!DOCTYPE r><r/>';

    expect(HolySheet\Archive\PartXml::prologDeclaresDoctype($doctype))->toBeTrue()
        ->and(HolySheet\Archive\PartXml::prologDeclaresDoctype('<!--><!DOCTYPE r> --><r/>'))->toBeFalse();
});
