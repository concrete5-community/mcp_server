<?php

declare(strict_types=1);

namespace Concrete\Package\McpServer;

use Concrete\Core\Config\Repository\Repository;
use Concrete\Core\Entity\OAuth\Client;
use Concrete\Core\Entity\OAuth\Scope;
use Concrete\Core\Error\UserMessageException;
use Doctrine\ORM\EntityManagerInterface;

defined('C5_EXECUTE') or die('Access Denied.');

final class Options
{
    private const CONFIG_PREFIX = 'mcp_server::options.';

    private const CONFIG_CLIENT = self::CONFIG_PREFIX . 'client';

    private const CONFIG_CACHE_LIFETIME = self::CONFIG_PREFIX . 'cacheLifetime';

    private const CONFIG_PATH = self::CONFIG_PREFIX . 'path';

    private const CONFIG_IP_FILTER = self::CONFIG_PREFIX . 'ipFilter';

    private const CONFIG_ALLOWED_IPS = self::CONFIG_PREFIX . 'allowedIps';

    // Used when the configured path is not a valid one
    private const DEFAULT_PATH = '/ccm/mcp';

    // Asking for it adds an ID token to the answers, which the MCP clients don't use
    private const SCOPE_OPENID = 'openid';

    /**
     * @var \Concrete\Core\Config\Repository\Repository
     */
    private $config;

    /**
     * @var \Doctrine\ORM\EntityManagerInterface
     */
    private $entityManager;

    public function __construct(Repository $config, EntityManagerInterface $entityManager)
    {
        $this->config = $config;
        $this->entityManager = $entityManager;
    }

    /**
     * The identifier of the only API integration whose tokens are accepted (empty if none).
     */
    public function getClientIdentifier(): string
    {
        return (string) $this->config->get(self::CONFIG_CLIENT);
    }

    /**
     * @throws \Concrete\Core\Error\UserMessageException when the configuration file can't be written
     *
     * @return $this
     */
    public function setClientIdentifier(string $value): self
    {
        $this->save(self::CONFIG_CLIENT, $value);

        return $this;
    }

    /**
     * Seconds: how old the list of the tools may be, for this website and for the MCP clients (0: never reuse it).
     */
    public function getCacheLifetime(): int
    {
        return max(0, (int) $this->config->get(self::CONFIG_CACHE_LIFETIME));
    }

    /**
     * The path where the MCP server answers: the other addresses of this package start with it.
     */
    public function getPath(): string
    {
        $path = $this->config->get(self::CONFIG_PATH);

        return is_string($path) && $this->isPath($path) ? $path : self::DEFAULT_PATH;
    }

    /**
     * @throws \Concrete\Core\Error\UserMessageException when the path is not valid, or the configuration file can't be written
     *
     * @return $this
     */
    public function setPath(string $value): self
    {
        if (!$this->isPath($value)) {
            throw new UserMessageException(t('The path must start with a slash, and its parts can only contain letters, digits, dashes and underscores.'));
        }
        $this->save(self::CONFIG_PATH, $value);

        return $this;
    }

    public function isPath(string $value): bool
    {
        return preg_match('{^(/[A-Za-z0-9_\-]+)+$}D', $value) === 1;
    }

    /**
     * Whether only the allowed IP addresses can use the MCP server.
     */
    public function isIpFilterEnabled(): bool
    {
        return (bool) $this->config->get(self::CONFIG_IP_FILTER);
    }

    /**
     * @return array<string, string> the comments (empty if there's none), by IP address or range
     */
    public function getAllowedIps(): array
    {
        $value = $this->config->get(self::CONFIG_ALLOWED_IPS);
        $result = [];
        if (is_array($value)) {
            foreach ($value as $range => $comment) {
                if (is_string($range)) {
                    $result[$range] = is_string($comment) ? $comment : '';
                }
            }
        }

        return $result;
    }

    /**
     * @param array<string, string> $allowedIps the comments, by IP address or range
     *
     * @throws \Concrete\Core\Error\UserMessageException when the configuration file can't be written
     *
     * @return $this
     *
     * @see \Concrete\Package\McpServer\IpFilter::normalize()
     */
    public function setIpFilter(bool $enabled, array $allowedIps): self
    {
        $this->save(self::CONFIG_IP_FILTER, $enabled);
        $this->save(self::CONFIG_ALLOWED_IPS, $allowedIps);

        return $this;
    }

    public function getClient(): ?Client
    {
        $identifier = $this->getClientIdentifier();
        if ($identifier === '') {
            return null;
        }

        return $this->entityManager->find(Client::class, $identifier);
    }

    public function isApiEnabled(): bool
    {
        return (bool) $this->config->get('concrete.api.enabled');
    }

    /**
     * @param string $grantType authorization_code, refresh_token, ...
     */
    public function isGrantTypeEnabled(string $grantType): bool
    {
        return (bool) $this->config->get("concrete.api.grant_types.{$grantType}");
    }

    /**
     * Whether the MCP server answers.
     */
    public function isAvailable(): bool
    {
        return $this->isApiEnabled() && $this->isGrantTypeEnabled('authorization_code') && $this->getClient() !== null;
    }

    /**
     * The scopes that the clients are told to ask for.
     * A request naming a scope that the API integration doesn't allow is refused: that's why they come from it.
     *
     * @return string[]
     */
    public function getOfferedScopes(): array
    {
        $client = $this->getClient();
        if ($client === null) {
            return [];
        }
        if ($client->hasCustomScopes()) {
            $scopes = $client->getScopes()->toArray();
        } else {
            $scopes = $this->entityManager->getRepository(Scope::class)->findAll();
        }
        $result = [];
        foreach ($scopes as $scope) {
            $identifier = (string) $scope->getIdentifier();
            if ($identifier !== '' && $identifier !== self::SCOPE_OPENID) {
                $result[] = $identifier;
            }
        }
        sort($result);

        return $result;
    }

    /**
     * @param string|bool|string[] $value
     *
     * @throws \Concrete\Core\Error\UserMessageException when the configuration file can't be written
     */
    private function save(string $key, $value): void
    {
        if (!$this->config->save($key, $value)) {
            throw new UserMessageException(t('Unable to save the configuration of the MCP server.'));
        }
    }
}
