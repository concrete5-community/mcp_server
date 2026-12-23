<?php

declare(strict_types=1);

namespace Concrete\Package\McpServer\Http;

use Symfony\Component\HttpFoundation\Response;

defined('C5_EXECUTE') or die('Access Denied.');

final class JsonResponder
{
    /**
     * @param array<string, string> $headers
     */
    public static function create($data, int $status = Response::HTTP_OK, array $headers = []): Response
    {
        return new Response(
            json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            $status,
            $headers + ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store']
        );
    }

    /**
     * @param array<string, string> $headers
     */
    public static function error(int $status, string $error, string $description, array $headers = []): Response
    {
        return self::create(['error' => $error, 'error_description' => $description], $status, $headers);
    }
}
