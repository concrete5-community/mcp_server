<?php

declare(strict_types=1);

namespace Concrete\Package\McpServer\Auth;

defined('C5_EXECUTE') or die('Access Denied.');

final class AuthenticationException extends \RuntimeException
{
    /**
     * @var int
     */
    private $statusCode;

    /**
     * @var string
     */
    private $error;

    /**
     * @param int $statusCode 401 to make the client sign in (again), 403 when signing in again wouldn't help
     * @param string $error the OAuth error code (empty when the request carries no token)
     */
    public function __construct(int $statusCode, string $error, string $message)
    {
        parent::__construct($message);
        $this->statusCode = $statusCode;
        $this->error = $error;
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    public function getError(): string
    {
        return $this->error;
    }
}
