<?php

declare(strict_types=1);

namespace PamSymfonySmoke;

use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\EventStreamResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ServerEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/**
 * A FrameworkBundle application served by Pam: /mode answers the runtime
 * mode Symfony reads for the request (kernel.runtime_mode.*, from
 * APP_RUNTIME_MODE), and /boom fails. With APP_RUNTIME_MODE unset, the
 * embed SAPI counts as the CLI; FrameworkBundle before 7.4.24/8.1.12 then
 * put the whole exception in a production error response (CVE-2026-133762).
 * /terminate-work has a kernel.terminate listener that works for 300 ms, and
 * /terminated counts the listener's runs (native.php, fastcgi_finish_request()).
 * /events streams 3 server-sent events 300 ms apart: EventStreamResponse
 * flushes each one only outside the cli, phpdbg and embed SAPIs (#1481).
 */
final class Kernel extends BaseKernel implements EventSubscriberInterface
{
    use MicroKernelTrait;

    private int $terminated = 0;

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::TERMINATE => 'onTerminate'];
    }

    public function onTerminate(TerminateEvent $event): void
    {
        if ($event->getRequest()->getPathInfo() === '/terminate-work') {
            usleep(300_000);
            $this->terminated++;
        }
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
    }

    public function getCacheDir(): string
    {
        return (getenv('PAM_SMOKE_VAR') ?: $this->getProjectDir() . '/var') . '/cache/' . $this->environment;
    }

    public function getLogDir(): string
    {
        return (getenv('PAM_SMOKE_VAR') ?: $this->getProjectDir() . '/var') . '/log';
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'secret' => '%env(APP_SECRET)%',
            'http_method_override' => false,
            'handle_all_throwables' => true,
        ]);
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('boom', '/boom')->controller('kernel::boom');
        $routes->add('mode', '/mode')->controller('kernel::mode');
        $routes->add('terminate_work', '/terminate-work')->controller('kernel::terminateWork');
        $routes->add('terminated', '/terminated')->controller('kernel::terminated');
        $routes->add('events', '/events')->controller('kernel::events');
    }

    public function terminateWork(): Response
    {
        return new Response('sent', 201, ['x-smoke' => 'terminate']);
    }

    public function events(): EventStreamResponse
    {
        return new EventStreamResponse(static function (): iterable {
            for ($i = 1; $i <= 3; $i++) {
                if ($i > 1) {
                    usleep(300_000);
                }
                yield new ServerEvent("tick {$i}", type: 'tick');
            }
        });
    }

    public function terminated(): JsonResponse
    {
        return new JsonResponse(['terminated' => $this->terminated]);
    }

    public function boom(): never
    {
        throw new \RuntimeException('pam-smoke-boom');
    }

    public function mode(): JsonResponse
    {
        return new JsonResponse([
            'server' => $_SERVER['APP_RUNTIME_MODE'] ?? null,
            'web' => $this->getContainer()->getParameter('kernel.runtime_mode.web'),
            'worker' => $this->getContainer()->getParameter('kernel.runtime_mode.worker'),
        ]);
    }
}
