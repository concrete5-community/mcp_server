<?php

declare(strict_types=1);

namespace Concrete\Package\McpServer\Tool;

use Concrete\Core\Http\Request;
use Concrete\Package\McpServer\Auth\Credentials;

defined('C5_EXECUTE') or die('Access Denied.');

/**
 * A tool that is not an operation of the API, but does its job by calling some of them.
 */
interface Composite
{
    public function getName(): string;

    /**
     * How the tool is described to the MCP clients.
     */
    public function describe(): array;

    /**
     * @return string[] the names of the tools of the catalog it calls: it's offered only to who can use all of them
     */
    public function getOperations(): array;

    /**
     * @param array $arguments the arguments received from the MCP client
     * @param \Concrete\Core\Http\Request $request the request being served
     *
     * @throws \Concrete\Package\McpServer\Tool\InvalidArgumentsException
     * @throws \Concrete\Package\McpServer\Tool\OperationFailedException
     */
    public function call(array $arguments, Credentials $credentials, Request $request): Result;
}
