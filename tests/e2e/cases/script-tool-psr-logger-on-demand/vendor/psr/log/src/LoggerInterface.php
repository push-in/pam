<?php
namespace Psr\Log;

interface LoggerInterface
{
    public function info(string|\Stringable $message, array $context = []): void;

    public function log($level, string|\Stringable $message, array $context = []): void;
}
