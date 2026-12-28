<?php

declare(strict_types=1);

namespace Concrete\Package\McpServer;

use Concrete\Core\Error\ErrorList\ErrorList;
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
     * @param array $rows what people typed: every row should have a range (an IP address or a range) and a comment
     * @param \Concrete\Core\Error\ErrorList\ErrorList $errors where to add what's wrong with the rows
     *
     * @return array<string, string> the comments of the rows that are fine, by IP address or range in its canonical form
     */
    public function normalize(array $rows, ErrorList $errors): array
    {
        $result = [];
        $invalid = [];
        $repeated = [];
        foreach ($rows as $row) {
            $item = is_array($row) && is_string($row['range'] ?? null) ? trim($row['range']) : '';
            $comment = is_array($row) && is_string($row['comment'] ?? null) ? trim((string) preg_replace('/\s+/', ' ', $row['comment'])) : '';
            if ($item === '' && $comment === '') {
                continue;
            }
            $range = Factory::parseRangeString($item);
            if ($range === null) {
                $invalid[] = $item === '' ? $comment : $item;
            } elseif (isset($result[$range->toString()])) {
                $repeated[] = $item;
            } else {
                $result[$range->toString()] = $comment;
            }
        }
        if ($invalid !== []) {
            $errors->add(t('These are neither IP addresses nor ranges of IP addresses: %s', implode(', ', $invalid)));
        }
        if ($repeated !== []) {
            $errors->add(t('These IP addresses or ranges are listed more than once: %s', implode(', ', $repeated)));
        }

        return $result;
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
        foreach (array_keys($this->options->getAllowedIps()) as $item) {
            $range = Factory::parseRangeString($item);
            if ($range !== null && $range->contains($address)) {
                return true;
            }
        }

        return false;
    }
}
