<?php

declare(strict_types=1);

defined('C5_EXECUTE') or die('Access Denied.');

return [
    // The identifier of the only API integration whose tokens are accepted (empty: the MCP server is off)
    'client' => '',
    // Seconds: how old the list of the tools may be, for this website and for the MCP clients (0: never reuse it).
    // An Express object or an attribute added to the site shows up in the tools after this time
    'cacheLifetime' => 300,
    // Where the MCP server answers: the other addresses of this package start with it
    'path' => '/ccm/mcp',
    // Whether only the IP addresses in allowedIps can use the MCP server
    'ipFilter' => false,
    // IP addresses and ranges: for the other ones it's as if this package weren't installed
    'allowedIps' => [],
];
