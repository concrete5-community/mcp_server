<?php

declare(strict_types=1);

namespace Concrete\Package\McpServer\Tool;

use Concrete\Core\Api\TokenScopes;
use Concrete\Core\Application\Application;
use Concrete\Core\Error\UserMessageException;
use Concrete\Core\Http\Middleware\DispatcherDelegate;
use Concrete\Core\Http\Middleware\MiddlewareStack;
use Concrete\Core\Http\Request;
use Concrete\Core\Http\RouteDispatcher;
use Concrete\Core\Logging\Channels;
use Concrete\Core\Logging\LoggerFactory;
use Concrete\Core\Routing\Router;
use Concrete\Package\McpServer\Auth\Credentials;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;

defined('C5_EXECUTE') or die('Access Denied.');

/**
 * Runs a tool, by sending a request to the API of this website without leaving PHP:
 * the API checks the token, its scopes and the permissions of the user as it does for any other request.
 */
final class Caller
{
    /**
     * @var \Concrete\Core\Application\Application
     */
    private $app;

    /**
     * @var \Concrete\Core\Routing\Router
     */
    private $router;

    /**
     * @var \Concrete\Core\Logging\LoggerFactory
     */
    private $loggerFactory;

    public function __construct(Application $app, Router $router, LoggerFactory $loggerFactory)
    {
        $this->app = $app;
        $this->router = $router;
        $this->loggerFactory = $loggerFactory;
    }

    /**
     * @param array $tool a tool of the catalog
     * @param array $arguments the arguments received from the MCP client
     * @param \Concrete\Core\Http\Request $outerRequest the request being served
     *
     * @throws \Concrete\Package\McpServer\Tool\InvalidArgumentsException
     */
    public function call(array $tool, array $arguments, Credentials $credentials, Request $outerRequest): Response
    {
        $request = $this->buildRequest($tool, $arguments, $credentials, $outerRequest);
        $previousRequest = Request::getInstance();
        // The controllers of the API and what they call read the current request, and some of them the PHP superglobals
        Request::setInstance($request);
        // On the web the container holds the request it started with (see ApplicationMiddleware)
        $hadInstance = $this->app->isShared(Request::class);
        $this->app->instance(Request::class, $request);
        $request->overrideGlobals();
        try {
            return $this->dispatch($request);
        } catch (ResourceNotFoundException $x) {
            return $this->buildErrorResponse(Response::HTTP_NOT_FOUND, 'The API has no such endpoint.');
        } catch (MethodNotAllowedException $x) {
            return $this->buildErrorResponse(Response::HTTP_METHOD_NOT_ALLOWED, 'The API has no such endpoint.');
        } catch (UserMessageException $x) {
            return $this->buildErrorResponse(Response::HTTP_BAD_REQUEST, $x->getMessage());
        } catch (\Throwable $x) {
            $this->loggerFactory->createLogger(Channels::CHANNEL_API)->error(
                'MCP tool {tool} failed: {message}',
                ['tool' => $tool['name'], 'message' => $x->getMessage(), 'exception' => $x]
            );

            return $this->buildErrorResponse(Response::HTTP_INTERNAL_SERVER_ERROR, 'The website failed to run the tool: the details are in its logs.');
        } finally {
            Request::setInstance($previousRequest);
            if ($hadInstance) {
                $this->app->instance(Request::class, $previousRequest);
            } else {
                $this->app->forgetInstance(Request::class);
            }
            $previousRequest->overrideGlobals();
            // It holds the scopes of the request it was built for
            $this->app->forgetInstance(TokenScopes::class);
        }
    }

    /**
     * @throws \Concrete\Package\McpServer\Tool\InvalidArgumentsException
     */
    private function buildRequest(array $tool, array $arguments, Credentials $credentials, Request $outerRequest): Request
    {
        $bodyKey = $tool['body'] === null ? null : $tool['body']['key'];
        $unknown = array_diff(array_keys($arguments), array_keys($tool['parameters']), $bodyKey === null ? [] : [$bodyKey]);
        if ($unknown !== []) {
            throw new InvalidArgumentsException('Unknown arguments: ' . implode(', ', $unknown) . '.');
        }
        $path = $tool['path'];
        $query = [];
        foreach ($tool['parameters'] as $name => $parameter) {
            $value = $arguments[$name] ?? null;
            if ($parameter['in'] === 'path') {
                if (!is_scalar($value) || (string) $value === '') {
                    throw new InvalidArgumentsException("The {$name} argument is required.");
                }
                $path = str_replace('{' . $name . '}', rawurlencode($this->stringify($value)), $path);
            } elseif ($value !== null) {
                $query[$name] = $this->buildQueryValue($value, $parameter['explode']);
            }
        }
        $server = [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer ' . $credentials->getBearer(),
        ];
        foreach (['SCRIPT_NAME', 'SCRIPT_FILENAME', 'REMOTE_ADDR', 'HTTP_USER_AGENT', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_FORWARDED_PROTO'] as $key) {
            if ($outerRequest->server->has($key)) {
                $server[$key] = $outerRequest->server->get($key);
            }
        }
        $form = [];
        $content = null;
        if ($bodyKey !== null) {
            $body = $arguments[$bodyKey] ?? null;
            if ($body === null && $tool['body']['required']) {
                throw new InvalidArgumentsException("The {$bodyKey} argument is required.");
            }
            if ($body !== null && !is_array($body)) {
                throw new InvalidArgumentsException("The {$bodyKey} argument must be an object.");
            }
            if ($tool['body']['type'] === 'form') {
                $form = (array) $body;
            } elseif ($body !== null) {
                $server['CONTENT_TYPE'] = 'application/json';
                $content = json_encode($body === [] ? (object) [] : $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
        }
        $uri = $outerRequest->getSchemeAndHttpHost() . $outerRequest->getBaseUrl() . $path;
        if ($query !== []) {
            $uri .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }

        return Request::create($uri, $tool['method'], $form, [], [], $server, $content);
    }

    /**
     * @return string|array
     */
    private function buildQueryValue($value, bool $explode)
    {
        if (!is_array($value)) {
            return $this->stringify($value);
        }
        $items = array_map([$this, 'stringify'], array_values($value));

        return $explode ? $items : implode(',', $items);
    }

    private function stringify($value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return is_scalar($value) ? (string) $value : (string) json_encode($value);
    }

    /**
     * The same steps that Concrete takes for a request matching a route.
     *
     * @see \Concrete\Core\Http\DefaultDispatcher::handleDispatch()
     */
    private function dispatch(Request $request): Response
    {
        $route = $this->router->matchRoute($request)->getRoute();
        $stack = new MiddlewareStack(new DispatcherDelegate(new RouteDispatcher($this->router, $route, [])));
        $stack->setApplication($this->app);
        foreach ($route->getMiddlewares() as $middleware) {
            $instance = $middleware->getMiddleware();
            $stack = $stack->withMiddleware(is_string($instance) ? $this->app->make($instance) : $instance, $middleware->getPriority());
        }

        return $stack->process($request);
    }

    private function buildErrorResponse(int $status, string $message): Response
    {
        return new Response(json_encode(['error' => $message]), $status, ['Content-Type' => 'application/json']);
    }
}
