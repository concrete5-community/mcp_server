<?php

declare(strict_types=1);

namespace Concrete\Package\McpServer\Auth;

use Concrete\Core\Application\Application;
use Concrete\Core\Http\PSR7\GuzzleFactory;
use Concrete\Package\McpServer\Options;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\ResourceServer;
use Symfony\Component\HttpFoundation\Request;

defined('C5_EXECUTE') or die('Access Denied.');

final class Authenticator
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
     * @var \Concrete\Core\Http\PSR7\GuzzleFactory
     */
    private $psrFactory;

    public function __construct(Application $app, Options $options, GuzzleFactory $psrFactory)
    {
        $this->app = $app;
        $this->options = $options;
        $this->psrFactory = $psrFactory;
    }

    /**
     * @throws \Concrete\Package\McpServer\Auth\AuthenticationException
     */
    public function authenticate(Request $request): Credentials
    {
        $header = trim((string) $request->headers->get('Authorization'));
        if ($header === '') {
            throw new AuthenticationException(401, '', 'Missing access token.');
        }
        if (!preg_match('/^Bearer\s+(\S+)$/i', $header, $matches)) {
            throw new AuthenticationException(401, 'invalid_token', 'The Authorization header must carry a Bearer token.');
        }
        try {
            // The same check of the API: signature, expiration, revocation, state of the user.
            // It can't be asked in the constructor: the core binds it only when the API is enabled
            $psrRequest = $this->app->make(ResourceServer::class)->validateAuthenticatedRequest(
                $this->psrFactory->createRequest($request)
            );
        } catch (OAuthServerException $x) {
            throw new AuthenticationException(401, 'invalid_token', $x->getHint() ?: $x->getMessage());
        }
        $clientIdentifier = (string) $psrRequest->getAttribute('oauth_client_id');
        if ($clientIdentifier === '' || $clientIdentifier !== $this->options->getClientIdentifier()) {
            throw new AuthenticationException(403, 'access_denied', 'The access token was issued for an API integration that may not use the MCP server.');
        }
        $userIdentifier = (string) $psrRequest->getAttribute('oauth_user_id');
        if ($userIdentifier === '') {
            // The tokens of the client credentials grant have no user
            throw new AuthenticationException(403, 'access_denied', 'The access token does not belong to a user: sign in to the website to get one.');
        }
        $scopes = [];
        foreach ((array) $psrRequest->getAttribute('oauth_scopes') as $scope) {
            if (is_string($scope) && $scope !== '') {
                $scopes[] = $scope;
            }
        }

        return new Credentials($matches[1], $clientIdentifier, $userIdentifier === '' ? null : $userIdentifier, $scopes);
    }
}
