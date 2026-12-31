<?php

declare(strict_types=1);

use HolySheet\Agent;
use HolySheet\Exceptions\ArchiveRefused;
use HolySheet\Exceptions\ReadLimitExceeded;
use HolySheet\HolySheet;
use HolySheet\Reader\ReadLimits;

/*
 * How many XML elements a workbook may have besides its cells, strings and
 * styles (`maxStructureElements`), counted before the part that holds them is
 * built. The cases are in `structureLimits` of tests/fixtures/read-options/cases.json,
 * which the three ports of Holy Sheet share; each says how many its file has, so
 * each is refused one below that and read at it.
 */

function stShared(): array
{
    return json_decode((string) file_get_contents(__DIR__.'/../fixtures/read-options/cases.json'), true, 512, JSON_THROW_ON_ERROR)['structureLimits'];
}

/** A shared file with other parts, each its pieces as often as said; a part it does not have is added. */
function stFile(string $file, array $parts): string
{
    $path = (string) tempnam(sys_get_temp_dir(), 'structure-');
    copy(__DIR__.'/../fixtures/read-options/'.$file, $path);
    $zip = new ZipArchive();
    $zip->open($path);
    foreach ($parts as $part => $pieces) {
        $zip->addFromString($part, implode('', array_map(static fn (array $p): string => str_repeat($p[0], $p[1]), $pieces)));
        $zip->setCompressionName($part, ZipArchive::CM_DEFLATE, 6);
    }
    $zip->close();
    $bytes = (string) file_get_contents($path);
    unlink($path);

    return $bytes;
}

/** A shared file whose second piece makes that many such elements in all. */
function stOf(string $which, int $elements): string
{
    $case = stShared()[$which];
    $part = array_key_first($case['parts']);
    $case['parts'][$part][1][1] = $elements - $case['besides'];

    return stFile($case['file'], $case['parts']);
}

/** @return list<mixed>|string what refused it, or "read" */
function stAnswer(callable $work): array|string
{
    try {
        $work();
    } catch (ArchiveRefused $e) {
        return [$e::class, $e->reason, $e->limit, $e->max, $e->actual];
    }

    return 'read';
}

function stOver(int $max): array
{
    return [ReadLimitExceeded::class, 'read_limit', 'maxStructureElements', $max, $max + 1];
}

it('counts what is no cell, no string and no style', function (array $case): void {
    $bytes = stFile($case['file'], $case['parts']);
    $n = $case['elements'];

    expect(stAnswer(static fn () => Agent::read($bytes, ['limits' => ['maxStructureElements' => $n - 1]])))->toBe(stOver($n - 1))
        ->and(stAnswer(static fn () => Agent::read($bytes, ['limits' => ['maxStructureElements' => $n]])))->toBe('read');
})->with(fn () => array_map(fn (array $c) => [$c], array_column(stShared()['cases'], null, 'name')));

it('says so in the words the ports share', function (): void {
    expect(fn () => Agent::read(stOf('names', 100), ['limits' => ['maxStructureElements' => 1]]))
        ->toThrow(ReadLimitExceeded::class, stShared()['message']);
});

it('refuses more than the default before it builds one, on every way to read a file', function (): void {
    $default = ReadLimits::DEFAULTS['maxStructureElements'];
    $path = tempnam(sys_get_temp_dir(), 'structure-').'.xlsx';
    $many = stOf('names', 3 * $default);
    memory_reset_peak_usage();
    $before = memory_get_usage();
    $start = microtime(true);
    expect(stAnswer(static fn () => Agent::read($many)))->toBe(stOver($default))
        ->and(microtime(true) - $start)->toBeLessThan(5.0)
        // The part itself is 55 MB in 1,500,000 names; it is held, and not built.
        ->and(memory_get_peak_usage() - $before)->toBeLessThan(200 * 1048576);
    unset($many);

    try {
        file_put_contents($path, $bytes = stOf('names', $default + 1));
        $raised = ['limits' => ['maxStructureElements' => $default + 1]];
        expect(stAnswer(static fn () => Agent::read($bytes)))->toBe(stOver($default))
            ->and(stAnswer(static fn () => Agent::describe($path)))->toBe(stOver($default))
            ->and(stAnswer(static fn () => Agent::describe($path, $raised)))->toBe('read')
            ->and(stAnswer(static fn () => (new HolySheet($raised['limits']))->read($bytes)))->toBe('read')
            ->and(Agent::catalog($bytes)['refused'] ?? null)->toBe(['reason' => 'read_limit'])
            ->and(Agent::extract($bytes)['refused'] ?? null)->toBe(['reason' => 'read_limit'])
            ->and(Agent::export($bytes, 'csv', null, ['allow' => ['csv']])['refused']['cause'] ?? null)->toBe('read_limit')
            ->and(count(Agent::read(stOf('names', $default))['definedNames']))->toBe($default - stShared()['names']['besides']);
    } finally {
        @unlink($path);
    }
});

it('holds a template conversion to it, which parses the content of an .ots', function (): void {
    $default = ReadLimits::DEFAULTS['maxStructureElements'];
    expect(stAnswer(static fn () => Agent::convertTemplate(stOf('template', $default))))->toBe('read')
        ->and(stAnswer(static fn () => Agent::convertTemplate(stOf('template', $default + 1))))->toBe(stOver($default));
});

it('reads a large workbook that has all of it as it did', function (): void {
    // 50 sheets, 5,000 comments, 10,000 hyperlinks and 20 charts of 5,000 points,
    // each with its values and its labels kept as Excel keeps them: 463,000 elements.
    $m = 'xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"';
    $r = 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"';
    $type = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/';
    $rels = static fn (array $of): array => [['<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        .implode('', array_map(static fn (string $id, array $to): string => '<Relationship Id="'.$id.'" Type="'.$type.$to[0].'" Target="'.$to[1].'"'.(isset($to[2]) ? ' TargetMode="External"' : '').'/>', array_keys($of), $of))
        .'</Relationships>', 1]];
    $points = implode('', array_map(static fn (int $i): string => "<c:pt idx=\"{$i}\"><c:v>{$i}</c:v></c:pt>", range(0, 4999)));
    $chart = '<c:chartSpace xmlns:c="http://schemas.openxmlformats.org/drawingml/2006/chart"><c:chart><c:plotArea><c:lineChart><c:grouping val="standard"/><c:ser><c:idx val="0"/><c:order val="0"/>'
        .'<c:cat><c:strRef><c:f>S1!$A$1:$A$5000</c:f><c:strCache><c:ptCount val="5000"/>'.$points.'</c:strCache></c:strRef></c:cat>'
        .'<c:val><c:numRef><c:f>S1!$B$1:$B$5000</c:f><c:numCache><c:formatCode>General</c:formatCode><c:ptCount val="5000"/>'.$points.'</c:numCache></c:numRef></c:val></c:ser></c:lineChart></c:plotArea></c:chart></c:chartSpace>';
    $anchor = '<xdr:twoCellAnchor><xdr:from><xdr:col>3</xdr:col><xdr:colOff>0</xdr:colOff><xdr:row>1</xdr:row><xdr:rowOff>0</xdr:rowOff></xdr:from><xdr:to><xdr:col>11</xdr:col><xdr:colOff>0</xdr:colOff><xdr:row>17</xdr:row><xdr:rowOff>0</xdr:rowOff></xdr:to>'
        .'<xdr:graphicFrame macro=""><a:graphic><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/chart"><c:chart xmlns:c="http://schemas.openxmlformats.org/drawingml/2006/chart" '.$r.' r:id="rId1"/></a:graphicData></a:graphic></xdr:graphicFrame><xdr:clientData/></xdr:twoCellAnchor>';
    $parts = $sheets = $of = [];
    for ($n = 1; $n <= 50; $n++) {
        $sheets[] = "<sheet name=\"S{$n}\" sheetId=\"{$n}\" r:id=\"s{$n}\"/>";
        $of["s{$n}"] = ['worksheet', "worksheets/big{$n}.xml"];
        $own = ['c' => ['comments', "../bigComments{$n}.xml"]];
        $rows = $links = $comments = '';
        for ($i = 1; $i <= 200; $i++) {
            $rows .= "<row r=\"{$i}\"><c r=\"A{$i}\"><v>{$i}</v></c></row>";
            $links .= "<hyperlink ref=\"A{$i}\" r:id=\"l{$i}\"/>";
            $own["l{$i}"] = ['hyperlink', "https://example.com/{$i}", true];
            if ($i <= 100) {
                $comments .= "<comment ref=\"A{$i}\" authorId=\"0\"><text><r><rPr><b/><sz val=\"9\"/><color indexed=\"81\"/><rFont val=\"Tahoma\"/><family val=\"2\"/></rPr><t>Note {$i}</t></r></text></comment>";
            }
        }
        if ($n <= 20) {
            $own['d'] = ['drawing', "../drawings/big{$n}.xml"];
            $parts["xl/drawings/big{$n}.xml"] = [['<xdr:wsDr xmlns:xdr="http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main">'.$anchor.'</xdr:wsDr>', 1]];
            $parts["xl/drawings/_rels/big{$n}.xml.rels"] = $rels(['rId1' => ['chart', "../charts/big{$n}.xml"]]);
            $parts["xl/charts/big{$n}.xml"] = [[$chart, 1]];
        }
        $parts["xl/worksheets/big{$n}.xml"] = [["<worksheet {$m} {$r}><sheetData>{$rows}</sheetData><hyperlinks>{$links}</hyperlinks></worksheet>", 1]];
        $parts["xl/worksheets/_rels/big{$n}.xml.rels"] = $rels($own);
        $parts["xl/bigComments{$n}.xml"] = [["<comments {$m}><authors><author>Ann</author></authors><commentList>{$comments}</commentList></comments>", 1]];
    }
    $parts['xl/workbook.xml'] = [["<workbook {$m} {$r}><sheets>".implode('', $sheets).'</sheets></workbook>', 1]];
    $parts['xl/_rels/workbook.xml.rels'] = $rels($of);

    $bytes = stFile('every-part.xlsx', $parts);
    $read = Agent::read($bytes);
    expect(array_column($read['sheets'], 'name'))->toBe(array_map(static fn (int $n): string => "S{$n}", range(1, 50)))
        ->and(array_sum(array_map(static fn (array $s): int => count($s['cells']), $read['sheets'])))->toBe(10000)
        ->and(array_sum(array_map(static fn (array $s): int => count(array_filter($s['cells'], static fn (array $c): bool => isset($c['comment']))), $read['sheets'])))->toBe(5000)
        ->and(array_sum(array_map(static fn (array $s): int => count($s['charts'] ?? []), $read['sheets'])))->toBe(20)
        // It is a big part of the default, so that a lower one would refuse it.
        ->and(stAnswer(static fn () => Agent::read($bytes, ['limits' => ['maxStructureElements' => 460000]])))->toBe(stOver(460000));
});
