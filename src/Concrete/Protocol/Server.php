<?php

declare(strict_types=1);

namespace Concrete\Package\McpServer\Protocol;

use Concrete\Core\Application\Application;
use Concrete\Core\Http\Request;
use Concrete\Core\Package\PackageService;
use Concrete\Core\Site\Service as SiteService;
use Concrete\Package\McpServer\Auth\Credentials;
use Concrete\Package\McpServer\Http\JsonResponder;
use Concrete\Package\McpServer\Options;
use Concrete\Package\McpServer\Tool\Caller;
use Concrete\Package\McpServer\Tool\Catalog;
use Concrete\Package\McpServer\Tool\Composite;
use Concrete\Package\McpServer\Tool\InvalidArgumentsException;
use Concrete\Package\McpServer\Tool\OperationFailedException;
use Concrete\Package\McpServer\Tool\Operations;
use Symfony\Component\HttpFoundation\Response;

defined('C5_EXECUTE') or die('Access Denied.');

/**
 * Answers the JSON-RPC messages of the MCP clients, one for every HTTP request and without keeping any state.
 *
 * It speaks both the generations of the protocol: the one that opens with the "initialize" handshake (up to 2025-11-25),
 * and the stateless one where every request says its own protocol version (from 2026-07-28).
 */
final class Server
{
    private const VERSION_STATELESS = '2026-07-28';

    // The first one is offered to the clients asking for a version we don't know
    private const VERSIONS_HANDSHAKE = ['2025-11-25', '2025-06-18', '2025-03-26'];

    private const META_PROTOCOL_VERSION = 'io.modelcontextprotocol/protocolVersion';

    private const META_CLIENT_CAPABILITIES = 'io.modelcontextprotocol/clientCapabilities';

    private const META_SERVER_INFO = 'io.modelcontextprotocol/serverInfo';

    private const TOOL_GUIDE = 'get-system-guide';

    private const TOOL_UNAVAILABLE = 'list_unavailable_tools';

    /**
     * @var \Concrete\Package\McpServer\Tool\Catalog
     */
    private $catalog;

    /**
     * @var \Concrete\Package\McpServer\Tool\Caller
     */
    private $caller;

    /**
     * @var \Concrete\Core\Site\Service
     */
    private $siteService;

    /**
     * @var \Concrete\Core\Package\PackageService
     */
    private $packageService;

    /**
     * @var \Concrete\Package\McpServer\Options
     */
    private $options;

    /**
     * @var \Concrete\Package\McpServer\Tool\Operations
     */
    private $operations;

    /**
     * @var \Concrete\Core\Application\Application
     */
    private $app;

    /**
     * @var array<string, \Concrete\Package\McpServer\Tool\Composite>|null
     */
    private $compositeTools;

    public function __construct(Catalog $catalog, Caller $caller, SiteService $siteService, PackageService $packageService, Options $options, Operations $operations, Application $app)
    {
        $this->catalog = $catalog;
        $this->caller = $caller;
        $this->siteService = $siteService;
        $this->packageService = $packageService;
        $this->options = $options;
        $this->operations = $operations;
        $this->app = $app;
    }

    /**
     * @param mixed $message the decoded body of the request
     */
    public function handle($message, Request $request, Credentials $credentials): Response
    {
        if (!is_array($message) || $message === [] || isset($message[0])) {
            // The batches existed only in 2025-03-26, and no client we know of sends them
            return $this->createErrorResponse(null, new RpcException(RpcException::INVALID_REQUEST, 'The body must be one JSON-RPC message.'), false);
        }
        $method = $message['method'] ?? null;
        if (!is_string($method) || !array_key_exists('id', $message)) {
            // A notification, or the answer to something we never asked: nothing to say
            return new Response('', Response::HTTP_ACCEPTED);
        }
        $id = $message['id'];
        $params = $message['params'] ?? [];
        $stateless = is_array($params) && isset($params['_meta']) && is_array($params['_meta']) && isset($params['_meta'][self::META_PROTOCOL_VERSION]);
        try {
            if (!is_array($params)) {
                throw new RpcException(RpcException::INVALID_PARAMS, 'The params must be an object.');
            }
            if ($stateless) {
                $this->checkStatelessRequest($method, $params, $request);
            } elseif ($method !== 'initialize') {
                $this->checkHandshakeRequest($request);
            }
            $result = $this->dispatch($method, $params, $stateless, $request, $credentials);
        } catch (RpcException $x) {
            return $this->createErrorResponse($id, $x, $stateless);
        }
        if ($stateless) {
            $result = ['resultType' => 'complete'] + $result + ['_meta' => [self::META_SERVER_INFO => $this->getServerInfo()]];
        }

        return JsonResponder::create(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result === [] ? new \stdClass() : $result]);
    }

    public function createErrorResponse($id, RpcException $error, bool $stateless): Response
    {
        $status = Response::HTTP_BAD_REQUEST;
        if ($error->getCode() === RpcException::METHOD_NOT_FOUND) {
            $status = $stateless ? Response::HTTP_NOT_FOUND : Response::HTTP_OK;
        } elseif ($error->getCode() === RpcException::INVALID_PARAMS && !$stateless) {
            $status = Response::HTTP_OK;
        }

        return JsonResponder::create(['jsonrpc' => '2.0', 'id' => $id, 'error' => $error->toArray()], $status);
    }

    /**
     * @throws \Concrete\Package\McpServer\Protocol\RpcException
     */
    private function checkStatelessRequest(string $method, array $params, Request $request): void
    {
        $version = $params['_meta'][self::META_PROTOCOL_VERSION];
        if ($version !== self::VERSION_STATELESS) {
            throw $this->createUnsupportedVersionException($version);
        }
        if (!isset($params['_meta'][self::META_CLIENT_CAPABILITIES]) || !is_array($params['_meta'][self::META_CLIENT_CAPABILITIES])) {
            throw new RpcException(RpcException::INVALID_PARAMS, 'Missing ' . self::META_CLIENT_CAPABILITIES . ' in _meta.');
        }
        $this->checkHeader($request, 'MCP-Protocol-Version', $version);
        $this->checkHeader($request, 'Mcp-Method', $method);
        if ($method === 'tools/call' && isset($params['name']) && is_string($params['name'])) {
            $this->checkHeader($request, 'Mcp-Name', $params['name']);
        }
    }

    /**
     * @throws \Concrete\Package\McpServer\Protocol\RpcException
     */
    private function checkHeader(Request $request, string $name, string $expected): void
    {
        $value = $request->headers->get($name);
        if ($value === null) {
            throw new RpcException(RpcException::HEADER_MISMATCH, "Header mismatch: missing {$name} header");
        }
        if (preg_match('/^=\?base64\?(.*)\?=$/', $value, $matches)) {
            $value = (string) base64_decode($matches[1], true);
        }
        if ($value !== $expected) {
            throw new RpcException(RpcException::HEADER_MISMATCH, "Header mismatch: {$name} header value '{$value}' does not match body value '{$expected}'");
        }
    }

    /**
     * @throws \Concrete\Package\McpServer\Protocol\RpcException
     */
    private function checkHandshakeRequest(Request $request): void
    {
        // The clients up to 2025-03-26 don't send it
        $version = $request->headers->get('MCP-Protocol-Version');
        if ($version === null || in_array($version, self::VERSIONS_HANDSHAKE, true)) {
            return;
        }
        if ($version === self::VERSION_STATELESS) {
            throw new RpcException(RpcException::INVALID_PARAMS, 'Missing ' . self::META_PROTOCOL_VERSION . ' in _meta.');
        }
        throw $this->createUnsupportedVersionException($version);
    }

    private function createUnsupportedVersionException($requested): RpcException
    {
        return new RpcException(RpcException::UNSUPPORTED_PROTOCOL_VERSION, 'Unsupported protocol version', [
            'supported' => $this->getSupportedVersions(),
            'requested' => is_string($requested) ? $requested : '',
        ]);
    }

    /**
     * @throws \Concrete\Package\McpServer\Protocol\RpcException
     */
    private function dispatch(string $method, array $params, bool $stateless, Request $request, Credentials $credentials): array
    {
        switch ($method) {
            case 'initialize':
                if (!$stateless) {
                    return $this->initialize($params, $credentials);
                }
                break;
            case 'ping':
                if (!$stateless) {
                    return [];
                }
                break;
            case 'server/discover':
                if ($stateless) {
                    return $this->discover($credentials);
                }
                break;
            case 'tools/list':
                return $this->listTools($params, $stateless, $credentials);
            case 'tools/call':
                return $this->callTool($params, $request, $credentials);
                // Some clients ask for these even if the server does not declare them
            case 'resources/list':
                return ['resources' => []];
            case 'resources/templates/list':
                return ['resourceTemplates' => []];
            case 'prompts/list':
                return ['prompts' => []];
        }
        throw new RpcException(RpcException::METHOD_NOT_FOUND, "Method not found: {$method}");
    }

    private function initialize(array $params, Credentials $credentials): array
    {
        $requested = $params['protocolVersion'] ?? null;
        $result = [
            'protocolVersion' => in_array($requested, self::VERSIONS_HANDSHAKE, true) ? $requested : self::VERSIONS_HANDSHAKE[0],
            'capabilities' => ['tools' => new \stdClass()],
            'serverInfo' => $this->getServerInfo(),
        ];
        $instructions = $this->getInstructions($credentials);
        if ($instructions !== '') {
            $result['instructions'] = $instructions;
        }

        return $result;
    }

    private function discover(Credentials $credentials): array
    {
        $result = [
            'supportedVersions' => $this->getSupportedVersions(),
            'capabilities' => ['tools' => new \stdClass()],
        ];
        $instructions = $this->getInstructions($credentials);
        if ($instructions !== '') {
            $result['instructions'] = $instructions;
        }

        // Private: what we say depends on the scopes of the token
        return $result + $this->getCacheHints();
    }

    /**
     * @throws \Concrete\Package\McpServer\Protocol\RpcException
     */
    private function listTools(array $params, bool $stateless, Credentials $credentials): array
    {
        if (isset($params['cursor'])) {
            // The tools are listed in one page: no cursor is ever handed out
            throw new RpcException(RpcException::INVALID_PARAMS, 'Invalid cursor.');
        }
        $tools = [];
        foreach ($this->catalog->getTools() as $tool) {
            if ($this->catalog->isAvailable($tool, $credentials)) {
                $tools[] = $this->catalog->describe($tool);
            }
        }
        foreach ($this->getCompositeTools() as $tool) {
            if ($this->operations->exist($tool->getOperations()) && $this->operations->getMissingScopes($tool->getOperations(), $credentials) === []) {
                $tools[] = $tool->describe();
            }
        }
        $tools[] = [
            'name' => self::TOOL_UNAVAILABLE,
            'title' => 'List unavailable tools',
            'description' => 'List the tools of this website that are hidden because the scopes granted to this connection do not allow to use them, with the scopes they need (or tell that no tool is hidden). Use it when no available tool can do what the user asks, to tell which scope would make it possible.',
            'inputSchema' => ['type' => 'object', 'properties' => new \stdClass(), 'additionalProperties' => false],
            'annotations' => ['title' => 'List unavailable tools', 'readOnlyHint' => true],
        ];
        $result = ['tools' => $tools];

        return $stateless ? $result + $this->getCacheHints() : $result;
    }

    /**
     * How long a client may reuse what it learned about the server and its tools.
     */
    private function getCacheHints(): array
    {
        return ['ttlMs' => $this->options->getCacheLifetime() * 1000, 'cacheScope' => 'private'];
    }

    /**
     * @throws \Concrete\Package\McpServer\Protocol\RpcException
     */
    private function callTool(array $params, Request $request, Credentials $credentials): array
    {
        $name = $params['name'] ?? null;
        if (!is_string($name) || $name === '') {
            throw new RpcException(RpcException::INVALID_PARAMS, 'Missing tool name.');
        }
        $arguments = $params['arguments'] ?? [];
        if (!is_array($arguments)) {
            throw new RpcException(RpcException::INVALID_PARAMS, "'arguments' must be an object.");
        }
        if ($name === self::TOOL_UNAVAILABLE) {
            return $this->createToolResult($this->describeUnavailableTools($credentials), false);
        }
        $compositeTool = $this->getCompositeTools()[$name] ?? null;
        if ($compositeTool !== null && $this->operations->exist($compositeTool->getOperations())) {
            return $this->callCompositeTool($compositeTool, $arguments, $request, $credentials);
        }
        $tool = $this->catalog->getTool($name);
        if ($tool === null) {
            throw new RpcException(RpcException::INVALID_PARAMS, "Unknown tool: {$name}");
        }
        if (!$this->catalog->isAvailable($tool, $credentials)) {
            return $this->createToolResult('This tool can\'t be used. ' . $this->describeScopes($tool['scopes']), true);
        }
        try {
            $response = $this->caller->call($tool, $arguments, $credentials, $request);
        } catch (InvalidArgumentsException $x) {
            return $this->createToolResult($x->getMessage(), true);
        }
        $status = $response->getStatusCode();
        $text = (string) $response->getContent();
        if ($status >= 400) {
            return $this->createToolResult(rtrim("HTTP {$status}\n{$text}"), true);
        }

        return $this->createToolResult($text === '' ? "Done (HTTP {$status}, no content)." : $text, false);
    }

    /**
     * @return array<string, \Concrete\Package\McpServer\Tool\Composite> by name
     */
    private function getCompositeTools(): array
    {
        if ($this->compositeTools === null) {
            $this->compositeTools = [];
            $tools = [
                $this->app->make(Composite\GetPageContent::class),
                $this->app->make(Composite\UpdatePageContent::class),
            ];
            foreach ($tools as $tool) {
                $this->compositeTools[$tool->getName()] = $tool;
            }
        }

        return $this->compositeTools;
    }

    private function callCompositeTool(Composite $tool, array $arguments, Request $request, Credentials $credentials): array
    {
        $missingScopes = $this->operations->getMissingScopes($tool->getOperations(), $credentials);
        if ($missingScopes !== []) {
            return $this->createToolResult('This tool can\'t be used. ' . $this->describeScopeSets($missingScopes), true);
        }
        try {
            $result = $tool->call($arguments, $credentials, $request);
        } catch (InvalidArgumentsException|OperationFailedException $x) {
            return $this->createToolResult($x->getMessage(), true);
        }

        return $this->createToolResult($result->getText(), $result->isError());
    }

    private function createToolResult(string $text, bool $isError): array
    {
        return ['content' => [['type' => 'text', 'text' => $text]], 'isError' => $isError];
    }

    private function describeUnavailableTools(Credentials $credentials): string
    {
        $lines = [];
        foreach ($this->catalog->getTools() as $tool) {
            if ($this->catalog->isAvailable($tool, $credentials)) {
                continue;
            }
            $description = explode("\n", $tool['description'], 2)[0];
            if ($description !== '' && !preg_match('/[.!?]$/', $description)) {
                $description .= '.';
            }
            $lines[] = "- {$tool['name']}: {$description} " . $this->describeScopes($tool['scopes']);
        }
        foreach ($this->getCompositeTools() as $tool) {
            $missingScopes = $this->operations->exist($tool->getOperations()) ? $this->operations->getMissingScopes($tool->getOperations(), $credentials) : [];
            if ($missingScopes !== []) {
                $lines[] = "- {$tool->getName()}: " . explode('. ', $tool->describe()['description'], 2)[0] . '. ' . $this->describeScopeSets($missingScopes);
            }
        }
        if ($lines === []) {
            return 'No tools are hidden: the scopes granted to this connection allow to use all of them.';
        }

        return implode("\n", array_merge(
            [
                'These tools are hidden, because the scopes granted to this connection do not allow to use them.',
                'To use one of them, an administrator of the website must allow its scope in the API integration used by the MCP server: then the user has to connect again.',
                '',
            ],
            $lines
        ));
    }

    /**
     * @param string[] $scopes
     */
    private function describeScopes(array $scopes): string
    {
        $list = '`' . implode('`, `', $scopes) . '`';

        return count($scopes) === 1 ? "It needs the {$list} scope." : "It needs one of these scopes: {$list}.";
    }

    /**
     * @param string[][] $sets every one of them must be satisfied
     */
    private function describeScopeSets(array $sets): string
    {
        $sets = array_values(array_unique($sets, SORT_REGULAR));
        if (count($sets) === 1) {
            return $this->describeScopes($sets[0]);
        }
        $items = [];
        foreach ($sets as $scopes) {
            $list = '`' . implode('`, `', $scopes) . '`';
            $items[] = count($scopes) === 1 ? $list : "one of {$list}";
        }

        return 'It needs all these scopes: ' . implode('; ', $items) . '.';
    }

    private function getInstructions(Credentials $credentials): string
    {
        $guide = $this->catalog->getTool(self::TOOL_GUIDE);
        if ($guide === null || !$this->catalog->isAvailable($guide, $credentials)) {
            return '';
        }

        return 'Call the `' . self::TOOL_GUIDE . '` tool to learn how the data of this website is structured and how to work with it: read it before writing anything. It can change over time, so read it again every now and then.';
    }

    private function getServerInfo(): array
    {
        return [
            'name' => 'concretecms-mcp-server',
            'title' => (string) $this->siteService->getSite()->getSiteName(),
            'version' => (string) $this->packageService->getClass('mcp_server')->getPackageVersion(),
        ];
    }

    /**
     * @return string[]
     */
    private function getSupportedVersions(): array
    {
        return array_merge([self::VERSION_STATELESS], self::VERSIONS_HANDSHAKE);
    }
}
