<?php

declare(strict_types=1);

namespace Concrete\Package\McpServer\Tool;

defined('C5_EXECUTE') or die('Access Denied.');

/**
 * Turns the schemas of the OpenAPI 3.0 specification into self-contained JSON Schemas.
 */
final class SchemaConverter
{
    /**
     * @var array<string, array>
     */
    private $schemas;

    /**
     * @param array<string, array> $schemas the schemas that the references point to (components.schemas)
     */
    public function __construct(array $schemas)
    {
        $this->schemas = $schemas;
    }

    /**
     * @param string[] $stack the names of the schemas being resolved
     *
     * @return array|\stdClass
     */
    public function convert($schema, array $stack = [])
    {
        if (!is_array($schema)) {
            return new \stdClass();
        }
        if (isset($schema['$ref']) && is_string($schema['$ref'])) {
            $name = substr($schema['$ref'], (int) strrpos($schema['$ref'], '/') + 1);
            if (!isset($this->schemas[$name]) || in_array($name, $stack, true)) {
                // Unknown, or containing itself: anything goes
                return new \stdClass();
            }

            return $this->convert($this->schemas[$name], array_merge($stack, [$name]));
        }
        $result = [];
        foreach ($schema as $key => $value) {
            switch ($key) {
                case 'nullable':
                case 'example':
                case 'xml':
                case 'externalDocs':
                case 'discriminator':
                    break;
                case 'properties':
                    $result[$key] = $this->convertProperties($value, $stack);
                    break;
                case 'items':
                case 'not':
                    $result[$key] = $this->convert($value, $stack);
                    break;
                case 'additionalProperties':
                    $result[$key] = is_bool($value) ? $value : $this->convert($value, $stack);
                    break;
                case 'oneOf':
                case 'anyOf':
                case 'allOf':
                    $result[$key] = [];
                    foreach ((array) $value as $item) {
                        $result[$key][] = $this->convert($item, $stack);
                    }
                    break;
                default:
                    $result[$key] = $value;
                    break;
            }
        }
        $result = $this->dropBinaryProperties($result);
        $result = $this->mergeAllOf($result);
        $result = $this->unwrapSingleChoice($result);
        if (!empty($schema['nullable'])) {
            $result = $this->makeNullable($result);
        }

        return $result === [] ? new \stdClass() : $result;
    }

    /**
     * @param string[] $stack
     *
     * @return array|\stdClass
     */
    private function convertProperties($properties, array $stack)
    {
        $result = [];
        foreach ((array) $properties as $name => $property) {
            $result[$name] = $this->convert($property, $stack);
        }

        return $result === [] ? new \stdClass() : $result;
    }

    /**
     * An uploaded file can't travel in the arguments of a tool.
     */
    private function dropBinaryProperties(array $schema): array
    {
        if (!isset($schema['properties']) || !is_array($schema['properties'])) {
            return $schema;
        }
        $dropped = [];
        foreach ($schema['properties'] as $name => $property) {
            if (is_array($property) && ($property['format'] ?? '') === 'binary') {
                $dropped[] = $name;
                unset($schema['properties'][$name]);
            }
        }
        if ($dropped === []) {
            return $schema;
        }
        if ($schema['properties'] === []) {
            $schema['properties'] = new \stdClass();
        }
        if (isset($schema['required']) && is_array($schema['required'])) {
            $schema['required'] = array_values(array_diff($schema['required'], $dropped));
            if ($schema['required'] === []) {
                unset($schema['required']);
            }
        }

        return $schema;
    }

    /**
     * {allOf: [A, B]} is how the specification says "A plus the fields of B": one plain object reads better.
     */
    private function mergeAllOf(array $schema): array
    {
        if (empty($schema['allOf'])) {
            return $schema;
        }
        $properties = [];
        $required = [];
        $others = [];
        foreach ($schema['allOf'] as $item) {
            if (!is_array($item) || array_intersect_key($item, ['oneOf' => 1, 'anyOf' => 1, 'allOf' => 1, 'not' => 1]) !== []) {
                return $schema;
            }
            if (isset($item['properties'])) {
                $properties += (array) $item['properties'];
            }
            if (isset($item['required']) && is_array($item['required'])) {
                $required = array_merge($required, $item['required']);
            }
            $others += array_diff_key($item, ['properties' => 1, 'required' => 1, 'title' => 1, 'description' => 1]);
        }
        unset($schema['allOf']);
        if (isset($schema['properties'])) {
            $properties = (array) $schema['properties'] + $properties;
        }
        if (isset($schema['required']) && is_array($schema['required'])) {
            $required = array_merge($required, $schema['required']);
        }
        $schema += $others;
        if ($properties !== []) {
            $schema['properties'] = $properties;
        }
        if ($required !== []) {
            $schema['required'] = array_values(array_unique($required));
        }

        return $schema;
    }

    /**
     * {oneOf: [A], description: ...} is how the specification describes a reference: A with that description says the same.
     */
    private function unwrapSingleChoice(array $schema): array
    {
        foreach (['oneOf', 'anyOf'] as $key) {
            if (!isset($schema[$key]) || count($schema[$key]) !== 1) {
                continue;
            }
            $choice = $schema[$key][0];
            unset($schema[$key]);
            if (is_array($choice)) {
                $schema += $choice;
            }
        }

        return $schema;
    }

    private function makeNullable(array $schema): array
    {
        if (!isset($schema['type'])) {
            $about = array_intersect_key($schema, ['title' => 1, 'description' => 1]);
            $schema = array_diff_key($schema, $about);

            return $about + ['anyOf' => [$schema === [] ? new \stdClass() : $schema, ['type' => 'null']]];
        }
        $types = (array) $schema['type'];
        if (!in_array('null', $types, true)) {
            $types[] = 'null';
        }
        $schema['type'] = $types;
        if (isset($schema['enum']) && is_array($schema['enum']) && !in_array(null, $schema['enum'], true)) {
            $schema['enum'][] = null;
        }

        return $schema;
    }
}
