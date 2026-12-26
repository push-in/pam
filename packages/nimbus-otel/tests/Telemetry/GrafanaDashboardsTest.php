<?php

declare(strict_types=1);

namespace Nimbus\Tests\Telemetry;

use Nimbus\App;
use Nimbus\Cache\MemoryStore;
use Nimbus\Database\ArcanoDatabaseProvider;
use Nimbus\Database\DatabaseConfig;
use Nimbus\Jobs\JobOutcome;
use Nimbus\Metrics\MetricsRegistry;
use Nimbus\Telemetry\MetricSeries;
use Nimbus\Telemetry\Telemetry;
use Pam\Http\Request;
use Pam\Http\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The dashboards in `resources/grafana/` query only series that exist, and every series the
 * package claims to write is written.
 */
#[CoversClass(MetricSeries::class)]
#[CoversClass(Telemetry::class)]
final class GrafanaDashboardsTest extends TestCase
{
    private const string DASHBOARDS = __DIR__ . '/../../resources/grafana';

    private const array UIDS = [
        'nimbus-http.json' => 'nimbus-http',
        'nimbus-jobs.json' => 'nimbus-jobs',
        'nimbus-cache-db.json' => 'nimbus-cache-db',
    ];

    /** PromQL words that are not series names. */
    private const array KEYWORDS = ['and', 'or', 'unless', 'offset', 'bool'];

    /** @return iterable<string, array{string}> */
    public static function dashboards(): iterable
    {
        foreach (array_keys(self::UIDS) as $file) {
            yield $file => [$file];
        }
    }

    public function testTheDirectoryHoldsExactlyTheDocumentedDashboards(): void
    {
        $files = array_map('basename', glob(self::DASHBOARDS . '/*.json') ?: []);
        sort($files);
        $expected = array_keys(self::UIDS);
        sort($expected);

        self::assertSame($expected, $files);
    }

    #[DataProvider('dashboards')]
    public function testDashboardImportsWithOnlyThePrometheusDatasource(string $file): void
    {
        $dashboard = self::dashboard($file);

        self::assertSame(self::UIDS[$file], $dashboard['uid'] ?? null);
        self::assertIsString($dashboard['title'] ?? null);
        self::assertStringStartsWith('Nimbus / ', $dashboard['title']);
        self::assertNull($dashboard['id'] ?? null, 'An exported id would overwrite another dashboard on import.');
        self::assertSame([[
            'name' => 'DS_PROMETHEUS',
            'label' => 'Prometheus',
            'description' => 'Prometheus that scrapes /metrics/app',
            'type' => 'datasource',
            'pluginId' => 'prometheus',
            'pluginName' => 'Prometheus',
        ]], $dashboard['__inputs'] ?? null);
        $datasources = array_fill_keys(self::datasources($dashboard), true);
        unset($datasources['-- Grafana --']);
        self::assertSame(['${DS_PROMETHEUS}'], array_keys($datasources), 'Every query goes to the ${DS_PROMETHEUS} input.');
    }

    #[DataProvider('dashboards')]
    public function testEveryQueriedSeriesIsWrittenByNimbusOrPam(string $file): void
    {
        $known = MetricSeries::all();
        $queried = [];
        foreach (self::queries(self::dashboard($file)) as $query) {
            foreach (self::seriesIn($query) as $name) {
                $queried[$name] = true;
                $base = (string) preg_replace('/_(bucket|count|sum)$/', '', $name);
                if (!isset($known[$name]) && isset($known[$base]) && $known[$base] === 'histogram') {
                    continue;
                }
                self::assertArrayHasKey($name, $known, "{$file} queries {$name}, which nothing writes:\n{$query}");
            }
        }

        self::assertNotEmpty($queried);
    }

    public function testEveryApplicationSeriesIsQueriedByADashboard(): void
    {
        $queried = [];
        foreach (array_keys(self::UIDS) as $file) {
            foreach (self::queries(self::dashboard($file)) as $query) {
                foreach (self::seriesIn($query) as $name) {
                    $queried[(string) preg_replace('/_(bucket|count|sum)$/', '', $name)] = true;
                }
            }
        }

        self::assertSame([], array_values(array_diff(array_keys(MetricSeries::all()), array_keys($queried))));
    }

    public function testSeriesNamesAreReadFromPromQl(): void
    {
        self::assertSame(
            ['http_server_request_duration_seconds_bucket'],
            self::seriesIn('histogram_quantile(0.95, sum by (le, http_route) (rate(http_server_request_duration_seconds_bucket{job=~"$job",http_route=~"$route"}[$__rate_interval])))'),
        );
        self::assertSame(
            ['pam_cluster_worker_info'],
            self::seriesIn('count(pam_cluster_worker_info{job=~"$runtime_job",state="4"}) or vector(0)'),
        );
        self::assertSame(['nimbus_workers'], self::seriesIn('label_values(nimbus_workers{job=~"$job"}, namespace)'));
        self::assertSame(
            ['nimbus_queue_depth', 'nimbus_queue_pending'],
            self::seriesIn('label_values({__name__=~"nimbus_queue_depth|nimbus_queue_pending", job=~"$job"}, queue)'),
        );
    }

    /** The application series are what the code renders, with the same types. */
    public function testTheApplicationSeriesAreWhatTheCodeWrites(): void
    {
        $metrics = new MetricsRegistry();
        $telemetry = Telemetry::create($metrics);
        $app = new App(discoverPackages: false);
        $databases = new ArcanoDatabaseProvider(new DatabaseConfig('default', [
            'default' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        ]));
        $app->container()->instance(ArcanoDatabaseProvider::class, $databases);
        $telemetry->install($app);
        $telemetry->queueDepth('default', static fn (): int => 0);
        $cache = $telemetry->cacheStore(new MemoryStore(), 'memory');
        $job = $telemetry->job(static fn (object $job): JobOutcome => JobOutcome::Complete);
        $app->get('/ping', static function (Request $request, Response $response) use ($databases, $cache, $job): Response {
            $databases->database()->execute('SELECT 1');
            $cache->get('key');
            $job instanceof \Nimbus\Jobs\JobHandler ? $job->handle(new \stdClass()) : $job(new \stdClass());
            return $response->json(['ok' => true]);
        });

        $app->handle(new Request('GET', '/ping', [], [], ''), new Response());

        preg_match_all('/^# TYPE (\S+) (\S+)$/m', $metrics->render(), $types, PREG_SET_ORDER);
        $written = [];
        foreach ($types as [, $name, $type]) {
            $written[$name] = $type;
        }
        ksort($written);
        $claimed = MetricSeries::APPLICATION;
        ksort($claimed);
        self::assertSame($claimed, $written);
    }

    public function testTheQueueDashboardSeriesAreWhatItsPackageWrites(): void
    {
        $source = __DIR__ . '/../../../nimbus-queue-dashboard/src/QueueDashboard.php';
        if (!is_file($source)) {
            self::markTestSkipped('Needs the push-in/pam monorepo checkout.');
        }
        $code = (string) file_get_contents($source);
        self::assertStringContainsString("'nimbus_queue_' . \$field", $code);
        self::assertSame(1, preg_match('/\$gauges = \[(.*?)\];/s', $code, $gauges));
        preg_match_all("/'(\w+)' =>/", $gauges[1], $fields);
        $written = array_fill_keys(array_map(static fn (string $field): string => 'nimbus_queue_' . $field, $fields[1]), 'gauge');

        self::assertSame(MetricSeries::QUEUE_DASHBOARD, $written);
    }

    public function testTheRuntimeSeriesAreWhatTheControlPlaneServes(): void
    {
        $source = __DIR__ . '/../../../../c/src/control_render.c';
        if (!is_file($source)) {
            self::markTestSkipped('Needs the push-in/pam monorepo checkout.');
        }
        $code = (string) file_get_contents($source);
        foreach (MetricSeries::RUNTIME as $name => $type) {
            self::assertStringContainsString("\"# TYPE {$name} {$type}\\n\"", $code);
        }
    }

    /** @return array<array-key, mixed> */
    private static function dashboard(string $file): array
    {
        $dashboard = json_decode((string) file_get_contents(self::DASHBOARDS . '/' . $file), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($dashboard);
        return $dashboard;
    }

    /**
     * The `uid` of every `datasource` reference, at any depth.
     *
     * @param array<array-key, mixed> $node
     * @return list<string>
     */
    private static function datasources(array $node): array
    {
        $uids = [];
        foreach ($node as $key => $value) {
            if (!is_array($value)) {
                continue;
            }
            if ($key === 'datasource') {
                self::assertIsString($value['uid'] ?? null, 'Datasource references carry a uid.');
                $uids[] = $value['uid'];
            }
            array_push($uids, ...self::datasources($value));
        }
        return $uids;
    }

    /**
     * The PromQL of every panel target and every query variable.
     *
     * @param array<array-key, mixed> $dashboard
     * @return list<string>
     */
    private static function queries(array $dashboard): array
    {
        $queries = [];
        $panels = $dashboard['panels'] ?? [];
        self::assertIsArray($panels);
        foreach ($panels as $panel) {
            self::assertIsArray($panel);
            foreach (is_array($panel['targets'] ?? null) ? $panel['targets'] : [] as $target) {
                self::assertIsArray($target);
                self::assertIsString($target['expr'] ?? null, 'Every target has a PromQL expression.');
                $queries[] = $target['expr'];
            }
        }
        $variables = $dashboard['templating']['list'] ?? [];
        self::assertIsArray($variables);
        foreach ($variables as $variable) {
            self::assertIsArray($variable);
            if (($variable['type'] ?? null) === 'query') {
                self::assertIsArray($variable['query'] ?? null);
                self::assertIsString($variable['query']['query'] ?? null);
                self::assertSame($variable['definition'] ?? null, $variable['query']['query']);
                $queries[] = $variable['query']['query'];
            }
        }
        return $queries;
    }

    /** @return list<string> Series names in a PromQL expression, in order of appearance. */
    private static function seriesIn(string $query): array
    {
        $names = [];
        if (preg_match_all('/__name__\s*=~?\s*"([^"]*)"/', $query, $alternatives)) {
            foreach ($alternatives[1] as $alternative) {
                array_push($names, ...explode('|', $alternative));
            }
        }
        $expression = (string) preg_replace('/"(?:[^"\\\\]|\\\\.)*"/', '""', $query);
        $expression = (string) preg_replace('/\{[^}]*\}/', '', $expression);
        $expression = (string) preg_replace('/\[[^\]]*\]/', '', $expression);
        $expression = (string) preg_replace('/\b(?:by|without|on|ignoring|group_left|group_right)\s*\([^)]*\)/', '', $expression);
        $expression = (string) preg_replace('/\blabel_values\(([^,()]*),[^)]*\)/', '$1', $expression);
        preg_match_all('/(?<![\w$.])[a-zA-Z_:][a-zA-Z0-9_:]*\b(?!\s*\()/', $expression, $tokens);
        foreach ($tokens[0] as $token) {
            if (!in_array($token, self::KEYWORDS, true)) {
                $names[] = $token;
            }
        }
        return array_values(array_unique($names));
    }
}
