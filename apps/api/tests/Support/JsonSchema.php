<?php

declare(strict_types=1);

namespace Tests\Support;

use InvalidArgumentException;
use RuntimeException;

/**
 * Checks a message against the JSON Schemas in docs/events (audit G-95),
 * or a partner webhook body against docs/api/partner-events.
 *
 * A deliberately small validator for the part of JSON Schema 2020-12 those
 * files use. It refuses any keyword it does not implement, rather than
 * ignoring it, so a schema can never look enforced here while it is not:
 * a new keyword in a schema fails this side's tests until it is supported.
 *
 * (A Composer package would do, but the API's dependencies are locked; the
 * Push Notification Service checks the same files with Ajv, a full
 * implementation, so the two sides cross-check each other.)
 */
final class JsonSchema
{
    private const ANNOTATIONS = ['$schema', '$id', '$comment', 'title', 'description', 'examples', '$defs', 'default'];

    private const KEYWORDS = [
        'type', 'properties', 'required', 'additionalProperties', 'items', 'minItems', 'maxItems',
        'enum', 'const', 'minLength', 'maxLength', 'pattern', 'format', 'minimum', 'maximum', 'allOf', '$ref',
    ];

    /** @var array<string, array<string, mixed>> */
    private array $files = [];

    public function __construct(private readonly string $directory) {}

    public static function events(): self
    {
        return new self(dirname(__DIR__, 4).'/docs/events');
    }

    /** What partner webhooks send (docs/api/partner-events, review of PR #60). */
    public static function partnerEvents(): self
    {
        return new self(dirname(__DIR__, 4).'/docs/api/partner-events');
    }

    /**
     * @return list<string> every schema file name in the directory
     */
    public function names(): array
    {
        $names = array_map('basename', glob($this->directory.'/*.schema.json') ?: []);
        sort($names);

        return $names;
    }

    /**
     * The problems with $value against the named schema file; empty when it
     * is valid.
     *
     * @return list<string>
     */
    public function errors(string $file, mixed $value): array
    {
        $errors = [];
        $this->check($this->load($file), $this->normalise($value), '$', $file, $errors);

        return $errors;
    }

    /** @return array<string, mixed> */
    public function load(string $file): array
    {
        if (! isset($this->files[$file])) {
            $path = $this->directory.'/'.$file;
            if (! is_file($path)) {
                throw new InvalidArgumentException("No schema {$file} in {$this->directory}.");
            }
            $this->files[$file] = json_decode((string) file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
        }

        return $this->files[$file];
    }

    /**
     * JSON objects decode to PHP arrays; an empty one is indistinguishable
     * from an empty list. Encoding and decoding as objects keeps the
     * difference, as it is on the wire.
     */
    private function normalise(mixed $value): mixed
    {
        return json_decode((string) json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), false, 64, JSON_THROW_ON_ERROR);
    }

    /**
     * @param  array<string, mixed>  $schema
     * @param  list<string>  $errors
     */
    private function check(array $schema, mixed $value, string $path, string $file, array &$errors): void
    {
        foreach (array_keys($schema) as $keyword) {
            if (! in_array($keyword, self::KEYWORDS, true) && ! in_array($keyword, self::ANNOTATIONS, true)) {
                throw new RuntimeException("{$file}: keyword {$keyword} is not supported by tests/Support/JsonSchema.php.");
            }
        }

        if (isset($schema['$ref'])) {
            [$refFile, $pointer] = array_pad(explode('#', (string) $schema['$ref'], 2), 2, '');
            $target = $this->load($refFile === '' ? $file : $refFile);
            foreach (array_filter(explode('/', $pointer)) as $part) {
                $target = $target[$part] ?? throw new RuntimeException("{$file}: unresolvable \$ref {$schema['$ref']}.");
            }
            $this->check($target, $value, $path, $refFile === '' ? $file : $refFile, $errors);
        }

        foreach ($schema['allOf'] ?? [] as $part) {
            $this->check($part, $value, $path, $file, $errors);
        }

        if (array_key_exists('const', $schema) && $value !== $schema['const']) {
            $errors[] = "{$path}: must be ".json_encode($schema['const']);
        }

        if (isset($schema['enum']) && ! in_array($value, $schema['enum'], true)) {
            $errors[] = "{$path}: ".json_encode($value).' is not one of '.json_encode($schema['enum']);
        }

        if (isset($schema['type'])) {
            $types = (array) $schema['type'];
            $matches = array_filter($types, fn (string $t): bool => $this->isType($value, $t));
            if ($matches === []) {
                $errors[] = "{$path}: expected ".implode(' or ', $types).', got '.get_debug_type($value);

                return;
            }
        }

        if (is_string($value)) {
            $length = mb_strlen($value);
            if (isset($schema['minLength']) && $length < $schema['minLength']) {
                $errors[] = "{$path}: shorter than {$schema['minLength']}";
            }
            if (isset($schema['maxLength']) && $length > $schema['maxLength']) {
                $errors[] = "{$path}: longer than {$schema['maxLength']}";
            }
            if (isset($schema['pattern']) && preg_match('/'.str_replace('/', '\/', $schema['pattern']).'/u', $value) !== 1) {
                $errors[] = "{$path}: does not match {$schema['pattern']}";
            }
            if (isset($schema['format']) && ! $this->hasFormat($value, (string) $schema['format'])) {
                $errors[] = "{$path}: not a valid {$schema['format']}";
            }
        }

        if (is_int($value) || is_float($value)) {
            if (isset($schema['minimum']) && $value < $schema['minimum']) {
                $errors[] = "{$path}: below {$schema['minimum']}";
            }
            if (isset($schema['maximum']) && $value > $schema['maximum']) {
                $errors[] = "{$path}: above {$schema['maximum']}";
            }
        }

        if (is_array($value)) {
            if (isset($schema['minItems']) && count($value) < $schema['minItems']) {
                $errors[] = "{$path}: fewer than {$schema['minItems']} items";
            }
            if (isset($schema['maxItems']) && count($value) > $schema['maxItems']) {
                $errors[] = "{$path}: more than {$schema['maxItems']} items";
            }
            if (isset($schema['items'])) {
                foreach ($value as $i => $item) {
                    $this->check($schema['items'], $item, "{$path}[{$i}]", $file, $errors);
                }
            }
        }

        if ($value instanceof \stdClass) {
            $object = get_object_vars($value);

            foreach ($schema['required'] ?? [] as $name) {
                if (! array_key_exists($name, $object)) {
                    $errors[] = "{$path}: missing {$name}";
                }
            }

            $properties = $schema['properties'] ?? [];
            foreach ($object as $name => $item) {
                if (array_key_exists($name, $properties)) {
                    $this->check($properties[$name], $item, "{$path}.{$name}", $file, $errors);
                } elseif (($schema['additionalProperties'] ?? true) === false) {
                    $errors[] = "{$path}: unexpected field {$name}";
                } elseif (is_array($schema['additionalProperties'] ?? null)) {
                    $this->check($schema['additionalProperties'], $item, "{$path}.{$name}", $file, $errors);
                }
            }
        }
    }

    private function isType(mixed $value, string $type): bool
    {
        return match ($type) {
            'object' => $value instanceof \stdClass,
            'array' => is_array($value),
            'string' => is_string($value),
            'integer' => is_int($value),
            'number' => is_int($value) || is_float($value),
            'boolean' => is_bool($value),
            'null' => $value === null,
            default => throw new RuntimeException("Unknown JSON Schema type {$type}."),
        };
    }

    private function hasFormat(string $value, string $format): bool
    {
        return match ($format) {
            'uuid' => preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value) === 1,
            // RFC 3339, as JSON Schema defines date-time.
            'date-time' => preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/i', $value) === 1
                && strtotime($value) !== false,
            default => throw new RuntimeException("Format {$format} is not supported by tests/Support/JsonSchema.php."),
        };
    }
}
