<?php

declare(strict_types=1);

namespace Concrete\Package\McpServer;

use Concrete\Core\Error\UserMessageException;
use Concrete\Core\Page\Page;
use Concrete\Core\Routing\Router;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\RequestContext;

defined('C5_EXECUTE') or die('Access Denied.');

/**
 * Tells whether the MCP server can be moved to a path.
 */
final class PathValidator
{
    /**
     * @var \Concrete\Core\Routing\Router
     */
    private $router;

    /**
     * @var \Concrete\Package\McpServer\Options
     */
    private $options;

    /**
     * @var \Concrete\Package\McpServer\Urls
     */
    private $urls;

    public function __construct(Router $router, Options $options, Urls $urls)
    {
        $this->router = $router;
        $this->options = $options;
        $this->urls = $urls;
    }

    /**
     * @throws \Concrete\Core\Error\UserMessageException when the path can't be used
     *
     * @return string the path to be saved
     */
    public function validate(string $path): string
    {
        $path = '/' . trim(trim($path), '/');
        if (!$this->options->isPath($path)) {
            throw new UserMessageException(t('The path must start with a slash, and its parts can only contain letters, digits, dashes and underscores.'));
        }
        $currentPath = $this->options->getPath();
        if ($path === $currentPath) {
            return $path;
        }
        $first = explode('/', $path)[1];
        if (file_exists(DIR_BASE . '/' . $first)) {
            // The web server would look for it on the disk, or refuse it
            throw new UserMessageException(t('The path can\'t start with /%s: it\'s a file or a directory of the website.', $first));
        }
        $pagePath = $this->getPagePath($path);
        if ($pagePath !== '') {
            // The routes win over the pages, and over the actions of their controllers
            throw new UserMessageException(t('The path can\'t be the one of a page, or be inside it: %s is a page of the website.', $pagePath));
        }
        $currentPaths = $this->urls->getPathsFor($currentPath);
        foreach ($this->urls->getPathsFor($path) as $newPath) {
            if (!in_array($newPath, $currentPaths, true) && $this->isRoute($newPath)) {
                throw new UserMessageException(t('The path can\'t be used: the website already answers at %s.', $newPath));
            }
        }

        return $path;
    }

    /**
     * The path of the page at the given path or at one of its ancestors (empty if none).
     */
    private function getPagePath(string $path): string
    {
        while ($path !== '') {
            $page = Page::getByPath($path);
            if ($page && !$page->isError() && $page->getCollectionID()) {
                return $path;
            }
            $path = substr($path, 0, (int) strrpos($path, '/'));
        }

        return '';
    }

    private function isRoute(string $path): bool
    {
        try {
            $this->router->getRouteByPath($path, new RequestContext());
        } catch (MethodNotAllowedException $x) {
            return true;
        } catch (ResourceNotFoundException $x) {
            return false;
        }

        return true;
    }
}
