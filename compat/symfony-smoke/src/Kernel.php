<?php

declare(strict_types=1);

namespace PamSymfonySmoke;

use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/**
 * A FrameworkBundle application with one failing route, served by Pam:
 * with APP_RUNTIME_MODE unset, the embed SAPI counts as the CLI, and
 * FrameworkBundle before 7.4.24/8.1.12 renders the whole exception
 * (CVE-2026-133762).
 */
final class Kernel extends BaseKernel
{
    use MicroKernelTrait;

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
