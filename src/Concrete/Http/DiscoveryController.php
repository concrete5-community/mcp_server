<?php

declare(strict_types=1);

namespace Concrete\Package\McpServer\Http;

use Concrete\Core\Application\Application;
use Concrete\Core\Site\Service as SiteService;
use Concrete\Package\McpServer\Options;
use Concrete\Package\McpServer\Urls;
use phpseclib3\Crypt\PublicKeyLoader;
use Symfony\Component\HttpFoundation\Response;

defined('C5_EXECUTE') or die('Access Denied.');

/**
 * The documents that tell the MCP clients where and how to sign in.
 */
final class DiscoveryController
{
    /**
     * @var \Concrete\Core\Application\Application
     */
    private $app;

    /**
     * @var \Concrete\Package\McpServer\Options
     */
    private $options;

    /**
     * @var \Concrete\Package\McpServer\Urls
     */
    private $urls;

    /**
     * @var \Concrete\Core\Site\Service
     */
    private $siteService;

    public function __construct(Application $app, Options $options, Urls $urls, SiteService $siteService)
    {
        $this->app = $app;
        $this->options = $options;
        $this->urls = $urls;
        $this->siteService = $siteService;
    }

    /**
     * OAuth 2.0 Protected Resource Metadata (RFC 9728).
     */
    public function protectedResource(): Response
    {
        if (!$this->options->isAvailable()) {
            return $this->notAvailable();
        }

        return JsonResponder::create([
            // It must be exactly the address that the users give to their MCP client
            'resource' => $this->urls->getEndpoint(),
            'authorization_servers' => [$this->urls->getIssuer()],
            'scopes_supported' => $this->options->getOfferedScopes(),
            'bearer_methods_supported' => ['header'],
            'resource_name' => (string) $this->siteService->getSite()->getSiteName(),
        ]);
    }

    /**
     * OAuth 2.0 Authorization Server Metadata (RFC 8414).
     */
    public function authorizationServer(): Response
    {
        if (!$this->options->isAvailable()) {
            return $this->notAvailable();
        }

        return JsonResponder::create($this->getAuthorizationServerMetadata());
    }

    /**
     * OpenID Connect Discovery 1.0: the only document a client can reach when Concrete is in a subdirectory.
     */
    public function openidConfiguration(): Response
    {
        if (!$this->options->isAvailable()) {
            return $this->notAvailable();
        }

        return JsonResponder::create($this->getAuthorizationServerMetadata() + [
            'jwks_uri' => $this->urls->to($this->urls->getJwksPath()),
            'subject_types_supported' => ['public'],
            'id_token_signing_alg_values_supported' => ['RS256'],
        ]);
    }

    /**
     * The public key that verifies the tokens (RFC 7517).
     */
    public function jwks(): Response
    {
        if (!$this->options->isAvailable()) {
            return $this->notAvailable();
        }
        $keys = [];
        try {
            // This repository has no class of its own to ask for in the constructor
            $pem = (string) $this->app->make('config/database')->get('api.keypair.publickey');
            if ($pem !== '') {
                $jwk = json_decode(PublicKeyLoader::load($pem)->toString('JWK'), true);
                foreach ($jwk['keys'] ?? [] as $key) {
                    $keys[] = $key + ['use' => 'sig', 'alg' => 'RS256'];
                }
            }
        } catch (\Throwable $x) {
            $keys = [];
        }

        return JsonResponder::create(['keys' => $keys]);
    }

    private function getAuthorizationServerMetadata(): array
    {
        $grantTypes = ['authorization_code'];
        if ($this->options->isGrantTypeEnabled('refresh_token')) {
            $grantTypes[] = 'refresh_token';
        }

        // No registration_endpoint: the clients must be given the credentials of the API integration
        return [
            'issuer' => $this->urls->getIssuer(),
            'authorization_endpoint' => $this->urls->to('/oauth/2.0/authorize'),
            'token_endpoint' => $this->urls->to('/oauth/2.0/token'),
            'response_types_supported' => ['code'],
            'grant_types_supported' => $grantTypes,
            'token_endpoint_auth_methods_supported' => ['client_secret_basic', 'client_secret_post'],
            'code_challenge_methods_supported' => ['S256'],
            'scopes_supported' => $this->options->getOfferedScopes(),
        ];
    }

    private function notAvailable(): Response
    {
        return JsonResponder::error(Response::HTTP_NOT_FOUND, 'not_found', 'The MCP server is not enabled on this website.');
    }
}
