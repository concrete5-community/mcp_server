<?php

declare(strict_types=1);

namespace Concrete\Package\McpServer\Tool;

use Concrete\Core\Api\OpenApi\SpecGenerator;
use Concrete\Core\Cache\Level\ExpensiveCache;
use Concrete\Package\McpServer\Auth\Credentials;
use Concrete\Package\McpServer\Options;

defined('C5_EXECUTE') or die('Access Denied.');

/**
 * The tools of the MCP server: one for every operation of the API of this website.
 */
final class Catalog
{
    private const CACHE_KEY = 'mcp_server/catalog';

    private const TITLE_MAX_LENGTH = 60;

    /**
     * @var \Concrete\Core\Cache\Level\ExpensiveCache
     */
    private $cache;

    /**
     * @var \Concrete\Core\Api\OpenApi\SpecGenerator
     */
    private $specGenerator;

    /**
     * @var \Concrete\Package\McpServer\Options
     */
    private $options;

    /**
     * @var array<string, array>|null
     */
    private $tools;

    public function __construct(ExpensiveCache $cache, SpecGenerator $specGenerator, Options $options)
    {
        $this->cache = $cache;
        $this->specGenerator = $specGenerator;
        $this->options = $options;
    }

    /**
     * @return array<string, array> the tools, by name
     */
    public function getTools(): array
    {
        if ($this->tools === null) {
            $this->tools = $this->load();
        }

        return $this->tools;
    }

    public function getTool(string $name): ?array
    {
        return $this->getTools()[$name] ?? null;
    }

    /**
     * Concrete accepts a token that has any of the scopes of an operation.
     */
    public function isAvailable(array $tool, Credentials $credentials): bool
    {
        return $tool['scopes'] === [] || $credentials->hasAnyScope($tool['scopes']);
    }

    /**
     * How a tool is described to the MCP clients.
     */
    public function describe(array $tool): array
    {
        $annotations = ['title' => $tool['title'], 'readOnlyHint' => $tool['method'] === 'GET'];
        if (!$annotations['readOnlyHint']) {
            $annotations['destructiveHint'] = $tool['method'] === 'DELETE';
            $annotations['idempotentHint'] = in_array($tool['method'], ['PUT', 'DELETE'], true);
        }

        return [
            'name' => $tool['name'],
            'title' => $tool['title'],
            'description' => $tool['description'],
            'inputSchema' => $tool['inputSchema'],
            'annotations' => $annotations,
        ];
    }

    private function load(): array
    {
        $lifetime = $this->options->getCacheLifetime();
        if ($lifetime === 0 || !$this->cache->isEnabled()) {
            return $this->build();
        }
        $item = $this->cache->getItem(self::CACHE_KEY);
        if (!$item->isMiss()) {
            $tools = $item->get();
            if (is_array($tools)) {
                return $tools;
            }
        }
        $item->lock();
        $tools = $this->build();
        $this->cache->save($item->set($tools)->expiresAfter($lifetime));

        return $tools;
    }

    private function build(): array
    {
        $spec = json_decode($this->specGenerator->getSpec()->toJson(), true);
        if (!is_array($spec)) {
            return [];
        }
        $components = isset($spec['components']) && is_array($spec['components']) ? $spec['components'] : [];
        $converter = new SchemaConverter(isset($components['schemas']) && is_array($components['schemas']) ? $components['schemas'] : []);
        $tools = [];
        foreach ((array) ($spec['paths'] ?? []) as $path => $pathItem) {
            if (!is_array($pathItem)) {
                continue;
            }
            foreach (['get', 'post', 'put', 'patch', 'delete'] as $method) {
                $operation = $pathItem[$method] ?? null;
                if (!is_array($operation) || empty($operation['operationId']) || !is_string($operation['operationId'])) {
                    continue;
                }
                $operation['parameters'] = array_merge((array) ($pathItem['parameters'] ?? []), (array) ($operation['parameters'] ?? []));
                $tool = $this->buildTool((string) $path, strtoupper($method), $operation, $components, $converter);
                $tools[$tool['name']] = $tool;
            }
        }
        ksort($tools);

        return $tools;
    }

    private function buildTool(string $path, string $method, array $operation, array $components, SchemaConverter $converter): array
    {
        $name = $this->buildName($operation['operationId']);
        $properties = [];
        $required = [];
        $parameters = [];
        foreach ($operation['parameters'] as $parameter) {
            $parameter = $this->resolve($parameter, $components, 'parameters');
            if (!isset($parameter['name'], $parameter['in']) || !in_array($parameter['in'], ['path', 'query'], true)) {
                continue;
            }
            $schema = $converter->convert($parameter['schema'] ?? ['type' => 'string']);
            if (is_array($schema) && !isset($schema['description']) && !empty($parameter['description'])) {
                $schema['description'] = $parameter['description'];
            }
            $properties[$parameter['name']] = $schema;
            if ($parameter['in'] === 'path' || !empty($parameter['required'])) {
                $required[] = $parameter['name'];
            }
            $parameters[$parameter['name']] = [
                'in' => $parameter['in'],
                // The default of OpenAPI for the arrays in the query string is one "name=value" for every item
                'explode' => !isset($parameter['explode']) || $parameter['explode'],
            ];
        }
        $body = $this->buildBody($operation, $components, $converter, isset($properties['body']) ? 'requestBody' : 'body');
        if ($body !== null) {
            $properties[$body['key']] = $body['schema'];
            if ($body['required']) {
                $required[] = $body['key'];
            }
            unset($body['schema']);
        }
        $inputSchema = ['type' => 'object', 'properties' => $properties === [] ? new \stdClass() : $properties];
        if ($required !== []) {
            $inputSchema['required'] = $required;
        }
        $inputSchema['additionalProperties'] = false;

        return [
            'name' => $name,
            'title' => $this->buildTitle($name, $operation),
            'description' => $this->buildDescription($operation),
            'method' => $method,
            'path' => $path,
            'parameters' => $parameters,
            'body' => $body,
            'scopes' => $this->extractScopes($operation),
            'inputSchema' => $inputSchema,
        ];
    }

    /**
     * getPageById becomes get-page-by-id.
     */
    private function buildName(string $operationId): string
    {
        $name = preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '-', $operationId);

        return trim(preg_replace('/[^a-z0-9_]+/', '-', strtolower($name)), '-');
    }

    private function buildTitle(string $name, array $operation): string
    {
        $summary = rtrim(trim((string) ($operation['summary'] ?? '')), '.');
        if ($summary !== '' && strlen($summary) <= self::TITLE_MAX_LENGTH) {
            return $summary;
        }

        return ucfirst(preg_replace('/\bid\b/', 'ID', str_replace(['-', '_'], ' ', $name)));
    }

    private function buildDescription(array $operation): string
    {
        $summary = trim((string) ($operation['summary'] ?? ''));
        $description = trim((string) ($operation['description'] ?? ''));
        if ($description === '' || $description === $summary) {
            return $summary;
        }
        if ($summary === '' || strpos($description, rtrim($summary, '.')) === 0) {
            return $description;
        }

        return $summary . "\n\n" . $description;
    }

    /**
     * @return array|null NULL if the operation takes no request body (or one that can't be sent)
     */
    private function buildBody(array $operation, array $components, SchemaConverter $converter, string $key): ?array
    {
        if (!isset($operation['requestBody'])) {
            return null;
        }
        $requestBody = $this->resolve($operation['requestBody'], $components, 'requestBodies');
        $content = isset($requestBody['content']) && is_array($requestBody['content']) ? $requestBody['content'] : [];
        if (isset($content['application/json'])) {
            $type = 'json';
            $media = $content['application/json'];
        } elseif (isset($content['multipart/form-data'])) {
            $type = 'form';
            $media = $content['multipart/form-data'];
        } elseif (isset($content['application/x-www-form-urlencoded'])) {
            $type = 'form';
            $media = $content['application/x-www-form-urlencoded'];
        } else {
            return null;
        }
        $schema = $converter->convert($media['schema'] ?? ['type' => 'object']);
        if (is_array($schema) && !empty($requestBody['description'])) {
            $schema['description'] = isset($schema['description']) ? $requestBody['description'] . "\n\n" . $schema['description'] : $requestBody['description'];
        }

        return [
            'key' => $key,
            'type' => $type,
            'required' => !empty($requestBody['required']),
            'schema' => $schema,
        ];
    }

    private function resolve($item, array $components, string $section): array
    {
        if (!is_array($item)) {
            return [];
        }
        if (!isset($item['$ref']) || !is_string($item['$ref'])) {
            return $item;
        }
        $name = substr($item['$ref'], (int) strrpos($item['$ref'], '/') + 1);

        return isset($components[$section][$name]) && is_array($components[$section][$name]) ? $components[$section][$name] : [];
    }

    /**
     * @return string[] empty if the operation doesn't ask for a scope
     */
    private function extractScopes(array $operation): array
    {
        $scopes = [];
        foreach ((array) ($operation['security'] ?? []) as $requirement) {
            foreach ((array) $requirement as $list) {
                foreach ((array) $list as $scope) {
                    if (is_string($scope) && $scope !== '') {
                        $scopes[$scope] = true;
                    }
                }
            }
        }

        return array_keys($scopes);
    }
}
