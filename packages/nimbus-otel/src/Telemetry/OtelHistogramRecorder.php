<?php

declare(strict_types=1);

namespace Nimbus\Telemetry;

use Nimbus\Metrics\DurationRecorder;
use OpenTelemetry\API\Metrics\HistogramInterface;

/** Records the durations `RequestMetrics` and `QueryMetrics` measure in an OpenTelemetry histogram. */
final readonly class OtelHistogramRecorder implements DurationRecorder
{
    public function __construct(private HistogramInterface $histogram)
    {
    }

    public function record(float $seconds, array $attributes): void
    {
        $named = [];
        foreach ($attributes as $name => $value) {
            if ($name !== '') {
                $named[$name] = $value;
            }
        }
        $this->histogram->record($seconds, $named);
    }
}
