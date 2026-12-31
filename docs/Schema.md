# Schema reference

Holy Sheet's input is a single JSON-shaped array describing a workbook. The validator lives at `HolySheet\Schema\Validator` and produces structured errors with `path` / `expected` / `got` / `value` / `hint` fields. The full machine-readable spec is at [`skills/holy-sheet.schema.json`](../skills/holy-sheet.schema.json).

This page is the human-readable companion: every field, every type, every option, with examples.

## Top level

```json
{
  "sheets": [...],          // required — at least one sheet
  "meta": {                 // optional
    "creator": "My App",
    "created": "2026-05-06T10:00:00Z"
  }
}
```

| Field | Required | Description |
|-------|----------|-------------|
| `sheets` | yes | Array of sheet definitions. Must contain at least one. The first sheet is shown when the file opens. |
| `meta.creator` | no | Surfaced in Excel's File → Info pane. |
| `meta.created` | no | ISO-8601 datetime. Defaults to `now()`. |

## Sheet

A sheet has a `name` plus EITHER `columns + rows` (row-oriented, agent-ergonomic) OR `cells` (sparse A1-keyed, fancy-sheets passthrough).

```json
{
  "name": "Q4 Sales",                      // required, ≤31 chars, no /\?*[]:
  "theme": "default",                       // optional: default | business | minimal | plain
  "columns": [...],                         // row-oriented mode: column definitions
  "rows": [...],                            // row-oriented mode: data rows
  "cells": { "A1": {...}, "B2": {...} },    // sparse mode: A1-keyed cells
  "totals": { "Revenue": "sum" },           // optional aggregation row
  "mergedRegions": [{"start": "A1", "end": "C1"}],
  "columnWidths": { "0": 200, "1": 80 },    // 0-based col index → pixels
  "frozenRows": 1,
  "frozenCols": 0
}
```

### Modes

**Row-oriented** is the agent-ergonomic shape. Declare column types once; every row inherits the type's display format.

**Sparse `cells`** is the passthrough for `<Spreadsheet>` exports — keys are A1 references, values are full `CellData` objects. Use this when you have arbitrary cell layout (gaps, mixed types in same column, custom per-cell styling).

## Column

```json
{
  "header": "Revenue",          // required — visible in row 1
  "type": "currency",            // see types below
  "currency": "USD",             // when type=currency
  "decimals": 2,                 // for number/currency/percent
  "format": "0.00 \"units\"",    // power-user: raw Excel format string
  "width": 120                   // pixels
}
```

### Types

| Type | Behavior |
|------|----------|
| `auto` (default) | Infer per cell — strings stay strings, numbers stay numbers, booleans stay booleans |
| `string` | Inline string |
| `number` | Numeric, decimals optional |
| `integer` | Numeric, no decimals |
| `boolean` | TRUE/FALSE |
| `currency` | Numeric + currency format. Set `currency` to ISO code (USD/EUR/GBP/JPY/CNY/INR/AUD/CAD/CHF/KRW + others fall back to ISO prefix). Default decimals = 2. |
| `percent` | Numeric + percent format. Pass raw fraction (`0.124` → 12.4%). Default decimals = 1. |
| `date` | Numeric serial + date format. Accepts ISO strings (`"2026-05-01"`) or `DateTimeInterface`. |
| `datetime` | Numeric serial + datetime format. Same accepted inputs as `date` but preserves time component. |
| `formula` | Cell value is a formula. Use the `CellData` shape for individual formula cells; `formula` column type is reserved for future per-column formula generation. |

## Cell value (in row-oriented mode)

A row is an array of values, one per column. Each value can be:

- **A primitive**: `"North America"`, `4820000`, `0.124`, `true`, `null` — the column's type determines how it's rendered
- **A `CellData` object**: `{ "value": 100, "format": { "bold": true, "color": "#10b981" } }` — overrides the column's defaults for this single cell

### CellData

```json
{
  "value": 4820000,                          // primitive (string/number/bool/null)
  "formula": "SUM(A1:A10)",                  // optional — formula without leading "="
  "computedValue": 4820000,                  // optional — cached result, emitted as <v>
  "format": {                                // optional — see CellFormat
    "bold": true,
    "italic": false,
    "textAlign": "right",
    "displayFormat": "currency",
    "decimals": 2,
    "currency": "USD",
    "color": "#FFFFFF",
    "backgroundColor": "#1F2937",
    "fontSize": 12,
    "borderTop": "#000000",                  // a bare colour is a thin line
    "borderRight": null,
    "borderBottom": { "style": "double", "color": "#000000" },
    "borderLeft": null
  },
  "comment": {                               // optional — see Comment
    "text": "This figure is preliminary",
    "author": "Agent",
    "color": "#f59e0b"
  }
}
```

> **Borders (2.13+):** each side is a bare hex colour, which is a thin line as it
> always was, or `{ "style": ..., "color": ... }` with `style` one of `thin`,
> `medium`, `thick`, `dashed`, `dotted`, `double` (thin when omitted) and `color`
> `#RRGGBB` (black when omitted). `describe()` / `read()` give a thin side back as
> the bare colour and any other style as the object. A style Excel has and this
> list does not (`hair`, `mediumDashDot`, ...) reads as thin.

> **Formula shorthand (1.3+):** a **bare string** cell value beginning with `=` is
> promoted to a real formula cell — `"=SUM(A2:A10)"` is equivalent to
> `{ "value": null, "formula": "SUM(A2:A10)" }`. Promotion applies only to bare
> strings (in `rows` and in the sparse `cells` map). An object cell is always taken
> literally, so `{ "value": "=text" }` is the escape hatch for a genuine leading-`=`
> string, and `{ "formula": "..." }` is respected as-is.
>
> The same holds for numbers: a bare numeric string such as `"+1"` or `"007"` is
> coerced to a number, but an object cell's string value is written as text exactly
> as given, so `{ "value": "007" }` keeps its leading zeros. (A `date` / `datetime`
> display format still turns a string into a date serial.)

## Cells (sparse mode)

```json
"cells": {
  "A1": { "value": "Header", "format": { "bold": true } },
  "B2": { "value": 100 },
  "B3": { "formula": "SUM(B2:B5)", "computedValue": 100 }
}
```

A1 keys must match `^[A-Z]+[1-9][0-9]*$`. Each value follows the `CellData` shape above. Sparse mode means missing addresses are simply absent in the output — perfect for grids with gaps.

## Themes

| Theme | Headers | Body | Totals row |
|-------|---------|------|-----------|
| `default` | Bold white text on dark slate background | Banded rows (alternating fill) | Bold + top border |
| `business` | Bold white on near-black | Banded rows | Bold + top border |
| `minimal` | Bold + bottom border | Plain | Bold + top border |
| `plain` | No formatting | No formatting | No formatting |

Theme defaults are merged with per-column types — a `currency` column under the `default` theme gets BOTH the theme's banded-row fills AND the currency number format.

## Symbolic totals

```json
"totals": {
  "Revenue": "sum",
  "YoY": "avg",
  "Customers": "count",
  "Min Price": "min",
  "Max Price": "max"
}
```

Resolves at write time to `SUM/AVERAGE/COUNT/MIN/MAX` formulas appended in a row below the data, with the totals theme format applied. Keys are column **headers** (not A1 refs) — the package figures out which column letter to point at.

## Merged regions

```json
"mergedRegions": [
  { "start": "A1", "end": "C1" },     // merge title across 3 columns
  { "start": "A2", "end": "A4" }      // merge a label down 3 rows
]
```

## Frozen panes

```json
"frozenRows": 1,    // header row stays visible when scrolling
"frozenCols": 1     // first column stays visible when scrolling sideways
```

## Column widths

```json
"columnWidths": {
  "0": 200,    // column A: 200 pixels
  "2": 80      // column C: 80 pixels
}
```

Keys are 0-based column indexes. The package converts pixels to Excel's character-width unit (Excel uses ~7 pixels per character).

## Hidden sheets, rows and columns

```json
"state": "hidden",          // or "veryHidden" (not unhideable from Excel's UI); omit for visible
"hiddenRows": [3, 4],       // 1-based row numbers
"hiddenColumns": [2]        // 0-based column indexes, as columnWidths uses
```

At least one sheet must stay visible; Excel refuses a workbook with none. `describe()` reads all three back, so a hidden sheet stays hidden through describe -> write.

## Foreign number formats

`format.formatCode` carries a raw Excel number-format code that no `displayFormat` describes (`"# ?/?"`, a custom accounting code). `describe()` reports it for every code it does not recognise, and the writer writes it back verbatim, so it round-trips. A `displayFormat` on the same cell wins, except for dates. At most 255 bytes.

A date has both: `{"displayFormat": "date", "formatCode": "d mmm yyyy"}` says that the value is a date and how it is shown, and the code is what is written, as long as it is a date code of that kind. `builtinFormat: 14` (with `date`) or `22` (with `datetime`) stands for Excel's short date in the reader's own layout, which has no code.

## Placing portable content (`insert`)

A sheet may carry an `insert` list of portable content (`fancyContent: 1`, the format `Agent::extract()` and the other document packages produce), each placed with its top-left cell at `at`:

```json
"insert": [
  { "type": "portable", "at": "B4", "content": { "fancyContent": 1, "items": [ ... ] } }
]
```

`validate()` checks the content (closed objects, limits) and reports a refusal at `sheets[i].insert[j].content`, with the JSON pointer of the bad spot as the error's `value`. `validateAndRepair()` and the write path expand it into ordinary `cells`, `mergedRegions` and `columnWidths`; `validateAndRepair()` returns what each expansion could not carry under `inserts`.

- **Every string is written as `{value: s}`**, so text beginning with `=` stays text and never becomes a formula.
- A cell's `formula` is never written: the cell gets its value, reported `formula-as-value`.
- Tables stack downwards from `at`, one empty row apart; a caption is a string cell above its table. Text, list and image items are not written (`non-table-item`).
- Where an inserted cell and an explicit `cells` entry share an address, the explicit entry wins, as `cells` already wins over `rows`.

`Agent::fromPortable($content, 'B4')` returns the same expansion as a cell map, without a workbook around it.

## Date handling

Pass dates as ISO-8601 strings (`"2026-05-01"`, `"2026-05-01T14:30:00Z"`) OR PHP `DateTimeInterface` objects. Holy Sheet converts to Excel serial numbers (days since 1899-12-30, with time as fractional days).

```json
{ "header": "When", "type": "date" }
// rows: [["2026-05-01"], ["2026-05-02"]]   ← strings
// rows: [[$dateObj]]                         ← DateTime / DateTimeImmutable
```

Don't pass Excel serial numbers directly — let the package convert.

## Validation errors

Every error has the same structured shape:

```json
{
  "path": "sheets[0].rows[2][1]",
  "expected": "number",
  "got": "string",
  "value": "n/a",
  "hint": "Use null for missing values, or change the column type to 'string'."
}
```

Call `Agent::validate($schema)` for a dry-run that returns the error list without writing anything (empty list = valid).

## Validate + repair

`Agent::validateAndRepair($schema)` runs validation and applies conservative repairs in one call:

```php
$result = Agent::validateAndRepair($maybeBrokenSchema);
// $result = ['schema' => array, 'errors' => list<error>, 'repairs' => list<string>]
```

Repair rules (high-confidence only — ambiguous cases are left as errors):

| Rule | Trigger | Repair |
|---|---|---|
| Singular `sheet` | top-level `sheet` exists, `sheets` doesn't | Rename + wrap in array if needed |
| `row` typo | sheet has `row` not `rows` | Rename |
| Object-as-list | `rows` is `{0:…, 1:…}` | Convert to indexed list |
| Stringified numerics | column type=number/integer/currency/percent, value is numeric string | Coerce to int/float |
| Unknown theme | theme not in {default,business,minimal,plain} | Set to `'default'` |
| Missing column type with date values | column type omitted, all values match ISO date regex | Infer `'date'` |
| Whitespace in cell address | A1 keys with leading/trailing whitespace | Trim |

What is **not** repaired (returns error without fix): missing `sheets`, missing sheet `name`, type mismatches outside the stringified-numeric case, anything with multiple plausible interpretations.

## Schema builders

Helpers that produce the schema shape from common inputs:

```php
// From rows + headers (or first row as headers)
$schema = Agent::fromArray($rows, ['Region', 'Revenue']);

// From CSV string or path
$schema = Agent::fromCsv('/tmp/users.csv', ['source' => 'path']);
$schema = Agent::fromCsv("name,age\nAlice,30\nBob,42", ['source' => 'bytes']);

// From an Eloquent / Query / Collection — Laravel facade only
$schema = HolySheet::fromQuery(User::query()->where('subscribed', true));
$schema = HolySheet::fromQuery($builder, ['name' => 'User Name', 'mrr' => 'MRR']);
```

Type inference picks reasonable column types from header names + sample values: `revenue`/`amount`/`cost`/`price` → currency; `rate`/`percent`/`growth` (with values in [0,1]) → percent; `count`/`qty`/`id` → integer; ISO date strings → date/datetime; everything else → `auto`/`string`. For `fromQuery`, Eloquent `$casts` win when present (`decimal:2` → number with 2 decimals, `datetime` → datetime, etc.).

## Formula linting

`Agent::lint($schema)` evaluates every formula and returns cells that produce Excel errors:

```php
$issues = Agent::lint($schema);
// list<{sheet, address, formula, error, hint}>
```

| Error | Trigger |
|---|---|
| `#VALUE!` | Arithmetic on a non-numeric cell (often header-row off-by-one) |
| `#REF!` | Malformed cell reference |
| `#DIV/0!` | Division by zero |
| `#NAME?` | Unknown function or syntax error |
| `#CIRC!` | Circular reference (A → B → A) |

The `hint` field surfaces what went wrong and, for the most common LLM bug (referencing row 1 — the header — instead of row 2 — the first data row), suggests the correct cell.

Supported function vocabulary: `SUM`, `AVERAGE`/`AVG`, `COUNT`, `COUNTA`, `MIN`, `MAX`, `IF`, `ROUND`, `ABS`, `LEN`, `UPPER`, `LOWER`, `CONCAT`/`CONCATENATE`. Anything else returns `#NAME?`. Out of scope: array formulas, dynamic arrays, structured table refs, named ranges.

Agentic loops should call `lint()` *after* validation/repair and *before* writing — if it returns a non-empty list, feed the issues back to the model so it can fix references and retry.

## See also

- [Recipes](./Recipes.md) — concrete end-to-end patterns
- [ReadPath](./ReadPath.md) — `Agent::describe()` / `read()` contract, lossy-fields list, and catalog / extract / export
- [LaravelAdapter](./LaravelAdapter.md) — facade, service provider, artisan command
- [JSON Schema](../skills/holy-sheet.schema.json) — machine-readable spec
- [SKILL](../skills/holy-sheet.md) — agent-facing prompt
