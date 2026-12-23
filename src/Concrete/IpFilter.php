<?php

declare(strict_types=1);

namespace Concrete\Package\McpServer;

use Concrete\Core\Error\UserMessageException;
use IPLib\Address\AddressInterface;
use IPLib\Factory;

defined('C5_EXECUTE') or die('Access Denied.');

/**
 * Tells which IP addresses can use the MCP server.
 */
final class IpFilter
{
    /**
     * @var \Concrete\Package\McpServer\Options
     */
    private $options;

    public function __construct(Options $options)
    {
        $this->options = $options;
    }

    /**
     * @param string $list IP addresses and ranges, separated by spaces
     *
     * @throws \Concrete\Core\Error\UserMessageException when some of them can't be understood
     *
     * @return string[] the same ones in their canonical form, without duplicates
     */
    public function normalize(string $list): array
    {
        $result = [];
        $invalid = [];
        foreach (preg_split('/\s+/', $list, -1, PREG_SPLIT_NO_EMPTY) as $item) {
            $range = Factory::parseRangeString($item);
            if ($range === null) {
                $invalid[] = $item;
            } else {
                $result[] = $range->toString();
            }
        }
        if ($invalid !== []) {
            throw new UserMessageException(t('These are neither IP addresses nor ranges of IP addresses: %s', implode(' ', $invalid)));
        }

        return array_values(array_unique($result));
    }

    /**
     * @param \IPLib\Address\AddressInterface|null $address null if the IP address of the client is not known
     */
    public function isAllowed(?AddressInterface $address): bool
    {
        if (!$this->options->isIpFilterEnabled()) {
            return true;
        }
        if ($address === null) {
            return false;
        }
        foreach ($this->options->getAllowedIps() as $item) {
            $range = Factory::parseRangeString($item);
            if ($range !== null && $range->contains($address)) {
                return true;
            }
        }

        return false;
    }
}
