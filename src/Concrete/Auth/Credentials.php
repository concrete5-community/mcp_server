<?php

declare(strict_types=1);

namespace Concrete\Package\McpServer\Auth;

defined('C5_EXECUTE') or die('Access Denied.');

/**
 * What a valid access token says about who is calling.
 */
final class Credentials
{
    /**
     * @var string
     */
    private $bearer;

    /**
     * @var string
     */
    private $clientIdentifier;

    /**
     * @var string|null
     */
    private $userIdentifier;

    /**
     * @var string[]
     */
    private $scopes;

    /**
     * @param string $bearer the access token, as received
     * @param string|null $userIdentifier NULL for the tokens that aren't tied to a user
     * @param string[] $scopes
     */
    public function __construct(string $bearer, string $clientIdentifier, ?string $userIdentifier, array $scopes)
    {
        $this->bearer = $bearer;
        $this->clientIdentifier = $clientIdentifier;
        $this->userIdentifier = $userIdentifier;
        $this->scopes = $scopes;
    }

    public function getBearer(): string
    {
        return $this->bearer;
    }

    public function getClientIdentifier(): string
    {
        return $this->clientIdentifier;
    }

    public function getUserIdentifier(): ?string
    {
        return $this->userIdentifier;
    }

    /**
     * @return string[]
     */
    public function getScopes(): array
    {
        return $this->scopes;
    }

    /**
     * @param string[] $scopes
     */
    public function hasAnyScope(array $scopes): bool
    {
        return array_intersect($scopes, $this->scopes) !== [];
    }
}
