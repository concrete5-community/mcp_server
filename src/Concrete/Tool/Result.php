<?php

declare(strict_types=1);

namespace Concrete\Package\McpServer\Tool;

defined('C5_EXECUTE') or die('Access Denied.');

final class Result
{
    /**
     * @var string
     */
    private $text;

    /**
     * @var bool
     */
    private $error;

    public function __construct(string $text, bool $error = false)
    {
        $this->text = $text;
        $this->error = $error;
    }

    public function getText(): string
    {
        return $this->text;
    }

    public function isError(): bool
    {
        return $this->error;
    }
}
