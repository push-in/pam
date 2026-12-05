<?php

declare(strict_types=1);

namespace Nimbus\Metrics;

/**
 * A second sink for the request durations `RequestMetrics` measures, with OpenTelemetry
 * semantic attribute names (`http.request.method`, `http.route`,
 * `http.response.status_code`). pushinbr/nimbus-otel records them in an OTel histogram.
 */
interface DurationRecorder
{
    /** @param array<string, string|int> $attributes */
    public function record(float $seconds, array $attributes): void;
}
