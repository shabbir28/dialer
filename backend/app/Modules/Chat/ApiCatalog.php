<?php

declare(strict_types=1);

namespace App\Modules\Chat;

/** Searches the published OpenAPI document so the assistant can find the right endpoint for a request. */
final class ApiCatalog
{
    /** @var array<string, mixed>|null */
    private static ?array $document = null;

    /** @return list<array<string, mixed>> */
    public function search(string $query, int $organization, int $limit = 8): array
    {
        $terms = array_values(array_filter(preg_split('/[^a-z0-9]+/', strtolower($query)) ?: [], fn (string $t): bool => strlen($t) > 1));
        if ($terms === []) {
            return [];
        }
        $document = $this->document();
        $found = [];
        foreach ($document['paths'] ?? [] as $path => $item) {
            if (!str_starts_with($path, '/api/v1/') || preg_match('#/(auth|chat|webrtc|sessions|call-control|integration-data)(/|$)#', $path) === 1) {
                continue;
            }
            foreach (['get', 'post', 'put', 'patch', 'delete'] as $method) {
                $operation = $item[$method] ?? null;
                if (!is_array($operation)) {
                    continue;
                }
                $haystack = strtolower($path.' '.($operation['summary'] ?? '').' '.($operation['operationId'] ?? '').' '.implode(' ', $operation['tags'] ?? []));
                $score = 0;
                foreach ($terms as $term) {
                    $score += substr_count($haystack, $term) > 0 ? 1 : 0;
                }
                if ($score > 0) {
                    $found[] = ['score' => $score, 'method' => strtoupper($method), 'path' => $path, 'operation' => $operation, 'parameters' => $item['parameters'] ?? []];
                }
            }
        }
        usort($found, fn (array $a, array $b): int => [$b['score'], strlen($a['path'])] <=> [$a['score'], strlen($b['path'])]);

        return array_map(fn (array $hit): array => $this->describe($hit, $document, $organization), array_slice($found, 0, $limit));
    }

    /** @return array<string, mixed> */
    private function describe(array $hit, array $document, int $organization): array
    {
        $operation = $hit['operation'];
        $parameters = [];
        foreach (array_merge($hit['parameters'], $operation['parameters'] ?? []) as $parameter) {
            $parameter = $this->resolve($parameter, $document);
            if (($parameter['in'] ?? '') === 'query') {
                $parameters[] = ($parameter['name'] ?? '?').(($parameter['required'] ?? false) ? ' (required)' : '');
            }
        }
        $entry = [
            'method' => $hit['method'],
            'path' => str_replace('{organization}', (string) $organization, $hit['path']),
            'summary' => $operation['summary'] ?? '',
        ];
        if ($parameters !== []) {
            $entry['query'] = $parameters;
        }
        if (str_contains($hit['path'], '{') && str_contains(str_replace('{organization}', '', $hit['path']), '{')) {
            $entry['note'] = 'Replace the remaining {placeholders} with real ids found with GET requests.';
        }
        $schema = $operation['requestBody']['content']['application/json']['schema'] ?? null;
        if (is_array($schema)) {
            $entry['body'] = $this->shape($this->resolve($schema, $document), $document, 0);
        }

        return $entry;
    }

    private function shape(array $schema, array $document, int $depth): mixed
    {
        $schema = $this->resolve($schema, $document);
        if (isset($schema['enum'])) {
            return 'one of '.implode('|', array_map('strval', $schema['enum']));
        }
        $type = $schema['type'] ?? 'any';
        if ($type === 'array') {
            return [$depth > 2 ? 'array' : $this->shape($schema['items'] ?? [], $document, $depth + 1)];
        }
        if ($type === 'object' || isset($schema['properties'])) {
            if ($depth > 2) {
                return 'object';
            }
            $required = $schema['required'] ?? [];
            $out = [];
            foreach (array_slice($schema['properties'] ?? [], 0, 25, true) as $name => $property) {
                $out[$name.(in_array($name, $required, true) ? '*' : '')] = $this->shape($property, $document, $depth + 1);
            }

            return $out;
        }

        $text = (string) (is_array($type) ? implode('|', $type) : $type).(isset($schema['maxLength']) ? ' max '.$schema['maxLength'] : '')
            .(isset($schema['pattern']) ? ' pattern '.$schema['pattern'] : '');
        if (isset($schema['description']) && $depth <= 2) {
            // Field notes carry rules the model cannot guess (which roles need a workspace, what a list replaces).
            $text .= ' - '.mb_strimwidth((string) $schema['description'], 0, 160, '...');
        }

        return $text;
    }

    private function resolve(array $node, array $document): array
    {
        for ($i = 0; $i < 5 && isset($node['$ref']); $i++) {
            $target = $document;
            foreach (explode('/', ltrim((string) $node['$ref'], '#/')) as $part) {
                $target = $target[str_replace(['~1', '~0'], ['/', '~'], $part)] ?? [];
            }
            $node = is_array($target) ? $target : [];
        }

        return $node;
    }

    /** @return array<string, mixed> */
    private function document(): array
    {
        return self::$document ??= json_decode((string) file_get_contents(resource_path('openapi/v1.json')), true, 512, JSON_THROW_ON_ERROR);
    }
}
