<?php

declare(strict_types=1);

// Served by `pam start --workers 2 --task-workers 1` in RequestMetricsWorkersTest. The
// application boots before PAM forks the workers, as a real app does with the post-boot zygote.

use Nimbus\App;
use Nimbus\Metrics\MetricsEndpoint;
use Nimbus\Metrics\MetricsRegistry;
use Nimbus\Metrics\RequestMetrics;
use Pam\Http\Request;
use Pam\Http\Response;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$metrics = MetricsRegistry::shared();
$app = new App(discoverPackages: false);
$app->observe(new RequestMetrics($metrics, $app->container()));
(new MetricsEndpoint($metrics))->register($app);
$app->get('/', static fn (Request $request, Response $response): Response => $response->json([
    'worker' => getenv('PAM_WORKER_ID'),
]));
$app->listen((int) getenv('PAM_PORT'));
