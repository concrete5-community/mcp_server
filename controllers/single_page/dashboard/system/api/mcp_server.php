<?php

declare(strict_types=1);

namespace Concrete\Package\McpServer\Controller\SinglePage\Dashboard\System\Api;

use Concrete\Core\Entity\OAuth\Client;
use Concrete\Core\Error\UserMessageException;
use Concrete\Core\Page\Controller\DashboardPageController;
use Concrete\Package\McpServer\IpFilter;
use Concrete\Package\McpServer\Options;
use Concrete\Package\McpServer\PathValidator;
use Concrete\Package\McpServer\Urls;
use IPLib\Address\AddressInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

defined('C5_EXECUTE') or die('Access Denied.');

final class McpServer extends DashboardPageController
{
    public function view(): ?Response
    {
        $options = $this->app->make(Options::class);
        $urls = $this->app->make(Urls::class);
        $clients = [];
        if ($options->isApiEnabled()) {
            foreach ($this->entityManager->getRepository(Client::class)->findBy([], ['name' => 'ASC']) as $client) {
                $clients[] = ['identifier' => $client->getIdentifier(), 'name' => $client->getName()];
            }
        }
        $client = $options->getClient();
        $ip = $this->app->make(AddressInterface::class);
        $this->set('requirements', $this->getRequirements($options, $urls));
        $this->set('clients', $clients);
        $this->set('client', $client);
        $this->set('path', $options->getPath());
        $this->set('ipFilter', $options->isIpFilterEnabled());
        $allowedIps = [];
        foreach ($options->getAllowedIps() as $range => $comment) {
            $allowedIps[] = ['range' => $range, 'comment' => $comment];
        }
        $this->set('allowedIps', $allowedIps);
        $this->set('ip', (string) $ip);
        $this->set('ipAllowed', $this->app->make(IpFilter::class)->isAllowed($ip));
        $this->set('available', $options->isAvailable());
        $this->set('redirectUris', $client === null ? [] : array_values(array_filter(explode('|', (string) $client->getSpecifiedRedirectUri()))));
        $this->set('checkData', [
            'endpoint' => $urls->getEndpoint(),
            'resourceMetadata' => $urls->getResourceMetadata(),
            'authorizationServerMetadata' => $urls->getAuthorizationServerMetadata(),
            'issuer' => $urls->getIssuer(),
            'origin' => $urls->getOrigin(),
        ]);

        return null;
    }

    /**
     * Called with ConcreteFetch: the page shows the errors and keeps what people typed.
     */
    public function save(): JsonResponse
    {
        if (!$this->token->validate('mcp_server-save')) {
            $this->error->add($this->token->getErrorMessage());
        }
        $identifier = (string) $this->request->request->get('client', '');
        if ($identifier !== '' && $this->entityManager->find(Client::class, $identifier) === null) {
            $this->error->add(t('Unable to find the API integration specified.'));
        }
        $path = (string) $this->request->request->get('path', '');
        try {
            $path = $this->app->make(PathValidator::class)->validate($path);
        } catch (UserMessageException $x) {
            $this->error->add($x);
        }
        $ipFilter = (bool) $this->request->request->get('ipFilter');
        $rows = $this->request->request->all()['allowedIps'] ?? null;
        $numErrors = count($this->error->getList());
        $allowedIps = $this->app->make(IpFilter::class)->normalize(is_array($rows) ? $rows : [], $this->error);
        if ($ipFilter && $allowedIps === [] && count($this->error->getList()) === $numErrors) {
            $this->error->add(t('Specify the IP addresses that can use the MCP server, or let every IP address use it.'));
        }
        if (!$this->error->has()) {
            try {
                $this->app->make(Options::class)->setClientIdentifier($identifier)->setPath($path)->setIpFilter($ipFilter, $allowedIps);
            } catch (UserMessageException $x) {
                $this->error->add($x);
            }
        }
        if ($this->error->has()) {
            return new JsonResponse($this->error, Response::HTTP_BAD_REQUEST);
        }
        // Displayed when the page is loaded again
        $this->flash('success', $identifier === '' ? t('The MCP server has been disabled.') : t('The MCP server has been configured.'));

        return new JsonResponse(['saved' => true]);
    }

    /**
     * @return array[] every item has: state (ok, warning or error), message, and the path of the dashboard page where to fix it (if any)
     */
    private function getRequirements(Options $options, Urls $urls): array
    {
        $result = [];
        $result[] = $options->isApiEnabled()
            ? ['state' => 'ok', 'message' => t('The API is enabled.')]
            : ['state' => 'error', 'message' => t('The API is not enabled.'), 'fix' => '/dashboard/system/api/settings'];
        if ($options->isApiEnabled()) {
            $result[] = $options->isGrantTypeEnabled('authorization_code')
                ? ['state' => 'ok', 'message' => t('The "Authorization Code" grant type is enabled.')]
                : ['state' => 'error', 'message' => t('The "Authorization Code" grant type is not enabled: nobody can sign in.'), 'fix' => '/dashboard/system/api/settings'];
            $result[] = $options->isGrantTypeEnabled('refresh_token')
                ? ['state' => 'ok', 'message' => t('The "Refresh Token" grant type is enabled.')]
                : ['state' => 'warning', 'message' => t('The "Refresh Token" grant type is not enabled: people will have to sign in again every time their access expires.'), 'fix' => '/dashboard/system/api/settings'];
        }
        $result[] = $urls->hasPrettyUrls()
            ? ['state' => 'ok', 'message' => t('The pretty URLs are enabled.')]
            : ['state' => 'error', 'message' => t('The pretty URLs are not enabled: the AI agents can\'t find out how to sign in.'), 'fix' => '/dashboard/system/seo/urls'];
        if ($urls->getIssuer() === '') {
            $result[] = ['state' => 'error', 'message' => t('The website has no canonical URL.'), 'fix' => '/dashboard/system/seo/urls'];
        } else {
            $result[] = $urls->isSecure()
                ? ['state' => 'ok', 'message' => t('The canonical URL of the website uses HTTPS.')]
                : ['state' => 'warning', 'message' => t('The canonical URL of the website does not use HTTPS: many AI agents refuse to connect.'), 'fix' => '/dashboard/system/seo/urls'];
            if ($urls->isInSubdirectory()) {
                $result[] = ['state' => 'warning', 'message' => t('The website is in a subdirectory of its domain: the AI agents look for the sign-in instructions in the root of the domain, so they may not be able to connect.')];
            }
        }

        return $result;
    }
}
