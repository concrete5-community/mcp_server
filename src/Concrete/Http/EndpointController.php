<?php

declare(strict_types=1);

namespace Concrete\Package\McpServer\Http;

use Concrete\Core\Http\Request;
use Concrete\Package\McpServer\Auth\AuthenticationException;
use Concrete\Package\McpServer\Auth\Authenticator;
use Concrete\Package\McpServer\Options;
use Concrete\Package\McpServer\Protocol\RpcException;
use Concrete\Package\McpServer\Protocol\Server;
use Concrete\Package\McpServer\Urls;
use Symfony\Component\HttpFoundation\Response;

defined('C5_EXECUTE') or die('Access Denied.');

/**
 * The address that the MCP clients connect to (Streamable HTTP transport, answering with plain JSON).
 */
final class EndpointController
{
    /**
     * @var \Concrete\Core\Http\Request
     */
    private $request;

    /**
     * @var \Concrete\Package\McpServer\Options
     */
    private $options;

    /**
     * @var \Concrete\Package\McpServer\Urls
     */
    private $urls;

    /**
     * @var \Concrete\Package\McpServer\Auth\Authenticator
     */
    private $authenticator;

    /**
     * @var \Concrete\Package\McpServer\Protocol\Server
     */
    private $server;

    public function __construct(Request $request, Options $options, Urls $urls, Authenticator $authenticator, Server $server)
    {
        $this->request = $request;
        $this->options = $options;
        $this->urls = $urls;
        $this->authenticator = $authenticator;
        $this->server = $server;
    }

    public function handle(): Response
    {
        if (!$this->options->isAvailable()) {
            return JsonResponder::error(Response::HTTP_NOT_FOUND, 'not_found', 'The MCP server is not enabled on this website.');
        }
        if (!$this->isOriginAllowed()) {
            return JsonResponder::error(Response::HTTP_FORBIDDEN, 'invalid_origin', 'Requests from this origin are not accepted.');
        }
        if ($this->request->getMethod() !== 'POST') {
            // No stream of events to listen to, and no session to close
            return JsonResponder::error(Response::HTTP_METHOD_NOT_ALLOWED, 'method_not_allowed', 'Only POST requests are accepted.', ['Allow' => 'POST']);
        }
        try {
            $credentials = $this->authenticator->authenticate($this->request);
        } catch (AuthenticationException $x) {
            return $this->createAuthenticationErrorResponse($x);
        }
        $message = json_decode((string) $this->request->getContent(), true);
        if ($message === null) {
            return $this->server->createErrorResponse(null, new RpcException(RpcException::PARSE_ERROR, 'The body is not valid JSON.'), false);
        }

        return $this->server->handle($message, $this->request, $credentials);
    }

    /**
     * The MCP clients send no Origin: a page of another website sends its own.
     */
    private function isOriginAllowed(): bool
    {
        $origin = (string) $this->request->headers->get('Origin');

        return $origin === '' || in_array($origin, [$this->request->getSchemeAndHttpHost(), $this->urls->getOrigin()], true);
    }

    /**
     * A 401 is what makes an MCP client start signing in: it tells where the instructions to do it are.
     */
    private function createAuthenticationErrorResponse(AuthenticationException $x): Response
    {
        $challenge = [];
        if ($x->getStatusCode() === Response::HTTP_UNAUTHORIZED) {
            $challenge['resource_metadata'] = $this->urls->getResourceMetadata();
            $challenge['scope'] = implode(' ', $this->options->getOfferedScopes());
        }
        if ($x->getError() !== '') {
            $challenge['error'] = $x->getError();
            $challenge['error_description'] = $x->getMessage();
        }
        $parts = [];
        foreach ($challenge as $name => $value) {
            if ($value !== '') {
                $parts[] = $name . '="' . preg_replace('/[^\x20-\x21\x23-\x5B\x5D-\x7E]/', '', $value) . '"';
            }
        }

        return JsonResponder::error(
            $x->getStatusCode(),
            $x->getError() === '' ? 'unauthorized' : $x->getError(),
            $x->getMessage(),
            ['WWW-Authenticate' => 'Bearer ' . implode(', ', $parts)]
        );
    }
}
