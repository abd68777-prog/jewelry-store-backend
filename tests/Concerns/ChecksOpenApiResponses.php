<?php

namespace Tests\Concerns;

use App\Services\OpenApiDocument;
use Illuminate\Support\Arr;
use Illuminate\Testing\TestResponse;
use stdClass;
use Symfony\Component\Yaml\Yaml;

/**
 * Compares every JSON response a test receives from a v1 route with openapi.yaml: status, types, required and
 * undocumented fields. Supports only the JSON Schema keywords the document uses.
 */
trait ChecksOpenApiResponses
{
    /** @var array<string, mixed>|null */
    private static ?array $openApi = null;

    /**
     * {@inheritdoc}
     */
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        $response = parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
        $this->assertMatchesOpenApi($response);

        return $response;
    }

    private function assertMatchesOpenApi(TestResponse $response): void
    {
        $route = $this->app['router']->current();

        if ($route === null || ! str_starts_with((string) $route->getName(), 'v1.') || ! str_contains((string) $response->headers->get('Content-Type'), 'json')) {
            return;
        }

        self::$openApi ??= Yaml::parseFile(OpenApiDocument::path());
        $operation = collect(self::$openApi['paths'])
            ->flatMap(fn (array $path): array => array_values(array_filter($path, fn (mixed $item): bool => isset($item['operationId']))))
            ->firstWhere('operationId', $route->getName());
        $status = $response->getStatusCode();
        $documented = $operation['responses'][$status] ?? ($status >= 400 ? $operation['responses']['default'] : null);

        $this->assertNotNull($documented, "{$route->getName()} does not document status {$status}.");

        $schema = $this->resolveSchema($documented)['content']['application/json']['schema'] ?? [];
        $errors = $this->schemaErrors(json_decode($response->getContent()), $schema, '$');

        // Errors may add details such as "available" or "items"; the document lists them in its introduction.
        if ($status >= 400) {
            $errors = array_filter($errors, fn (string $error): bool => ! str_contains($error, 'undocumented'));
        }

        $this->assertSame([], array_values($errors), "{$route->getName()} ({$status}) differs from openapi.yaml.");
    }

    /**
     * Follows references and merges allOf.
     *
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private function resolveSchema(array $schema): array
    {
        while (isset($schema['$ref'])) {
            $schema = Arr::get(self::$openApi, str_replace('/', '.', substr($schema['$ref'], 2)));
        }

        foreach (Arr::pull($schema, 'allOf') ?? [] as $part) {
            $part = $this->resolveSchema($part);
            $schema = [
                ...$schema,
                ...$part,
                'properties' => [...$schema['properties'] ?? [], ...$part['properties'] ?? []],
                'required' => [...$schema['required'] ?? [], ...$part['required'] ?? []],
            ];
        }

        return $schema;
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return list<string>
     */
    private function schemaErrors(mixed $value, array $schema, string $path): array
    {
        $schema = $this->resolveSchema($schema);

        if (isset($schema['anyOf'])) {
            $attempts = array_map(fn (array $option): array => $this->schemaErrors($value, $option, $path), $schema['anyOf']);
            usort($attempts, fn (array $first, array $second): int => count($first) <=> count($second));

            return $attempts[0];
        }

        $type = match (true) {
            $value === null => 'null',
            is_bool($value) => 'boolean',
            is_int($value) => 'integer',
            is_float($value) => 'number',
            is_string($value) => 'string',
            is_array($value) => 'array',
            default => 'object',
        };
        $allowed = (array) ($schema['type'] ?? $type);

        if (! in_array($type, $allowed, true) && ! ($type === 'integer' && in_array('number', $allowed, true))) {
            return ["{$path}: {$type} instead of ".implode('|', $allowed)];
        }

        if (isset($schema['enum']) && $value !== null && ! in_array($value, $schema['enum'], true)) {
            return ["{$path}: ".json_encode($value).' is not a documented value'];
        }

        if (is_array($value)) {
            return collect($value)->flatMap(fn (mixed $item, int $index): array => $this->schemaErrors($item, $schema['items'] ?? [], "{$path}[{$index}]"))->values()->all();
        }

        return $value instanceof stdClass ? $this->objectErrors($value, $schema, $path) : [];
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return list<string>
     */
    private function objectErrors(stdClass $value, array $schema, string $path): array
    {
        $properties = $schema['properties'] ?? [];
        $additional = $schema['additionalProperties'] ?? null;
        $errors = array_map(
            fn (string $name): string => "{$path}.{$name}: required but missing",
            array_diff($schema['required'] ?? [], array_keys((array) $value)),
        );

        foreach ((array) $value as $name => $item) {
            if (isset($properties[$name]) || is_array($additional)) {
                array_push($errors, ...$this->schemaErrors($item, $properties[$name] ?? $additional, "{$path}.{$name}"));
            } elseif ($properties !== [] && $additional === null) {
                $errors[] = "{$path}.{$name}: undocumented";
            }
        }

        return array_values($errors);
    }
}
