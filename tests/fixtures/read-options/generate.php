<?php

declare(strict_types=1);

/**
 * Builds the read-option fixtures every port reads: `php generate.php`.
 *
 * The packages are hand-assembled rather than written by holy-sheet, so each
 * one holds exactly the shape a case needs (a shared-strings table, a `<row>`
 * past the last cell, a `<col>` past the last column, an ODS repeat) and
 * nothing the writer would add. The expectations in cases.json are written by
 * hand, NOT generated: a fixture that recorded what PHP happened to return
 * would pin the reference's bugs as the contract.
 *
 * The ports read these exact bytes (holy-sheet-js `tests/read-options.test.ts`,
 * holy-sheet-py `tests/test_read_options.py`), so a change here changes three
 * suites. Re-run the script and commit the binaries with the change.
 */

const MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
const XML_HEAD = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';

/** @param array<string,string> $parts  name => bytes, written in this order */
function zipParts(string $path, array $parts, bool $storeFirst = false): void
{
    @unlink($path);
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE) !== true) {
        throw new RuntimeException("cannot create {$path}");
    }
    $first = true;
    foreach ($parts as $name => $body) {
        $zip->addFromString($name, $body);
        if ($first && $storeFirst) {
            $zip->setCompressionName($name, ZipArchive::CM_STORE);
        }
        $first = false;
    }
    $zip->close();
}

/**
 * @param  list<array{name:string,xml:string}>  $sheets
 * @return array<string,string>
 */
function xlsx(array $sheets, ?string $sharedStrings = null): array
{
    $overrides = '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>';
    $workbookSheets = '';
    $rels = '';
    foreach ($sheets as $i => $sheet) {
        $n = $i + 1;
        $overrides .= '<Override PartName="/xl/worksheets/sheet'.$n.'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        $workbookSheets .= '<sheet name="'.$sheet['name'].'" sheetId="'.$n.'" r:id="rId'.$n.'"/>';
        $rels .= '<Relationship Id="rId'.$n.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet'.$n.'.xml"/>';
    }
    if ($sharedStrings !== null) {
        $overrides .= '<Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/>';
        $rels .= '<Relationship Id="rIdS" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings" Target="sharedStrings.xml"/>';
    }

    $parts = [
        '[Content_Types].xml' => XML_HEAD.'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'.$overrides.'</Types>',
        '_rels/.rels' => XML_HEAD.'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
        'xl/workbook.xml' => XML_HEAD.'<workbook xmlns="'.MAIN.'" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>'.$workbookSheets.'</sheets></workbook>',
        'xl/_rels/workbook.xml.rels' => XML_HEAD.'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$rels.'</Relationships>',
    ];
    foreach ($sheets as $i => $sheet) {
        $parts['xl/worksheets/sheet'.($i + 1).'.xml'] = XML_HEAD.'<worksheet xmlns="'.MAIN.'">'.$sheet['xml'].'</worksheet>';
    }
    if ($sharedStrings !== null) {
        $parts['xl/sharedStrings.xml'] = XML_HEAD.$sharedStrings;
    }

    return $parts;
}

$dir = __DIR__;

// Data: 3 rows x 1 column, 3 cells. Summary: 1 row x 2 columns, 2 cells.
zipParts($dir.'/two-sheets.xlsx', xlsx([
    ['name' => 'Data', 'xml' => '<sheetData><row r="1"><c r="A1" t="inlineStr"><is><t>a</t></is></c></row><row r="2"><c r="A2"><v>1</v></c></row><row r="3"><c r="A3"><v>2</v></c></row></sheetData>'],
    ['name' => 'Summary', 'xml' => '<sheetData><row r="1"><c r="A1"><v>1</v></c><c r="B1"><v>2</v></c></row></sheetData>'],
]));

// A <row> element past the last cell still counts as a row the sheet has.
zipParts($dir.'/row-past-cells.xlsx', xlsx([
    ['name' => 'Rows', 'xml' => '<sheetData><row r="1"><c r="A1"><v>1</v></c></row><row r="7" ht="20" customHeight="1"/></sheetData>'],
]));

// A <col> element past the last cell still counts: it is how a reader is made
// to loop over columns nothing occupies.
zipParts($dir.'/col-past-cells.xlsx', xlsx([
    ['name' => 'Cols', 'xml' => '<cols><col min="1" max="40" width="10" customWidth="1"/></cols><sheetData><row r="1"><c r="A1"><v>1</v></c></row></sheetData>'],
]));

// The same under the DEFAULT limits: before 2.13.0 this one element drove the
// column-width reader through two billion iterations.
zipParts($dir.'/col-huge.xlsx', xlsx([
    ['name' => 'Cols', 'xml' => '<cols><col min="1" max="2000000000" width="10" customWidth="1"/></cols><sheetData><row r="1"><c r="A1"><v>1</v></c></row></sheetData>'],
]));

// One cell a row past Excel's last row, and one a column past its last column
// (XFE is column 16,385). The default maxRows / maxColumns refuse them; a raised
// limit reads them, which is what "every limit is configurable" has to mean.
zipParts($dir.'/past-excel-rows.xlsx', xlsx([
    ['name' => 'Rows', 'xml' => '<sheetData><row r="1048577"><c r="A1048577"><v>1</v></c></row></sheetData>'],
]));
zipParts($dir.'/past-excel-columns.xlsx', xlsx([
    ['name' => 'Cols', 'xml' => '<sheetData><row r="1"><c r="XFE1"><v>1</v></c></row></sheetData>'],
]));

// A worksheet and a shared-strings table cut off mid-document. The parser calls
// them malformed and each reads as empty, so a limit counted from the PARSED
// part never saw them; a limit counted while streaming, before the parse, does.
// That is the difference between a limit that bounds memory and one that does
// not: a parser builds its whole tree before it can be asked anything.
$cut = xlsx([['name' => 'Cut', 'xml' => '']]);
$cut['xl/worksheets/sheet1.xml'] = XML_HEAD.'<worksheet xmlns="'.MAIN.'"><sheetData><row r="1">'
    .'<c r="A1"><v>1</v></c><c r="B1"><v>2</v></c><c r="C1"><v>3</v></c>';
zipParts($dir.'/truncated-sheet.xlsx', $cut);
$cutStrings = xlsx(
    [['name' => 'Strings', 'xml' => '<sheetData><row r="1"><c r="A1"><v>1</v></c></row></sheetData>']],
    '<sst xmlns="'.MAIN.'" count="3" uniqueCount="3"><si><t>first</t></si><si><t>second</t></si><si><t>third</t></si>',
);
zipParts($dir.'/truncated-strings.xlsx', $cutStrings);

// Three shared strings, one referenced.
zipParts($dir.'/shared-strings.xlsx', xlsx(
    [['name' => 'Strings', 'xml' => '<sheetData><row r="1"><c r="A1" t="s"><v>0</v></c></row></sheetData>']],
    '<sst xmlns="'.MAIN.'" count="3" uniqueCount="3"><si><t>first</t></si><si><t>second</t></si><si><t>third</t></si></sst>',
));

// ODS: one cell repeated 30 columns across and 40 rows down (1,200 cells from
// one element), then a second table holding one cell.
$ods = '<?xml version="1.0" encoding="UTF-8"?>'
    .'<office:document-content xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0"'
    .' xmlns:table="urn:oasis:names:tc:opendocument:xmlns:table:1.0"'
    .' xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0" office:version="1.3">'
    .'<office:body><office:spreadsheet>'
    .'<table:table table:name="Grid"><table:table-column table:number-columns-repeated="30"/>'
    .'<table:table-row table:number-rows-repeated="40"><table:table-cell table:number-columns-repeated="30" office:value-type="float" office:value="7"><text:p>7</text:p></table:table-cell></table:table-row>'
    .'</table:table>'
    .'<table:table table:name="Other"><table:table-row><table:table-cell office:value-type="string"><text:p>x</text:p></table:table-cell></table:table-row></table:table>'
    .'</office:spreadsheet></office:body></office:document-content>';
zipParts($dir.'/grid.ods', [
    'mimetype' => 'application/vnd.oasis.opendocument.spreadsheet',
    'content.xml' => $ods,
    'META-INF/manifest.xml' => '<?xml version="1.0" encoding="UTF-8"?>'
        .'<manifest:manifest xmlns:manifest="urn:oasis:names:tc:opendocument:xmlns:manifest:1.0" manifest:version="1.3">'
        .'<manifest:file-entry manifest:full-path="/" manifest:media-type="application/vnd.oasis.opendocument.spreadsheet"/>'
        .'<manifest:file-entry manifest:full-path="content.xml" manifest:media-type="text/xml"/>'
        .'</manifest:manifest>',
], true);

/**
 * @param  string  $body  what is inside office:spreadsheet
 * @return array<string,string>
 */
function odsParts(string $body, string $styles = ''): array
{
    return [
        'mimetype' => 'application/vnd.oasis.opendocument.spreadsheet',
        'content.xml' => '<?xml version="1.0" encoding="UTF-8"?>'
            .'<office:document-content xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0"'
            .' xmlns:table="urn:oasis:names:tc:opendocument:xmlns:table:1.0"'
            .' xmlns:style="urn:oasis:names:tc:opendocument:xmlns:style:1.0"'
            .' xmlns:number="urn:oasis:names:tc:opendocument:xmlns:datastyle:1.0"'
            .' xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0" office:version="1.3">'
            .'<office:automatic-styles>'.$styles.'</office:automatic-styles>'
            .'<office:body><office:spreadsheet>'.$body.'</office:spreadsheet></office:body></office:document-content>',
    ];
}

function odsTable(string $rows): string
{
    return '<table:table table:name="T">'.$rows.'</table:table>';
}

$one = '<sheetData><row r="1"><c r="A1"><v>1</v></c></row></sheetData>';
$number = '<table:table-cell office:value-type="float" office:value="1"><text:p>1</text:p></table:table-cell>';

// --- What a file can multiply ------------------------------------------------

// One element each, for 1,200 merged regions and for 17 thousand million.
$span = static fn (int $rows, int $columns): string => odsTable('<table:table-row table:number-rows-repeated="'.$rows.'">'
    .'<table:table-cell table:number-columns-repeated="'.$columns.'" table:number-columns-spanned="2" table:number-rows-spanned="2"/></table:table-row>');
zipParts($dir.'/empty-spans.ods', odsParts($span(40, 30)), true);
zipParts($dir.'/empty-spans-full.ods', odsParts($span(1048576, 16384)), true);

// One number repeated: 1,000,000 cells from one element; then 249,999 copies
// from one element and 1 or 2 more from a second, which makes exactly the
// default maxRepeatedCells and one more than it.
$repeated = static fn (int $rows, int $columns): string => '<table:table-row table:number-rows-repeated="'.$rows.'">'
    .str_replace('<table:table-cell', '<table:table-cell table:number-columns-repeated="'.$columns.'"', $number).'</table:table-row>';
zipParts($dir.'/repeated-million.ods', odsParts(odsTable($repeated(1000, 1000))), true);
zipParts($dir.'/repeated-250000.ods', odsParts(odsTable($repeated(250, 1000).$repeated(1, 2))), true);
zipParts($dir.'/repeated-250001.ods', odsParts(odsTable($repeated(250, 1000).$repeated(1, 3))), true);

// Four bytes of text in 100 cells: 99 copies.
zipParts($dir.'/repeated-text.ods', odsParts(odsTable('<table:table-row table:number-rows-repeated="10">'
    .'<table:table-cell table:number-columns-repeated="10" office:value-type="string"><text:p>abcd</text:p></table:table-cell></table:table-row>')), true);

$spaces = static fn (string $count): string => '<table:table-cell office:value-type="string"><text:p>a<text:s text:c="'.$count.'"/>b</text:p></table:table-cell>';
zipParts($dir.'/spaces.ods', odsParts(odsTable('<table:table-row>'.$spaces('500').$spaces('500').'</table:table-row>')), true);
zipParts($dir.'/spaces-huge.ods', odsParts(odsTable('<table:table-row>'.$spaces('99999999999999999999').'</table:table-row>')), true);

// What LibreOffice writes after the last cell and the last row.
zipParts($dir.'/padding.ods', odsParts(odsTable('<table:table-row>'.$number.'<table:table-cell table:number-columns-repeated="16383"/></table:table-row>'
    .'<table:table-row table:number-rows-repeated="1048575"><table:table-cell table:number-columns-repeated="16384"/></table:table-row>')), true);

zipParts($dir.'/merges.xlsx', xlsx([['name' => 'M', 'xml' => $one.'<mergeCells count="3">'.str_repeat('<mergeCell ref="A1:B2"/>', 3).'</mergeCells>']]));
zipParts($dir.'/column-definitions.xlsx', xlsx([['name' => 'C', 'xml' => '<cols>'.str_repeat('<col min="1" max="5" width="9" customWidth="1"/>', 3).'</cols>'.$one]]));

// A string of six bytes and five characters, in four cells.
zipParts($dir.'/shared-text.xlsx', xlsx(
    [['name' => 'S', 'xml' => '<sheetData><row r="1">'.implode('', array_map(static fn (string $c): string => '<c r="'.$c.'1" t="s"><v>0</v></c>', ['A', 'B', 'C', 'D'])).'</row></sheetData>']],
    '<sst xmlns="'.MAIN.'"><si><t>h'."\u{F6}".'her</t></si></sst>',
));

// Three sheets, all naming the one part, which holds two cells.
$same = xlsx([['name' => 'One', 'xml' => '<sheetData><row r="1"><c r="A1"><v>1</v></c><c r="B1"><v>2</v></c></row></sheetData>']]);
$same['xl/workbook.xml'] = str_replace('</sheets>', '<sheet name="Two" sheetId="2" r:id="rId1"/><sheet name="Three" sheetId="3" r:id="rId1"/></sheets>', $same['xl/workbook.xml']);
zipParts($dir.'/same-part.xlsx', $same);

// 206 elements, 200 of them nothing the reader uses; then 200 after the root's
// end, which a parser goes through as well; then one element with 299
// attributes and a namespace declaration.
zipParts($dir.'/unused-elements.xlsx', xlsx([['name' => 'U', 'xml' => $one.'<extLst>'.str_repeat('<x/>', 200).'</extLst>']]));
$after = xlsx([['name' => 'U', 'xml' => $one]]);
$after['xl/worksheets/sheet1.xml'] .= str_repeat('<x/>', 200);
zipParts($dir.'/elements-after-the-root.xlsx', $after);
$attributes = '';
for ($i = 1; $i < 300; $i++) {
    $attributes .= ' a'.$i.'="'.$i.'"';
}
zipParts($dir.'/many-attributes.xlsx', xlsx([['name' => 'A', 'xml' => $one.'<x xmlns:q="u"'.$attributes.'/>']]));

// Elements inside each other: libxml calls more than 257 malformed, so every port does.
foreach ([100, 1000] as $depth) {
    zipParts($dir.'/nested-'.$depth.'.xlsx', xlsx([['name' => 'N', 'xml' => $one.str_repeat('<x>', $depth).str_repeat('</x>', $depth)]]));
}

// --- Work that has to grow with the file, not with its square -----------------

$whole = '<col min="1" max="16384" width="9" customWidth="1"/>';
zipParts($dir.'/slow-column-definitions.xlsx', xlsx([['name' => 'C', 'xml' => '<cols>'.str_repeat($whole, 16000).'</cols>'.$one]]));
zipParts($dir.'/slow-hidden-columns.xlsx', xlsx([['name' => 'C', 'xml' => '<cols>'.str_repeat('<col min="1" max="16384" hidden="1"/>', 16000).'</cols>'
    .'<sheetData><row r="1"><c r="A1"><v>1</v></c><c r="XFD1"><v>1</v></c></row></sheetData>']]));
zipParts($dir.'/slow-attribute-run.xlsx', xlsx([['name' => 'A', 'xml' => $one.'<x '.str_repeat('x', 100000).'/>']]));
$declared = '';
for ($i = 0; $i < 10000; $i++) {
    $declared .= ($i % 250 === 0 ? ($i > 0 ? '>' : '').'<x' : '').' xmlns:p'.$i.'="u"';
}
zipParts($dir.'/slow-namespaces.ods', odsParts(odsTable('<table:table-row>'.$number.'</table:table-row>').$declared.'>'.str_repeat('<y xmlns:q="v"/>', 4000).str_repeat('</x>', 40)), true);
$formats = xlsx([['name' => 'F', 'xml' => $one]]);
$formats['xl/_rels/workbook.xml.rels'] = str_replace('</Relationships>', '<Relationship Id="rId9" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>', $formats['xl/_rels/workbook.xml.rels']);
$formats['xl/styles.xml'] = XML_HEAD.'<styleSheet xmlns="'.MAIN.'"><numFmts><numFmt numFmtId="200" formatCode="'.str_repeat('0', 200000).'"/></numFmts>'
    .'<cellXfs>'.str_repeat('<xf numFmtId="200"/>', 2000).'</cellXfs></styleSheet>';
zipParts($dir.'/slow-number-format.xlsx', $formats);

$style = static fn (string $name, string $more = ''): string => '<style:style style:name="'.$name.'" style:family="table-cell"'.$more.'/>';
zipParts($dir.'/slow-column-styles.ods', odsParts(odsTable(str_repeat('<table:table-column table:default-cell-style-name="s"/>', 16000)
    .'<table:table-row table:number-rows-repeated="15">'.str_replace('<table:table-cell', '<table:table-cell table:number-columns-repeated="16384"', $number).'</table:table-row>'), $style('s')), true);
$chain = $cells = '';
for ($i = 0; $i < 4500; $i++) {
    $chain .= $style('s'.$i, ' style:parent-style-name="s'.($i + 1).'"');
    $cells .= '<table:table-cell table:style-name="s'.$i.'" office:value-type="float" office:value="1"/>';
}
zipParts($dir.'/slow-style-chain.ods', odsParts(odsTable('<table:table-row>'.$cells.'</table:table-row>'), $chain), true);
$maps = $style('s', ' style:data-style-name="d0"');
for ($i = 0; $i < 6; $i++) {
    $maps .= '<number:number-style style:name="d'.$i.'">'.str_repeat('<style:map style:condition="value()&gt;=0" style:apply-style-name="d'.($i + 1).'"/>', 25).'</number:number-style>';
}
zipParts($dir.'/slow-style-maps.ods', odsParts(odsTable('<table:table-row><table:table-cell table:style-name="s" office:value-type="float" office:value="1"/></table:table-row>'), $maps), true);

// --- What keeps a parser busy ------------------------------------------------

// A workbook with every part the readers of all three ports parse, and an
// OpenDocument one. A test puts something else in one part at a time.
$rels = static function (array $targets): string {
    $out = XML_HEAD.'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
    foreach ($targets as $id => [$type, $target]) {
        $out .= '<Relationship Id="'.$id.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/'.$type.'" Target="'.$target.'"/>';
    }

    return $out.'</Relationships>';
};
$many = '';
for ($i = 2; $i <= 60; $i++) {
    $many .= '<row r="'.$i.'"><c r="A'.$i.'"><v>'.$i.'</v></c></row>';
}
$every = xlsx([['name' => 'S', 'xml' => '']], '<sst xmlns="'.MAIN.'" count="1" uniqueCount="1"><si><t>x</t></si></sst>');
$every['xl/_rels/workbook.xml.rels'] = $rels(['rId1' => ['worksheet', 'worksheets/sheet1.xml'], 'rIdS' => ['sharedStrings', 'sharedStrings.xml'], 'rIdT' => ['styles', 'styles.xml']]);
$every['xl/styles.xml'] = XML_HEAD.'<styleSheet xmlns="'.MAIN.'"><fonts count="2"><font><sz val="11"/></font><font><sz val="11"/><b/></font></fonts>'
    .'<cellXfs count="2"><xf numFmtId="0" fontId="0"/><xf numFmtId="0" fontId="1" applyFont="1"/></cellXfs></styleSheet>';
$every['xl/worksheets/sheet1.xml'] = XML_HEAD.'<worksheet xmlns="'.MAIN.'" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
    .'<sheetData><row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" s="1"><v>1</v></c></row>'.$many.'</sheetData><drawing r:id="rId2"/></worksheet>';
$every['xl/worksheets/_rels/sheet1.xml.rels'] = $rels(['rId1' => ['comments', '../comments1.xml'], 'rId2' => ['drawing', '../drawings/drawing1.xml']]);
$every['xl/comments1.xml'] = XML_HEAD.'<comments xmlns="'.MAIN.'"><authors><author>Ann</author></authors><commentList><comment ref="A1" authorId="0"><text><r><t>note</t></r></text></comment></commentList></comments>';
$every['xl/drawings/drawing1.xml'] = XML_HEAD.'<xdr:wsDr xmlns:xdr="http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"><xdr:twoCellAnchor>'
    .'<xdr:from><xdr:col>3</xdr:col><xdr:colOff>0</xdr:colOff><xdr:row>1</xdr:row><xdr:rowOff>0</xdr:rowOff></xdr:from><xdr:to><xdr:col>11</xdr:col><xdr:colOff>0</xdr:colOff><xdr:row>17</xdr:row><xdr:rowOff>0</xdr:rowOff></xdr:to>'
    .'<xdr:graphicFrame macro=""><a:graphic><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/chart">'
    .'<c:chart xmlns:c="http://schemas.openxmlformats.org/drawingml/2006/chart" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" r:id="rId1"/>'
    .'</a:graphicData></a:graphic></xdr:graphicFrame><xdr:clientData/></xdr:twoCellAnchor></xdr:wsDr>';
$every['xl/drawings/_rels/drawing1.xml.rels'] = $rels(['rId1' => ['chart', '../charts/chart1.xml']]);
$every['xl/charts/chart1.xml'] = XML_HEAD.'<c:chartSpace xmlns:c="http://schemas.openxmlformats.org/drawingml/2006/chart"><c:chart><c:plotArea><c:barChart><c:barDir val="bar"/><c:grouping val="clustered"/>'
    ."<c:ser><c:idx val=\"0\"/><c:order val=\"0\"/><c:tx><c:v>s</c:v></c:tx><c:val><c:numRef><c:f>'S'!\$B\$1:\$B\$2</c:f></c:numRef></c:val></c:ser></c:barChart></c:plotArea></c:chart></c:chartSpace>";
$every['docProps/core.xml'] = XML_HEAD.'<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:creator>Ann</dc:creator></cp:coreProperties>';
zipParts($dir.'/every-part.xlsx', $every);

// Two sheets that name the one part, which is parsed for each.
$twice = $every;
$twice['xl/workbook.xml'] = str_replace('</sheets>', '<sheet name="Again" sheetId="2" r:id="rId1"/></sheets>', $twice['xl/workbook.xml']);
zipParts($dir.'/every-part-twice.xlsx', $twice);

$office = 'urn:oasis:names:tc:opendocument:xmlns:';
foreach (['ods' => '', 'ots' => '-template'] as $extension => $kind) {
    $every = odsParts(odsTable('<table:table-row>'.str_repeat($number, 30).'</table:table-row>'));
    $every['mimetype'] .= $kind;
    $every['styles.xml'] = XML_HEAD.'<office:document-styles xmlns:office="'.$office.'office:1.0" office:version="1.3"><office:styles/></office:document-styles>';
    $every['meta.xml'] = XML_HEAD.'<office:document-meta xmlns:office="'.$office.'office:1.0" xmlns:dc="http://purl.org/dc/elements/1.1/" office:version="1.3"><office:meta><dc:creator>Ann</dc:creator></office:meta></office:document-meta>';
    $every['settings.xml'] = XML_HEAD.'<office:document-settings xmlns:office="'.$office.'office:1.0" office:version="1.3"><office:settings/></office:document-settings>';
    $every['META-INF/manifest.xml'] = XML_HEAD.'<manifest:manifest xmlns:manifest="'.$office.'manifest:1.0" manifest:version="1.3"><manifest:file-entry manifest:full-path="/" manifest:media-type="'.$every['mimetype'].'"/></manifest:manifest>';
    zipParts($dir.'/every-part.'.$extension, $every, true);
}

echo "wrote the read-option fixtures to {$dir}\n";
