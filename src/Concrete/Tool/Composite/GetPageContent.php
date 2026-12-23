<?php

declare(strict_types=1);

namespace Concrete\Package\McpServer\Tool\Composite;

use Concrete\Core\Http\Request;
use Concrete\Package\McpServer\Auth\Credentials;
use Concrete\Package\McpServer\Tool\Composite;
use Concrete\Package\McpServer\Tool\InvalidArgumentsException;
use Concrete\Package\McpServer\Tool\Operations;
use Concrete\Package\McpServer\Tool\Result;

defined('C5_EXECUTE') or die('Access Denied.');

/**
 * Hands over a page as a document to read: its HTML and the text in it.
 */
final class GetPageContent implements Composite
{
    private const OPERATION = 'get-page-by-id';

    private const VERSIONS = ['active', 'recent'];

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
        return 'get_page_content';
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
            'title' => 'Get page content',
            'description' => 'Read a page as a document: its name, its description, its HTML and the text that the HTML holds. Use it to read or to summarize what a page says. It does not tell how the page is built: for its areas and its blocks use ' . self::OPERATION . '.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'pageID' => ['type' => 'integer', 'description' => 'ID of the page to read'],
                    'version' => ['type' => 'string', 'enum' => self::VERSIONS, 'description' => 'Read the active version (default) or the most recent one, which may not be approved yet'],
                ],
                'required' => ['pageID'],
                'additionalProperties' => false,
            ],
            'annotations' => ['title' => 'Get page content', 'readOnlyHint' => true],
        ];
    }

    /**
     * {@inheritdoc}
     *
     * @see \Concrete\Package\McpServer\Tool\Composite::getOperations()
     */
    public function getOperations(): array
    {
        return [self::OPERATION];
    }

    /**
     * {@inheritdoc}
     *
     * @see \Concrete\Package\McpServer\Tool\Composite::call()
     */
    public function call(array $arguments, Credentials $credentials, Request $request): Result
    {
        $unknown = array_diff(array_keys($arguments), ['pageID', 'version']);
        if ($unknown !== []) {
            throw new InvalidArgumentsException('Unknown arguments: ' . implode(', ', $unknown) . '.');
        }
        $pageID = $arguments['pageID'] ?? null;
        if (!is_int($pageID) || $pageID <= 0) {
            throw new InvalidArgumentsException('The pageID argument must be a positive integer.');
        }
        $version = $arguments['version'] ?? self::VERSIONS[0];
        if (!in_array($version, self::VERSIONS, true)) {
            throw new InvalidArgumentsException('The version argument must be one of: ' . implode(', ', self::VERSIONS) . '.');
        }
        $answer = $this->operations->call(self::OPERATION, ['pageID' => $pageID, 'includes' => ['content'], 'version' => $version], $credentials, $request);
        $page = isset($answer['data']) && is_array($answer['data']) ? $answer['data'] : [];
        // Not the "content" of the API, which may hold only a part of the page
        $html = $page['content']['data']['raw'] ?? null;
        $html = is_string($html) ? $html : '';

        return new Result((string) json_encode(
            [
                'id' => $page['id'] ?? $pageID,
                'path' => $page['path'] ?? null,
                'name' => $page['name'] ?? null,
                'description' => $page['description'] ?? null,
                'version' => $page['version']['data'] ?? null,
                'text' => $this->toText($html),
                'html' => $html,
            ],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        ));
    }

    private function toText(string $html): string
    {
        // What these elements hold is not text for a reader
        $text = $this->replace('{<(script|style|template|svg|noscript)\b[^>]*>.*?</\1\s*>}is', ' ', $html);
        $text = $this->replace('{<!--.*?-->}s', ' ', $text);
        $text = $this->replace('{<br\b[^>]*>}i', "\n", $text);
        $text = $this->replace('{</(?:p|div|h[1-6]|li|ul|ol|dt|dd|tr|table|section|article|header|footer|nav|main|aside|blockquote|pre|figure|figcaption|form|option)\s*>}i', "\n", $text);
        $text = $this->replace('{</t[dh]\s*>}i', ' ', $text);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $lines = [];
        foreach (explode("\n", str_replace(["\r", "\u{a0}"], ["\n", ' '], $text)) as $line) {
            $line = trim($this->replace('{[ \t]+}', ' ', $line));
            if ($line !== '' || end($lines) !== '') {
                $lines[] = $line;
            }
        }

        return trim(implode("\n", $lines));
    }

    private function replace(string $pattern, string $replacement, string $subject): string
    {
        $result = preg_replace($pattern, $replacement, $subject);

        // NULL when PCRE gives up, for example on a very long page
        return $result === null ? $subject : $result;
    }
}
