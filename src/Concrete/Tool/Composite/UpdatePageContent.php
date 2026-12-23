<?php

declare(strict_types=1);

namespace Concrete\Package\McpServer\Tool\Composite;

use Concrete\Core\Http\Request;
use Concrete\Package\McpServer\Auth\Credentials;
use Concrete\Package\McpServer\Tool\Composite;
use Concrete\Package\McpServer\Tool\InvalidArgumentsException;
use Concrete\Package\McpServer\Tool\OperationFailedException;
use Concrete\Package\McpServer\Tool\Operations;
use Concrete\Package\McpServer\Tool\Result;

defined('C5_EXECUTE') or die('Access Denied.');

/**
 * Changes the properties of a page and the contents of some of its blocks, in one call.
 */
final class UpdatePageContent implements Composite
{
    private const OPERATION_PAGE = 'update-page-by-id';

    private const OPERATION_BLOCK = 'update-block-in-page-area';

    // Not called: only named to who has to approve the changes
    private const OPERATION_APPROVE = 'update-page-version-by-page-id-and-version-id';

    /**
     * @var \Concrete\Package\McpServer\Tool\Operations
     */
    private $operations;

    public function __construct(Operations $operations)
    {
        $this->operations = $operations;
    }

    /**
     * {@inheritdoc}
     *
     * @see \Concrete\Package\McpServer\Tool\Composite::getName()
     */
    public function getName(): string
    {
        return 'update_page_content';
    }

    /**
     * {@inheritdoc}
     *
     * @see \Concrete\Package\McpServer\Tool\Composite::describe()
     */
    public function describe(): array
    {
        return [
            'name' => $this->getName(),
            'title' => 'Update page content',
            'description' => 'Change the contents of some blocks of a page, and optionally its properties, in one call. The changes go to the version of the page still to be approved, which is created if there is none: the visitors keep seeing the approved version until someone approves the new one. Take areaHandle and blockID from get-page-by-id, asked with includes=areas and version=recent. A block that changes gets a new ID, which is in the answer.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'pageID' => ['type' => 'integer', 'description' => 'ID of the page to update'],
                    'page' => ['type' => 'object', 'description' => 'The properties of the page to change, as in the body of ' . self::OPERATION_PAGE . ' (name, description, attributes, ...). Leave it out to change only the blocks.'],
                    'blocks' => [
                        'type' => 'array',
                        'minItems' => 1,
                        'description' => 'The blocks to change',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'areaHandle' => ['type' => 'string', 'description' => 'Name of the area holding the block'],
                                'blockID' => ['type' => 'integer', 'description' => 'ID of the block, as it is in the most recent version of the page'],
                                'value' => ['type' => 'object', 'description' => 'The new contents of the block, as in the value of the body of ' . self::OPERATION_BLOCK],
                            ],
                            'required' => ['areaHandle', 'blockID', 'value'],
                            'additionalProperties' => false,
                        ],
                    ],
                ],
                'required' => ['pageID', 'blocks'],
                'additionalProperties' => false,
            ],
            'annotations' => ['title' => 'Update page content', 'readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => false],
        ];
    }

    /**
     * {@inheritdoc}
     *
     * @see \Concrete\Package\McpServer\Tool\Composite::getOperations()
     */
    public function getOperations(): array
    {
        return [self::OPERATION_PAGE, self::OPERATION_BLOCK];
    }

    /**
     * {@inheritdoc}
     *
     * @see \Concrete\Package\McpServer\Tool\Composite::call()
     */
    public function call(array $arguments, Credentials $credentials, Request $request): Result
    {
        $unknown = array_diff(array_keys($arguments), ['pageID', 'page', 'blocks']);
        if ($unknown !== []) {
            throw new InvalidArgumentsException('Unknown arguments: ' . implode(', ', $unknown) . '.');
        }
        $pageID = $arguments['pageID'] ?? null;
        if (!is_int($pageID) || $pageID <= 0) {
            throw new InvalidArgumentsException('The pageID argument must be a positive integer.');
        }
        $properties = $arguments['page'] ?? [];
        if (!is_array($properties)) {
            throw new InvalidArgumentsException('The page argument must be an object.');
        }
        $blocks = $this->parseBlocks($arguments['blocks'] ?? null);
        $page = null;
        if ($properties !== []) {
            $answer = $this->operations->call(self::OPERATION_PAGE, ['pageID' => $pageID, 'body' => $properties], $credentials, $request);
            $page = $answer['data'] ?? null;
        }
        $results = [];
        $failed = 0;
        // A block that has already been changed by this call is to be found by its new ID
        $newIDs = [];
        foreach ($blocks as $block) {
            $result = ['areaHandle' => $block['areaHandle'], 'oldBlockID' => $block['blockID']];
            try {
                $answer = $this->operations->call(
                    self::OPERATION_BLOCK,
                    ['pageID' => $pageID, 'areaHandle' => $block['areaHandle'], 'blockID' => $newIDs[$block['blockID']] ?? $block['blockID'], 'body' => ['value' => $block['value']]],
                    $credentials,
                    $request
                );
                $newID = $answer['data']['id'] ?? null;
                if (is_int($newID)) {
                    $newIDs[$block['blockID']] = $newID;
                }
                $page = $answer['data']['page']['data'] ?? $page;
                $result += ['newBlockID' => $newID, 'ok' => true];
            } catch (InvalidArgumentsException|OperationFailedException $x) {
                $failed++;
                $result += ['ok' => false, 'error' => $x->getMessage()];
            }
            $results[] = $result;
        }
        $version = is_array($page) && isset($page['version']['data']) && is_array($page['version']['data']) ? $page['version']['data'] : null;

        return new Result(
            (string) json_encode(
                [
                    'id' => $pageID,
                    'path' => $page['path'] ?? null,
                    'name' => $page['name'] ?? null,
                    'description' => $page['description'] ?? null,
                    'version' => $version,
                    'blocks' => $results,
                    'note' => $this->buildNote($version, $failed, count($blocks), $properties !== []),
                ],
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
            ),
            $failed > 0
        );
    }

    /**
     * @throws \Concrete\Package\McpServer\Tool\InvalidArgumentsException
     *
     * @return array[] every item has: areaHandle, blockID, value
     */
    private function parseBlocks($blocks): array
    {
        if (!is_array($blocks) || $blocks === [] || array_keys($blocks) !== range(0, count($blocks) - 1)) {
            throw new InvalidArgumentsException('The blocks argument must be a list with at least one block.');
        }
        foreach ($blocks as $index => $block) {
            if (!is_array($block)) {
                throw new InvalidArgumentsException("blocks[{$index}] must be an object.");
            }
            $unknown = array_diff(array_keys($block), ['areaHandle', 'blockID', 'value']);
            if ($unknown !== []) {
                throw new InvalidArgumentsException("blocks[{$index}] has unknown properties: " . implode(', ', $unknown) . '.');
            }
            if (!is_string($block['areaHandle'] ?? null) || $block['areaHandle'] === '') {
                throw new InvalidArgumentsException("blocks[{$index}].areaHandle must be a non-empty string.");
            }
            if (!is_int($block['blockID'] ?? null) || $block['blockID'] <= 0) {
                throw new InvalidArgumentsException("blocks[{$index}].blockID must be a positive integer.");
            }
            if (!is_array($block['value'] ?? null)) {
                throw new InvalidArgumentsException("blocks[{$index}].value must be an object.");
            }
        }

        return $blocks;
    }

    private function buildNote(?array $version, int $failed, int $total, bool $propertiesChanged): string
    {
        $sentences = [];
        if ($failed === $total) {
            $sentences[] = $propertiesChanged ? 'The properties of the page have been changed, but no block has.' : 'Nothing has been changed.';
        } elseif ($failed > 0) {
            $sentences[] = "{$failed} of the {$total} blocks have not been changed: the other changes have been saved.";
        }
        if ($version !== null && empty($version['is_approved'])) {
            $sentence = 'The changes are in version ' . ($version['id'] ?? '?') . ' of the page, which is not approved: the visitors keep seeing the approved one.';
            if ($this->operations->exist([self::OPERATION_APPROVE])) {
                $sentence .= ' It can be approved with ' . self::OPERATION_APPROVE . '.';
            }
            $sentences[] = $sentence;
        }

        return implode(' ', $sentences);
    }
}
