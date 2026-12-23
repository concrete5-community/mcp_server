<?php

declare(strict_types=1);

namespace Concrete\Package\McpServer\Tool;

use Concrete\Core\Cache\Level\RequestCache;
use Concrete\Core\Http\Request;
use Concrete\Package\McpServer\Auth\Credentials;

defined('C5_EXECUTE') or die('Access Denied.');

/**
 * Lets the composite tools call the operations of the API by the name of their tool.
 */
final class Operations
{
    /**
     * @var \Concrete\Package\McpServer\Tool\Catalog
     */
    private $catalog;

    /**
     * @var \Concrete\Package\McpServer\Tool\Caller
     */
    private $caller;

    /**
     * @var \Concrete\Core\Cache\Level\RequestCache
     */
    private $requestCache;

    public function __construct(Catalog $catalog, Caller $caller, RequestCache $requestCache)
    {
        $this->catalog = $catalog;
        $this->caller = $caller;
        $this->requestCache = $requestCache;
    }

    /**
     * @param string[] $names
     */
    public function exist(array $names): bool
    {
        foreach ($names as $name) {
            if ($this->catalog->getTool($name) === null) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param string[] $names
     *
     * @return array<string, string[]> the scopes of the ones that can't be used with these credentials, by name
     */
    public function getMissingScopes(array $names, Credentials $credentials): array
    {
        $result = [];
        foreach ($names as $name) {
            $tool = $this->catalog->getTool($name);
            if ($tool !== null && !$this->catalog->isAvailable($tool, $credentials)) {
                $result[$name] = $tool['scopes'];
            }
        }

        return $result;
    }

    /**
     * @param \Concrete\Core\Http\Request $request the request being served
     *
     * @throws \Concrete\Package\McpServer\Tool\InvalidArgumentsException
     * @throws \Concrete\Package\McpServer\Tool\OperationFailedException when the API refuses the request
     *
     * @return array the decoded answer of the API
     */
    public function call(string $name, array $arguments, Credentials $credentials, Request $request): array
    {
        $tool = $this->catalog->getTool($name);
        if ($tool === null) {
            throw new OperationFailedException("The API of this website has no {$name} operation.");
        }
        // The API expects a request of its own: with the pages loaded by a previous call it would work on an old version
        $this->requestCache->flush();
        $response = $this->caller->call($tool, $arguments, $credentials, $request);
        $status = $response->getStatusCode();
        $text = (string) $response->getContent();
        if ($status >= 400) {
            throw new OperationFailedException(rtrim("HTTP {$status}\n{$text}"));
        }
        $data = json_decode($text, true);

        return is_array($data) ? $data : [];
    }
}
