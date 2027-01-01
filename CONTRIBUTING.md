# Contributing to particle-academy/holy-sheet

Notes for anyone, human or agent, working ON this package's code. How to USE the
package is in [AGENTS.md](./AGENTS.md); what it is, is in [README.md](./README.md).
`CLAUDE.md` is a symlink to this file, so Claude Code reads these notes when it
works in this repo.

This file describes **this repo's code**: its API, its invariants, and the traps
in it. Process rules (publishing, versioning, backports, support lifecycle) live
in the envelope's `RULES.md` and are deliberately not repeated here: a copy in a
repo is frozen on whichever branch you have checked out.

## What this is

A zero-dependency `.xlsx` writer, reader and formula linter for agent-written
spreadsheets, plus an exchange layer (CSV / JSON / Markdown in and out). It is
the **reference implementation** of a contract with two ports:

| | |
|---|---|
| `particle-academy/holy-sheet` (this) | the reference: semantics are decided here |
| `@particle-academy/holy-sheet` (`holy-sheet-js`) | Node/TypeScript port |
| `fancy-holy-sheet` (`holy-sheet-py`) | Python port |

**PHP is normative for behaviour.** When the ports disagree with this package,
they are wrong. That cuts both ways: a behavioural change here is a change the
ports must mirror, and their suites test against this repo's output (see "Byte
parity" below), so a change to the writer's bytes or the linter's labels and
hints breaks their CI until it is ported.

Requires PHP `^8.4` and `ext-zip`. No runtime Composer dependencies.

## The API

Two entry points over the same implementation:

- **`HolySheet\Agent`**, static: `validate`, `validateAndRepair`, `write`,
  `toBytes`, `read`, `describe`, `rows`, `lint`, `fromArray`, `fromCsv`, `dumpJson`,
  `diff`, `reduce`, `opSchema`, `equivalent`, `toolDefinition`, `guide`,
  `convertTemplate`, and the exchange surface `catalog`, `extract`,
  `fromPortable`, `export`, `exportToolDefinition`.
- **`HolySheet\HolySheet`**, an instance (what the Laravel facade resolves),
  plus `fromQuery()` and `HolySheet::VERSION`.

**The input schema is a plain array and must stay one.** The declarative
one-shot schema is the product: an agent emits the whole workbook as one JSON
object, `Schema\Validator` is the gate, and `Schema\Repairer` exists to fix the
loose input a typed constructor would reject. `Schema\Normalizer` turns it into
the internal `Workbook` / `Sheet` / `Cell` / `CellFormat` objects; those are
internal.

### Layout

| Directory | What |
|---|---|
| `src/Schema/` | `Validator`, `Repairer`, `Normalizer`, `Inference`, `FormulaLinter`, `Dumper`, `Theme`, `ColumnWidths` |
| `src/Workbook/` | the internal model |
| `src/Writer/` | `XlsxWriter`, `StylesRegistry`, `ChartXml` |
| `src/Reader/` | `XlsxReader`, `OdsReader`, the part parsers, `FormatSniffer` |
| `src/Ops/` | `SheetDiff`, `SheetReducer`, `SheetOpSchema`: the op log behind `diff` / `reduce` |
| `src/Exchange/` | portable content, CSV / JSON / Markdown, export policy |
| `src/Archive/` | `OfficeTemplate` (xltx / xlsx conversion), `SourceArchive` |
| `src/Laravel/`, `src/Toolkit/` | PHP-only: service provider, facade, artisan command, query adapter; prompt / tool / schema-store layer |
| `skills/holy-sheet.schema.json` | the JSON Schema handed to an LLM as the tool definition |

`Laravel/`, `Toolkit/` and `Schema\Dumper` exist only here. Neither port has
them, and that is deliberate, not an omission to fill in from a port.


The ODS reader enables an aggregate `OdsBudget` before template classification. It counts elements and attributes in each unique parsed part before any tree; malformed markup is scanned conservatively in linear steps. Its fixed `maxOdsElements` and `maxOdsAttributes` defaults are separate from XLSX and do not grow with archive byte limits. Keep the three counters and `reader-ods-shapes.json` in step.

## Invariants

**`HolySheet::VERSION` must equal the newest released heading in
`CHANGELOG.md`.** `VersionIsSingleSourcedTest` fails otherwise. A release bumps
both in the same commit.

**`skills/holy-sheet.schema.json` is one of three byte-identical copies** (the
others are `holy-sheet-js/src/holy-sheet.schema.json` and the Python port's).
Each repo pins its SHA-256 over CRLF-normalised content in a test
(`SchemaSyncTest` here). Edit one copy, edit all three, update all three
constants. `SchemaDescribesTheShippedPackageTest` also fails on a description
that promises a feature in the future tense: the schema is the whole contract an
agent sees, so it describes what ships.

**The XML is built as strings, and the exact bytes are the contract.** Attribute
order, self-closing style and the absence of inter-element whitespace are what
the ports' parity suites compare part by part. A DOM serialiser would own those
decisions and break every fixture in both ports.

**Cells within a row are emitted in ascending column INDEX** (`A..Z, AA, AB,
...`), as OOXML requires of `CT_Row`. `Sheet::rows()` keys a row by the column
LETTER, so `XlsxWriter` sorts with `uksort` on `CellAddress::index`; a plain
`ksort` there is a string sort and writes `A, AA, AB, ..., B, C`. That was the
behaviour until 2026-10-28, and it lost data: a holy-sheet workbook whose row 1
was written `A1, AA1..AE1, B1..Z1`, imported into Google Sheets and exported
again, kept only `A1` in that row. Google Sheets drops the rest of a row
silently after the first out-of-order cell. (LibreOffice 26.2 kept every cell in
either order; Excel was not measured.) Both ports mirror the index order
byte-for-byte, pinned by `WideRowCellOrderTest` here and the ports' `wide`
parity fixtures.

**The container is not deterministic here, and does not need to be.** The
writer goes through `ZipArchive` (DEFLATE, real mtimes). Parity is defined on
the PARTS, never the zip.

**Every XML part is parsed through `Archive\PartXml`, which refuses a `DOCTYPE`.**
A spreadsheet part never legitimately carries one, and an internal DTD subset is
the entry point for entity expansion. **A refusal raises
`UnsupportedFormatException`** (`refusedPart()`), from any part. Until 2.11.5 it
looked like malformed XML instead, so a worksheet with a DOCTYPE read as an
EMPTY sheet and the caller could not tell. Malformed XML is not a refusal and
still fails quietly (`false` / `null`), so each caller keeps its own handling of
a part it cannot parse. A part a relationship points at that is MISSING raises
`MissingPartException` (see below). A test fails if
`src/` parses XML anywhere else.

Don't replace the check with a search of the bytes for `<!DOCTYPE`. That search
does not see every way a part can be encoded, and it refuses a real cell whose
CDATA holds an HTML page. `prologDeclaresDoctype()` reads only the prolog, and the
parsed document's own `doctype` is what decides. `DoctypeRefusalTest` and
`PartXmlTest` hold the cases.

**Stored results are dropped once, after all the ops** (`src/Ops/StoredResults.php`). It compares the
workbook before with the one after and follows the changes through `Dependents.php`.
What one formula reads comes from `FormulaInputs.php`: a function that is not in its table
counts as reading whatever changed, so add a function there only when its result
depends on nothing but its arguments. `diff` appends the results `reduce` would
drop. The three packages must drop the same ones: the cases are in
`formula-result-cases.json`, one file with one content in each repo, pinned by hash.

**What would keep the parser busy is counted by `src/Archive/TagLimit.php`, before the parse.** It is the
same class in last-word and dark-slide: only the namespace, the imports and `refuse()` are ours, so a fix there is
copied here line for line, and the other way. The cases all of them share are in
`attribute-limit-cases.json`, one file with one content in each repo. A part that is
parsed again, for a second sheet or to tell a template from a document, is counted
again: call `ReadLimits` `elements()` or `part()` once for each.

**Read limits are counted BEFORE a part is parsed, never after.**
`ReadLimits::worksheetPart()`, `sharedStringsPart()` and `stylesPart()` stream the part through
`PartXml::stream()` (XMLReader, no tree) and run before `PartXml::simple()`.
Don't move a count onto the parsed `SimpleXMLElement`: libxml builds the whole
tree first, outside PHP's `memory_limit`, so a 500,000-row sheet reached 6.1 GB
under `memory_limit=512M` before a post-parse count could refuse it. The stream
matches what SimpleXML property access reads (the first unprefixed `cols` /
`sheetData`, unprefixed children), and the shared `read-options/cases.json`
pins the counts in all three ports. Every limit, archive ones included, is set
through `read()`/`describe()`'s `limits` (and `holy-sheet.limits` in Laravel).
A part `stream()` reports malformed is recounted with `PartXml::scanTags()`, a
byte tokenizer ported from holy-sheet-js `scanXml`: XMLReader's view of a
malformed part changes with libxml (2.9.14 on CI delivered none of a truncated
part's elements; 2.11.9 delivered all), so never trust its count there.

**Everything that is not a cell, a string or a style is counted by `src/Reader/StructureCount.php`.**
Its tables name the elements a reader expects in each place and are the same in all
three ports; an element that is not in them, a second one where one is expected, and
anything inside those count toward `maxStructureElements`. When the reader starts to
read a new element of a sheet, a string or a style, add it to the tables in all three
ports, or an ordinary file will be charged for it. A new part goes through
`ReadLimits::part()` before it is parsed. The shared cases are `structureLimits` in the PHP
repo's `read-options/cases.json`.

**`[Content_Types].xml` is checked before anything else is read.** Declarations
decide which other refusals apply, so a `DOCTYPE` there refuses the whole package
(`refusedDeclaration()`) rather than reading as a package that declares nothing.

**Relationship targets resolve per OPC, in one place.** `RelsParser::resolve($source,
$target)`: relative to the directory of the part that OWNS the relationship, or
package-absolute when the target starts with `/` (openpyxl and LibreOffice write
those; Excel writes relative). Before this was one function, the worksheet lookup
handled `/` and the comments / drawing / chart / table lookups did not, so an
openpyxl workbook lost every comment and chart with no error, and both ports
lost every SHEET. A sheet's rels part is `RelsParser::relsPathOf()` of its part,
never `sheet{N}`. External relationships are never parts. A relationship whose
part is missing raises `MissingPartException`; never `continue` past one. Shared
cases: `tests/fixtures/rels-targets/` (`php generate.php` rebuilds the packages,
which three suites read).

**Dates follow the workbook's date system.** `<workbookPr date1904="1"/>` (or
`"true"`) moves the epoch from 1899-12-30 to 1904-01-01; `Workbook::$date1904`
carries it to `WorkbookSchema`, which converts a date-formatted cell's value AND
its formula's cached value (`computedValue`) to ISO strings. The writer always
writes the 1900 system, and `Normalizer` turns an ISO `computedValue` on a date
cell back into a serial, so describe() output round-trips.

**A column's `format` code is carried as `formatCode` with no displayFormat**,
the same shape as a foreign code read from a file, so `StylesRegistry` emits it
verbatim. The column type still coerces the value (a `date` column's strings
become serials) through the type-derived format `Normalizer` keeps beside it.

**A currency is never returned without its name.** Every consumer reads
`displayFormat: "currency"` with no `currency` as US dollars, so `NumFmtParser`
returns the triple only for a code it can name and that the writer writes the
same way. Every other code comes back verbatim as `formatCode`, with `currency`
beside it (and no `displayFormat`) when the code is certain about it. The cases
are holy-sheet's `tests/fixtures/num-fmt/cases.json`, run by all three engines.

**A date's `formatCode` beside its `displayFormat` is what is written**, when the
code is of that kind; for numbers `displayFormat` wins. Built-in formats 14 and 22
follow the reader's locale, so they have no code: `builtinFormat` carries the number.

**A data validation is returned only when the schema can say the same thing.** The
`DataValidationsParser` drops the rest and must never approximate one. Rules are counted against
`maxDataValidations` before one is built. The cases are holy-sheet's
`tests/fixtures/data-validations/cases.json`, run by all three engines.

**What a file can multiply is counted before it is built, and in steps that grow
with the file.** A repeat count, a span, a shared string, a part two sheets name:
each is a few bytes that ask for any amount of work. A new one of these needs a
count in the read limits (same name, default and words in all three engines) and a
case in holy-sheet's `tests/fixtures/read-options/cases.json`. A limit does not
excuse a loop over all of one thing for each of another: the `seconds` cases there
are the ones that were slow.

## The formula linter (`Schema\FormulaLinter`)

`Agent::lint()` evaluates every formula and reports cells whose value is an
Excel error, with a hint aimed at an agent fixing its own output. The JS and
Python linters are line-by-line ports of this class.

- **It evaluates while it parses.** There is no AST: each `parse*` method
  computes its value as it consumes tokens. The consequence that matters is lazy
  `IF`: `parseIf` parses every argument (so a syntax error or an unknown function
  anywhere is reported) but evaluates only the condition and the branch it
  selects. The untaken branch is parsed under `$skipping > 0`, in which **every
  evaluating step returns null**: each operator, `callFunction`, and
  `resolveRefOrRange` (which reads no cell and raises no `#REF!`). A new
  operator or value source must honour `$skipping`, or an untaken branch starts
  reporting errors again.
- **A computed error stops the parse where it arises.** `=1/0+(` is `#DIV/0!`,
  not a syntax error. Only an error the IF condition *evaluates to* is deferred
  until the whole `IF` has parsed.
- **Precedence, loosest first:** comparison, `&`, `+ -`, `* /`, `^`
  (left-associative), unary `- +`, postfix `%`. So `=-2^2` is 4 and `=2^3^2` is
  64, as in Excel.
- **The vocabulary is `FUNCTIONS`.** An unknown name is `#NAME?` the moment it
  is seen, before its arguments, whichever branch it sits in. Adding a function
  means adding it to `FUNCTIONS`, `callFunction` and the supported-list hint
  text, in all three repos.
- **`error` is a closed vocabulary consumers switch on**: `#VALUE!`, `#REF!`,
  `#NAME?`, `#DIV/0!`, `#CIRC!`. A syntax error deliberately keeps `#NAME?`;
  `hintName` explains why. The cause (syntax, unknown function, inherited,
  linter fault) is carried in the hint's prefix, via `LinterError::$cause` and
  `$nameCauses`.
- **Hint texts are byte-identical across the three linters**, pinned by literal
  tests in each suite. They contain em dashes (`Division by zero — ...`) and
  the doubled quote `"a""b"`; a hyphen or an edited sentence is a parity
  failure.
- **Expression syntax uses ASCII `ctype_*` classes, except sheet qualifiers.**
  Unquoted sheet qualifiers also accept Unicode letters, numbers and combining
  marks; this does not add Unicode named expressions. A no-break space,
  `é` or `²` outside a text literal is a syntax error. The ports narrowed their
  Unicode-aware character tests to match; keep this side ASCII.
- **Text comparison is `strcmp` on `mb_strtolower`**, i.e. code-point order.
  Excel's own collation is locale-dependent and is not modelled.
- **`ROUND` relies on PHP 8.4's `round()`** giving half-away-from-zero on the
  decimal value (`ROUND(1.005,2)` is 1.01). A guard test pins it. A
  "simpler" `floor($x * 100 + 0.5) / 100` breaks it.
- **The tests observe a value through a division**: `1/(<claim>)` lints clean
  when the claim is TRUE and `#DIV/0!` when it is FALSE (`lintClaim()` in
  `FormulaLinterTest`).

## The agent guide is shipped surface

`agent-guide/professional-workbooks.md` is what `Agent::guide()` returns and what
a model builds from, so it is part of the API. Release checklist:

- [ ] guide reviewed against this release's CHANGELOG

`AgentGuideCoversTheApiTest` fails on a public `Agent` method the guide never
names; it cannot tell whether a new option or behaviour is described, which is
what the review is for. The guide went 2.9.0 to 2.14.0 without one. Edit all
three copies (and holy-sheet-js's `src/agent-guide.json`), then all three hash
constants in the `AgentGuideTest`s.

## Testing

`vendor/bin/pest` (Pest, PHP 8.4+).

`ConformanceTest` runs every `exchange/*` suite in fancy-conformance that names
this package, at the version pinned in `require-dev`; it asserts the pin and a
vacuity floor, so a loader that finds no rows fails rather than passing.
`SpreadsheetConformanceTest` does the same for the `spreadsheet/*` suites.
