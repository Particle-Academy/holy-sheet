<?php

declare(strict_types=1);

namespace HolySheet;

use HolySheet\Reader\ReadLimits;
use HolySheet\Schema\DumpOptions;

/**
 * Holy Sheet — main entry point.
 *
 * The full xlsx writing surface, exposed as both static methods (for
 * direct PHP use) and instance methods (for the Laravel facade and
 * dependency-injection consumers). Every method is a thin wrapper over
 * the underlying services in `HolySheet\Schema\*` and `HolySheet\Writer\*`.
 *
 * Laravel apps get the same surface via the facade:
 *
 *   use HolySheet\Laravel\Facades\HolySheet;
 *   HolySheet::write($schema, $path);
 *   $bytes = HolySheet::toBytes($schema);
 *   $errors = HolySheet::validate($schema);
 *
 * The singleton bound by `HolySheetServiceProvider` resolves through the
 * facade, so this class is what your application's pipelines see.
 */
final class HolySheet
{
    public const VERSION = '2.20.3';

    /** @var array<string,int> */
    private readonly array $limits;

    /**
     * Defaults for this instance's reads, which a call's own `limits` option
     * overrides key by key. The Laravel provider passes the `holy-sheet.limits`
     * and `holy-sheet.query_limit` config. A bad limit refuses here, when the
     * instance is made, not on the first read.
     *
     * @param  array<string,int>  $limits  any of the nine read limits (ReadLimits::DEFAULTS + ReadLimits::ARCHIVE_DEFAULTS)
     * @param  int|null  $queryLimit  fromQuery()'s row cap when a call passes no `limit` (default 5000)
     */
    public function __construct(array $limits = [], private readonly ?int $queryLimit = null)
    {
        ReadLimits::from($limits);
        if ($queryLimit !== null && $queryLimit < 1) {
            throw new \InvalidArgumentException('[holy-sheet] query_limit must be a positive integer');
        }
        $this->limits = $limits;
    }

    /**
     * @param  array<string,mixed>  $options
     * @return array<string,mixed>
     */
    private function withLimits(array $options): array
    {
        if ($this->limits === []) {
            return $options;
        }
        $given = $options['limits'] ?? [];
        $options['limits'] = is_array($given) ? $given + $this->limits : $given;

        return $options;
    }

    /* ------------------------------------------------------------------ */
    /* Instance API (used by the Facade + DI consumers)                    */
    /* ------------------------------------------------------------------ */

    /**
     * Validate a schema without writing anything.
     *
     * @param  array<string,mixed>  $schema
     * @return list<array{path:string,expected:string,got:string,value:mixed,hint:string}>  empty list = valid
     */
    public function validate(array $schema): array
    {
        return Agent::validate($schema);
    }

    /**
     * Write a workbook to disk. Throws SchemaException on validation failure.
     *
     * @param  array<string,mixed>  $schema
     * @param  array{formulas?: 'promote'|'explicit'}  $options  Agent::write()'s
     * @return array{path:string,bytes:int,sheets:int}
     */
    public function write(array $schema, string $path, array $options = []): array
    {
        return Agent::write($schema, $path, $options);
    }

    /**
     * Return the xlsx bytes without writing to disk.
     *
     * @param  array<string,mixed>  $schema
     * @param  array{formulas?: 'promote'|'explicit'}  $options  Agent::write()'s
     */
    public function toBytes(array $schema, array $options = []): string
    {
        return Agent::toBytes($schema, $options);
    }

    /**
     * JSON Schema describing the input format. Drop into Anthropic
     * `tool_use`, OpenAI function-calling, or any framework that
     * consumes JSON Schema.
     *
     * @return array<string,mixed>
     */
    public function toolDefinition(): array
    {
        return Agent::toolDefinition();
    }

    /**
     * Round-trip an existing xlsx file back to a Holy Sheet schema.
     * Stubbed today; lands in 1.1 alongside the formula+style readers.
     *
     * @return array<string,mixed>
     */
    public function describe(string $path, array $options = []): array
    {
        return Agent::describe($path, $this->withLimits($options));
    }

    /**
     * {@see Agent::read()}: bytes or a path back to a schema, under this
     * instance's limits.
     *
     * @param  array{sheet?: string, limits?: array<string,int>, source?: 'bytes'|'path'}  $options
     * @return array<string,mixed>
     */
    public function read(string $bytesOrPath, array $options = []): array
    {
        return Agent::read($bytesOrPath, $this->withLimits($options));
    }

    /**
     * {@see Agent::rows()}: a read sheet as rows of values in column order.
     *
     * @param  array<string,mixed>  $sheet
     * @param  array<string,mixed>  $options
     * @return list<list<mixed>>
     */
    public function rows(array $sheet, array $options = []): array
    {
        if (! array_key_exists('maxCells', $options) && isset($this->limits['maxCells'])) {
            $options['maxCells'] = $this->limits['maxCells'];
        }

        return Agent::rows($sheet, $options);
    }

    /** {@see Agent::convertTemplate()}: .xltx/.ots to .xlsx/.ods and back. */
    public function convertTemplate(string $bytesOrPath, ?string $to = null, array $options = []): string
    {
        return Agent::convertTemplate($bytesOrPath, $to, $options);
    }

    /**
     * Validate a schema and apply conservative repairs in one call.
     *
     * @param  array<string,mixed>  $schema
     * @return array{schema:array<string,mixed>,errors:list<array<string,mixed>>,repairs:list<string>}
     */
    public function validateAndRepair(array $schema): array
    {
        return Agent::validateAndRepair($schema);
    }

    /**
     * Build a schema from a flat array of rows + optional headers.
     *
     * @param  list<list<mixed>>  $rows
     * @param  list<string>|null  $headers
     * @param  array<string,mixed>  $options
     * @return array<string,mixed>
     */
    public function fromArray(array $rows, ?array $headers = null, string $sheetName = 'Sheet 1', array $options = []): array
    {
        return Agent::fromArray($rows, $headers, $sheetName, $options);
    }

    /**
     * Build a schema from a CSV string OR file path.
     *
     * @param  array<string,mixed>  $options
     * @return array<string,mixed>
     */
    public function fromCsv(string $csvOrPath, array $options = []): array
    {
        return Agent::fromCsv($csvOrPath, $options);
    }

    /**
     * Build a schema from an Eloquent / Query Builder / Collection.
     * Laravel-only — delegates to `HolySheet\Laravel\Helpers\QueryAdapter`.
     *
     * @param  mixed  $source  Eloquent Builder, Query Builder, Collection, or iterable
     * @param  list<string>|array<string,string>|null  $columns
     * @param  array<string,mixed>  $options
     * @return array<string,mixed>
     */
    public function fromQuery(mixed $source, array|null $columns = null, array $options = []): array
    {
        if (! array_key_exists('limit', $options) && $this->queryLimit !== null) {
            $options['limit'] = $this->queryLimit;
        }

        return \HolySheet\Laravel\Helpers\QueryAdapter::fromQuery($source, $columns, $options);
    }

    /**
     * Evaluate every formula and report cells that produce Excel errors.
     *
     * @param  array<string,mixed>  $schema
     * @return list<array{sheet:string,address:string,formula:string,error:string,hint:string}>
     */
    public function lint(array $schema): array
    {
        return Agent::lint($schema);
    }

    /**
     * Serialize a schema to JSON — the read-tool counterpart to describe().
     * describe() returns an existing file's shape; dumpJson() returns its
     * full cell-level content (values + formulas) for targeted edits.
     *
     * @param  array<string,mixed>  $schema
     */
    public function dumpJson(array $schema, ?DumpOptions $opts = null): string
    {
        return Agent::dumpJson($schema, $opts);
    }

    /** Package version (stable when tagged). */
    public function getVersion(): string
    {
        return self::VERSION;
    }

    /* ------------------------------------------------------------------ */
    /* Static aliases for non-Laravel / no-DI direct use                   */
    /* ------------------------------------------------------------------ */

    /** Static alias for {@see version()}. */
    public static function version(): string
    {
        return self::VERSION;
    }

    /**
     * Static convenience matching the original signature
     * (`HolySheet::write($path, $schema)`). Note the swapped argument
     * order vs the instance method — kept for backwards-compat with
     * 0.2.0 callers. Prefer the facade (`HolySheet::write($schema, $path)`)
     * in new code.
     *
     * @param  array<string,mixed>  $schema
     * @return array{path:string,bytes:int,sheets:int}
     */
    public static function writeFile(string $path, array $schema): array
    {
        return Agent::write($schema, $path);
    }
}
