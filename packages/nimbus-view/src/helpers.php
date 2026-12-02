<?php

declare(strict_types=1);

use Nimbus\View\View;
use Nimbus\View\ViewFactory;

if (!function_exists('view')) {
    /**
     * A view of the default factory (ViewServiceProvider); return it from a route.
     *
     * @param array<string, mixed> $data
     */
    function view(string $name, array $data = []): View
    {
        return ViewFactory::default()->make($name, $data);
    }
}
