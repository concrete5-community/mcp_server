<?php

declare(strict_types=1);

namespace Concrete\Package\McpServer;

use Concrete\Core\Config\Repository\Repository;
use Concrete\Core\Site\Service as SiteService;

defined('C5_EXECUTE') or die('Access Denied.');

/**
 * The addresses that the MCP clients work with.
 */
final class Urls
{
    private const SUFFIX_RESOURCE_METADATA = '/resource-metadata';

    private const SUFFIX_JWKS = '/jwks';

    public const PATH_WELL_KNOWN_RESOURCE = '/.well-known/oauth-protected-resource';

    // The clients build these two from the issuer: they can't be moved elsewhere
    public const PATH_AUTHORIZATION_SERVER = '/.well-known/oauth-authorization-server';

    public const PATH_OPENID_CONFIGURATION = '/.well-known/openid-configuration';

    /**
     * @var \Concrete\Core\Site\Service
     */
    private $siteService;

    /**
     * @var \Concrete\Core\Config\Repository\Repository
     */
    private $config;

    /**
     * @var \Concrete\Package\McpServer\Options
     */
    private $options;

    public function __construct(SiteService $siteService, Repository $config, Options $options)
    {
        $this->siteService = $siteService;
        $this->config = $config;
        $this->options = $options;
    }

    public function getEndpointPath(): string
    {
        return $this->options->getPath();
    }

    public function getResourceMetadataPath(): string
    {
        return $this->getEndpointPath() . self::SUFFIX_RESOURCE_METADATA;
    }

    public function getJwksPath(): string
    {
        return $this->getEndpointPath() . self::SUFFIX_JWKS;
    }

    /**
     * The paths that would be taken by this package, were the MCP server at the given one.
     *
     * @return string[]
     */
    public function getPathsFor(string $endpointPath): array
    {
        return [$endpointPath, $endpointPath . self::SUFFIX_RESOURCE_METADATA, $endpointPath . self::SUFFIX_JWKS];
    }

    /**
     * The canonical URL of the default site, without the trailing slash (empty if it's not set).
     */
    public function getIssuer(): string
    {
        $site = $this->siteService->getSite();

        return $site === null ? '' : rtrim((string) $site->getSiteCanonicalURL(), '/');
    }

    public function hasPrettyUrls(): bool
    {
        return (bool) $this->config->get('concrete.seo.url_rewriting');
    }

    /**
     * The clients look for the metadata of the authorization server in the root of the domain,
     * which Concrete can't serve when it's installed in a subdirectory.
     */
    public function isInSubdirectory(): bool
    {
        return trim((string) parse_url($this->getIssuer(), PHP_URL_PATH), '/') !== '';
    }

    public function isSecure(): bool
    {
        return stripos($this->getIssuer(), 'https://') === 0;
    }

    /**
     * The scheme, the host and the port of the issuer.
     */
    public function getOrigin(): string
    {
        $parts = parse_url($this->getIssuer());
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return '';
        }

        return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    /**
     * @param string $path the path of a route
     */
    public function to(string $path): string
    {
        return $this->getIssuer() . ($this->hasPrettyUrls() ? '' : '/' . DISPATCHER_FILENAME) . $path;
    }

    public function getEndpoint(): string
    {
        return $this->to($this->getEndpointPath());
    }

    public function getResourceMetadata(): string
    {
        return $this->to($this->getResourceMetadataPath());
    }

    /**
     * The addresses where a client looks for the metadata of the authorization server, in the order it tries them.
     *
     * @return string[]
     */
    public function getAuthorizationServerMetadata(): array
    {
        $issuer = $this->getIssuer();
        if (!$this->isInSubdirectory()) {
            return [
                $issuer . self::PATH_AUTHORIZATION_SERVER,
                $issuer . self::PATH_OPENID_CONFIGURATION,
            ];
        }
        $origin = $this->getOrigin();
        $path = '/' . trim((string) parse_url($issuer, PHP_URL_PATH), '/');

        return [
            $origin . self::PATH_AUTHORIZATION_SERVER . $path,
            $origin . self::PATH_OPENID_CONFIGURATION . $path,
            $issuer . self::PATH_OPENID_CONFIGURATION,
        ];
    }
}
