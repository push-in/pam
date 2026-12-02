<?php

declare(strict_types=1);

namespace Nimbus\Admin;

use Nimbus\App;

/**
 * Entry point of the optional admin panel over Arcano entities.
 *
 * ```php
 * Admin::panel($app, '/admin', loginUrl: '/login')
 *     ->resource(ProductAdmin::class)
 *     ->resource(Category::class);
 *
 * $app->gate()->define('viewAdmin', static fn (User $user): bool => $user->isAdmin);
 * ```
 *
 * The panel is a Vue application shipped pre-built with the package and a JSON API under
 * `{prefix}/api`; applications need no Node. Requires the session middleware
 * (SessionServiceProvider, which also checks CSRF), an `Auth\Authenticator` such as
 * `SessionAuthenticator` and, for resources, `pushinbr/arcano` (ArcanoServiceProvider).
 */
final class Admin
{
    /**
     * Registers the panel's routes under `$prefix`.
     *
     * @param ?string $loginUrl Where guests opening the panel are sent (with `?redirect=`); null answers 401.
     * @param ?string $views Deprecated since 0.8.2 and ignored (emits a deprecation notice): the
     *                       panel no longer renders templates on the server.
     */
    public static function panel(
        App $app,
        string $prefix = '/admin',
        ?string $loginUrl = null,
        string $title = 'Admin',
        ?string $views = null,
    ): AdminPanel {
        return new AdminPanel($app, $prefix, $loginUrl, $title, $views);
    }
}
