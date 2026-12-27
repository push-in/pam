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
use Nimbus\Testing\TestClient;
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

        $this->getJson('/admin/api/meta')->assertOk()
            ->assertJsonPath('tools', [['name' => 'queues', 'label' => 'Queues', 'endpoint' => '/admin/api/tools/queues']]);
        // Writes need the panel's CSRF token and manageQueues, which only 'admin' has.
        $this->postJson('/admin/api/tools/queues/default/failed/missing/retry')->assertStatus(419);
        [$browser, $headers] = $this->browser();
        $browser->postJson('/admin/api/tools/queues/default/failed/missing/retry', [], $headers)->assertNotFound();

        $this->actingAs(new TokenPrincipal('viewer', ['*'], 'test-token'));
        $this->getJson('/admin/api/tools/queues')->assertOk()->assertJsonPath('canManage', false);
        [$browser, $headers] = $this->browser();
        $browser->postJson('/admin/api/tools/queues/default/failed/missing/retry', [], $headers)->assertForbidden();

        $this->actingAs(new TokenPrincipal('staff', ['*'], 'test-token'));
        $this->getJson('/admin/api/tools/queues')->assertForbidden();
        $this->getJson('/admin/api/meta')->assertOk()->assertJsonPath('tools', []);
    }

    /** @return array{TestClient, array<string, string>} A client with the session cookie and the CSRF header from meta. */
    private function browser(): array
    {
        $meta = $this->getJson('/admin/api/meta')->assertOk();
        $header = $meta->json('csrf.header');
        $token = $meta->json('csrf.token');
        self::assertIsString($header);
        self::assertIsString($token);
        return [$this->client()->withCookiesFrom($meta), [$header => $token]];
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
        $gate->define(QueueDashboard::VIEW, static fn (Principal $user): bool => in_array($user->identifier(), ['admin', 'viewer'], true));
        $gate->define(QueueDashboard::MANAGE, static fn (Principal $user): bool => $user->identifier() === 'admin');
        (new QueueDashboard($gate))->queue(new InMemoryQueue('default'))->admin(Admin::panel($app, '/admin'));
        return $app;
    }
}
