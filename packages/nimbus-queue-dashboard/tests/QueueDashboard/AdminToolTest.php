<?php

declare(strict_types=1);

namespace Nimbus\Tests\QueueDashboard;

use Nimbus\Admin\Admin;
use Nimbus\Admin\AdminPanel;
use Nimbus\App;
use Nimbus\Auth\Gate;
use Nimbus\Auth\Principal;
use Nimbus\Auth\TokenPrincipal;
use Nimbus\QueueDashboard\QueueDashboard;
use Nimbus\Session\MemorySessionStore;
use Nimbus\Session\SessionServiceProvider;
use Nimbus\Testing\TestCase;
use PHPUnit\Framework\Attributes\CoversClass;

/** The dashboard as the `queues` tool of the admin panel. */
#[CoversClass(QueueDashboard::class)]
final class AdminToolTest extends TestCase
{
    public function testTheToolServesTheApiBehindBothAbilities(): void
    {
        $this->actingAs(new TokenPrincipal('admin', ['*'], 'test-token'));
        $this->getJson('/admin/api/tools/queues')->assertOk()->assertJsonPath('queues.0.name', 'default');
        $this->getJson('/admin/api/tools/queues/default/jobs?state=failed')->assertOk()->assertJsonCount(0, 'data');

        $this->actingAs(new TokenPrincipal('staff', ['*'], 'test-token'));
        $this->getJson('/admin/api/tools/queues')->assertForbidden();
    }

    protected function setUp(): void
    {
        if (!method_exists(AdminPanel::class, 'tool')) {
            self::markTestSkipped('This nimbus-admin has no AdminPanel::tool() yet.');
        }
        parent::setUp();
    }

    protected function createApplication(): App
    {
        $app = new App(false);
        $app->provider(new SessionServiceProvider(new MemorySessionStore()));
        $gate = $app->container()->get(Gate::class);
        self::assertInstanceOf(Gate::class, $gate);
        $gate->define('viewAdmin', static fn (Principal $user): bool => true);
        $gate->define(QueueDashboard::VIEW, static fn (Principal $user): bool => $user->identifier() === 'admin');
        (new QueueDashboard($gate))->queue(new InMemoryQueue('default'))->admin(Admin::panel($app, '/admin'));
        return $app;
    }
}
