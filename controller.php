<?php

declare(strict_types=1);

namespace Concrete\Package\McpServer;

use Concrete\Core\Database\EntityManager\Provider\ProviderInterface;
use Concrete\Core\Entity\Package as PackageEntity;
use Concrete\Core\Package\Package;
use Concrete\Core\Routing\Router;
use Concrete\Package\McpServer\Http\DiscoveryController;
use Concrete\Package\McpServer\Http\EndpointController;
use IPLib\Address\AddressInterface;

defined('C5_EXECUTE') or die('Access Denied.');

final class Controller extends Package implements ProviderInterface
{
    protected $pkgHandle = 'mcp_server';

    protected $pkgVersion = '0.3.0';

    /**
     * {@inheritdoc}
     *
     * @see \Concrete\Core\Package\Package::$appVersionRequired
     */
    protected $appVersionRequired = '9.5.8';

    /**
     * {@inheritdoc}
     *
     * @see \Concrete\Core\Package\Package::$phpVersionRequired
     */
    protected $phpVersionRequired = '7.3';

    /**
     * The version being upgraded (empty when it's not known).
     *
     * @var string
     */
    private static $upgradingFromVersion = '';

    /**
     * {@inheritdoc}
     *
     * @see \Concrete\Core\Package\Package::getPackageName()
     */
    public function getPackageName(): string
    {
        return t('MCP Server');
    }

    /**
     * {@inheritdoc}
     *
     * @see \Concrete\Core\Package\Package::getPackageDescription()
     */
    public function getPackageDescription(): string
    {
        return t('Let AI agents work with this website through its API, by making it a Model Context Protocol (MCP) server.');
    }

    /**
     * {@inheritdoc}
     *
     * @see \Concrete\Core\Database\EntityManager\Provider\ProviderInterface::getDrivers()
     */
    public function getDrivers(): array
    {
        return [];
    }

    /**
     * {@inheritdoc}
     *
     * @see \Concrete\Core\Package\Package::install()
     */
    public function install(): PackageEntity
    {
        $result = parent::install();
        $this->installContentFile('config/install.xml');

        return $result;
    }

    /**
     * {@inheritdoc}
     *
     * @see \Concrete\Core\Package\Package::upgrade()
     */
    public function upgrade(): void
    {
        parent::upgrade();
        $this->installContentFile('config/install.xml');
        if (self::$upgradingFromVersion !== '' && version_compare(self::$upgradingFromVersion, '0.3.0', '<')) {
            $this->addCommentsToAllowedIps();
        }
    }

    /**
     * {@inheritdoc}
     *
     * @see \Concrete\Core\Package\Package::upgradeCoreData()
     */
    public function upgradeCoreData(): void
    {
        $entity = $this->getPackageEntity();
        if (self::$upgradingFromVersion === '' && $entity !== null) {
            // The only moment to read it: the version of the entity is about to become the new one
            self::$upgradingFromVersion = (string) $entity->getPackageVersion();
        }
        parent::upgradeCoreData();
    }

    public function on_start(): void
    {
        if (!$this->app->make(IpFilter::class)->isAllowed($this->app->make(AddressInterface::class))) {
            // For the other IP addresses it's as if this package weren't installed
            return;
        }
        $router = $this->app->make(Router::class);
        $urls = $this->app->make(Urls::class);
        $router->all($urls->getEndpointPath(), [EndpointController::class, 'handle']);
        $router->get($urls->getResourceMetadataPath(), [DiscoveryController::class, 'protectedResource']);
        // Where the clients that don't read the WWW-Authenticate header look for it
        $router->get(Urls::PATH_WELL_KNOWN_RESOURCE, [DiscoveryController::class, 'protectedResource']);
        $router->get(Urls::PATH_WELL_KNOWN_RESOURCE . $urls->getEndpointPath(), [DiscoveryController::class, 'protectedResource']);
        $router->get($urls->getJwksPath(), [DiscoveryController::class, 'jwks']);
        $router->get(Urls::PATH_AUTHORIZATION_SERVER, [DiscoveryController::class, 'authorizationServer']);
        $router->get(Urls::PATH_OPENID_CONFIGURATION, [DiscoveryController::class, 'openidConfiguration']);
    }

    /**
     * Before 0.3.0 the allowed IP addresses were a list: now they are the keys, and the values are their comments.
     */
    private function addCommentsToAllowedIps(): void
    {
        $config = $this->getFileConfig();
        $allowedIps = $config->get('options.allowedIps');
        if (!is_array($allowedIps)) {
            return;
        }
        $migrated = [];
        foreach ($allowedIps as $key => $value) {
            if (!is_int($key)) {
                $migrated[$key] = $value;
            } elseif (is_string($value) && !isset($migrated[$value])) {
                $migrated[$value] = '';
            }
        }
        if ($migrated !== $allowedIps) {
            $config->save('options.allowedIps', $migrated);
        }
    }
}
