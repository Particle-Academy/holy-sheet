<?php

declare(strict_types=1);

use HolySheet\Agent;

/** Structural Draft-7 keywords exercised by this ordinary read fixture. */
function hiddenToolErrors(mixed $value, array $rule, ?array $root = null, string $path = '$'): array
{
    $root ??= $rule;
    if (isset($rule['$ref'])) {
        $target = $root;
        foreach (explode('/', substr($rule['$ref'], 2)) as $key) $target = $target[$key];
        return hiddenToolErrors($value, $target, $root, $path);
    }
    $errors = [];
    foreach (['oneOf', 'anyOf'] as $key) if (isset($rule[$key])) {
        $matches = count(array_filter($rule[$key], fn ($r) => hiddenToolErrors($value, $r, $root, $path) === []));
        if ($key === 'oneOf' ? $matches !== 1 : $matches === 0) $errors[] = $path.':'.$key;
    }
    $is = fn ($t) => match ($t) {
        'object' => is_array($value) && ($value === [] || !array_is_list($value)),
        'array' => is_array($value) && array_is_list($value), 'null' => $value === null,
        'integer' => is_int($value), 'number' => is_int($value) || is_float($value),
        'string' => is_string($value), 'boolean' => is_bool($value), default => false,
    };
    $types = $rule['type'] ?? [];
    if (is_string($types)) $types = [$types];
    if ($types !== [] && !array_filter($types, $is)) return [...$errors, $path.':type'];
    if (isset($rule['enum']) && !in_array($value, $rule['enum'], true)) $errors[] = $path.':enum';
    if ((is_int($value) || is_float($value)) && ($value < ($rule['minimum'] ?? $value) || $value > ($rule['maximum'] ?? $value))) $errors[] = $path.':bounds';
    if (is_array($value)) {
        foreach ($rule['required'] ?? [] as $key) if (!array_key_exists($key, $value)) $errors[] = $path.'.'.$key.':required';
        if (isset($rule['items'])) foreach ($value as $i => $v) $errors = [...$errors, ...hiddenToolErrors($v, $rule['items'], $root, $path.'['.$i.']')];
        foreach ($value as $key => $v) {
            if (isset($rule['properties'][$key])) $errors = [...$errors, ...hiddenToolErrors($v, $rule['properties'][$key], $root, $path.'.'.$key)];
            elseif (($rule['type'] ?? null) === 'object' && ($rule['additionalProperties'] ?? null) === false) $errors[] = $path.'.'.$key.':additional';
            elseif (is_array($rule['additionalProperties'] ?? null)) $errors = [...$errors, ...hiddenToolErrors($v, $rule['additionalProperties'], $root, $path.'.'.$key)];
        }
    }
    return $errors;
}

it('accepts a hidden-content read through the tool schema and catches removed fields', function () {
    $fixture = json_decode(file_get_contents(__DIR__.'/../fixtures/hidden-content.json'), true, flags: JSON_THROW_ON_ERROR);
    $input = $fixture['valid'][0]['schema'];
    $read = Agent::read(Agent::toBytes($input));
    $tool = Agent::toolDefinition();
    expect(hiddenToolErrors($read, $tool))->toBe([]);
    foreach (['state', 'hiddenRows', 'hiddenColumns'] as $field) {
        $broken = $tool;
        unset($broken['definitions']['Sheet']['properties'][$field]);
        expect(hiddenToolErrors($read, $broken))->not->toBe([]);
    }
});
