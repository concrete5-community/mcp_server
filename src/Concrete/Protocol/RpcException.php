<?php

declare(strict_types=1);

namespace Concrete\Package\McpServer\Protocol;

defined('C5_EXECUTE') or die('Access Denied.');

/**
 * A JSON-RPC error to be sent to the MCP client.
 */
final class RpcException extends \RuntimeException
{
    public const PARSE_ERROR = -32700;

    public const INVALID_REQUEST = -32600;

    public const METHOD_NOT_FOUND = -32601;

    public const INVALID_PARAMS = -32602;

    public const HEADER_MISMATCH = -32020;

    public const UNSUPPORTED_PROTOCOL_VERSION = -32022;

    /**
     * @var array|null
     */
    private $data;

    public function __construct(int $code, string $message, ?array $data = null)
    {
        parent::__construct($message, $code);
        $this->data = $data;
    }

    public function getData(): ?array
    {
        return $this->data;
    }

    public function toArray(): array
    {
        $result = ['code' => $this->getCode(), 'message' => $this->getMessage()];
        if ($this->data !== null) {
            $result['data'] = $this->data;
        }

        return $result;
    }
}
