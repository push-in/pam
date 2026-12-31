<?php

declare(strict_types=1);

namespace Pam\Observability {
    enum SpanStatus: int
    {
        case Unset = 1;
        case Ok = 2;
        case Error = 3;
    }

    final class Telemetry
    {
        private static ?bool $openTelemetryAvailable = null;

        private const REQUEST_ID = 'pam.telemetry.request_id';
        private const REQUEST_SCOPE = 'pam.telemetry.request_scope';
        private const TRACEPARENT = 'pam.telemetry.traceparent';

        public static function beginRequest(string $requestId, string $traceparent): void
        {
            \Pam\Async\FiberContext::setMany(self::requestContext($requestId, $traceparent));
            self::activateRequestTrace($traceparent);
        }

        /**
         * $values with the Fiber context values beginRequest() sets, for a
         * dispatcher that sets them together with its own: one context write
         * per request.
         *
         * @internal
         * @param array<string, mixed> $values
         * @return array<string, mixed>
         */
        public static function requestContext(string $requestId, string $traceparent, array $values = []): array
        {
            $values[self::REQUEST_ID] = $requestId;
            $values[self::TRACEPARENT] = $traceparent;
            return $values;
        }

        /**
         * The rest of beginRequest(), after requestContext() is in the Fiber
         * context: activates the request's trace when OpenTelemetry is
         * installed.
         *
         * @internal
         */
        public static function activateRequestTrace(string $traceparent): void
        {
            self::$openTelemetryAvailable ??= class_exists(
                \OpenTelemetry\API\Trace\Propagation\TraceContextPropagator::class,
            );
            if (self::$openTelemetryAvailable) {
                $scope = \OpenTelemetry\API\Trace\Propagation\TraceContextPropagator::getInstance()
                    ->extract(
                        ['traceparent' => $traceparent],
                        context: \OpenTelemetry\Context\Context::getRoot(),
                    )
                    ->activate();
                \Pam\Async\FiberContext::set(self::REQUEST_SCOPE, $scope);
            }
        }

        /**
         * endRequest() for a caller that clears the Fiber's context right
         * after: only the OpenTelemetry scope needs detaching.
         *
         * @internal
         */
        public static function endRequestBeforeContextClear(): void
        {
            if (self::$openTelemetryAvailable !== false) {
                self::endRequest();
            }
        }

        public static function endRequest(): void
        {
            $scope = \Pam\Async\FiberContext::get(self::REQUEST_SCOPE);
            if (is_object($scope) && method_exists($scope, 'detach')) {
                $scope->detach();
            }
            \Pam\Async\FiberContext::removeMany([
                self::REQUEST_SCOPE,
                self::REQUEST_ID,
                self::TRACEPARENT,
            ]);
        }

        /**
         * The longest record line, without its newline: with it, PIPE_BUF.
         * The runtime writes each line with one write(2), which a pipe
         * (systemd, Docker) keeps whole up to PIPE_BUF, so the lines of the
         * workers of `pam start` never interleave.
         */
        public const MAX_RECORD_BYTES = 4095;

        /** @param array<string, mixed> $context */
        public static function log(string $level, string $message, array $context = []): void
        {
            $replace = [];
            foreach ($context as $key => $value) {
                if (is_scalar($value) || $value === null || $value instanceof \Stringable) {
                    $replace['{' . $key . '}'] = (string) $value;
                }
            }
            error_log(self::recordLine([
                'timestamp' => (int) floor(microtime(true) * 1000),
                'level' => strtolower($level),
                'message' => strtr($message, $replace),
                'context' => $context,
                'requestId' => \Pam\Async\FiberContext::get(self::REQUEST_ID),
                'traceparent' => \Pam\Async\FiberContext::get(self::TRACEPARENT),
                'worker' => getenv('PAM_WORKER_ID') ?: 'standalone',
            ]));
        }

        /**
         * One JSON line of at most MAX_RECORD_BYTES. Bytes that are not
         * UTF-8 (an exception message that copies the request) become
         * U+FFFD: the record is never lost to a JsonException. A longer
         * record keeps its fields with the message and the context's
         * strings cut, and says so with "truncated": true.
         *
         * @param array<string, mixed> $record
         */
        private static function recordLine(array $record): string
        {
            $line = self::encodeRecord($record);
            if (strlen($line) <= self::MAX_RECORD_BYTES) {
                return $line;
            }
            $record['truncated'] = true;
            foreach ([1024, 256, 64] as $limit) {
                $line = self::encodeRecord(self::shortened($record, $limit));
                if (strlen($line) <= self::MAX_RECORD_BYTES) {
                    return $line;
                }
            }
            // A context too wide to cut further (thousands of keys).
            $record['context'] = [];

            return self::encodeRecord(self::shortened($record, 64));
        }

        /** @param array<array-key, mixed> $record */
        private static function encodeRecord(array $record): string
        {
            $line = json_encode(
                $record,
                JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            );

            return $line === false ? '{"level":"error","message":"log record could not be encoded"}' : $line;
        }

        /**
         * Every string longer than $limit bytes, cut there (on a character
         * boundary) with an ellipsis; nested arrays too.
         *
         * @param array<array-key, mixed> $values
         * @return array<array-key, mixed>
         */
        private static function shortened(array $values, int $limit): array
        {
            foreach ($values as $key => $value) {
                if (is_array($value)) {
                    $values[$key] = self::shortened($value, $limit);
                } elseif (is_string($value) && strlen($value) > $limit) {
                    // Back to the first byte of a character cut in half.
                    $end = $limit;
                    while ($end > 0 && (ord($value[$end]) & 0xC0) === 0x80) {
                        $end--;
                    }
                    $values[$key] = substr($value, 0, $end) . '…';
                }
            }

            return $values;
        }

        /** @param array<string, scalar|null> $attributes */
        public static function span(string $name, callable $operation, array $attributes = []): mixed
        {
            if ($name === '') {
                throw new \InvalidArgumentException('Span name cannot be empty.');
            }
            $started = microtime(true);
            $externalSpan = null;
            $scope = null;
            try {
                if (class_exists(\OpenTelemetry\API\Globals::class)) {
                    $tracer = \OpenTelemetry\API\Globals::tracerProvider()->getTracer('pam');
                    $externalSpan = $tracer->spanBuilder($name)->startSpan();
                    foreach ($attributes as $key => $value) {
                        if ($key === '') {
                            throw new \InvalidArgumentException('Span attribute names cannot be empty.');
                        }
                        $externalSpan->setAttribute($key, $value);
                    }
                    $scope = $externalSpan->activate();
                }
                $result = $operation();
                $externalSpan?->setStatus(\OpenTelemetry\API\Trace\StatusCode::STATUS_OK);
                return $result;
            } catch (\Throwable $error) {
                $externalSpan?->recordException($error);
                $externalSpan?->setStatus(
                    \OpenTelemetry\API\Trace\StatusCode::STATUS_ERROR,
                    $error->getMessage(),
                );
                throw $error;
            } finally {
                $scope?->detach();
                $externalSpan?->end();
                self::log('debug', 'span {name}', [
                    'name' => $name,
                    'durationMs' => (microtime(true) - $started) * 1000,
                    'attributes' => $attributes,
                ]);
            }
        }
    }

    // The PSR-3 adapter extends psr/log's AbstractLogger, so it is declared on
    // first use rather than here: a script whose Composer autoload is not
    // preloaded (tools in vendor/, phars, PAM_EXEC_ISOLATED) requires it only
    // after this prelude, and must still get the adapter (Nimbus binds it).
    spl_autoload_register(static function (string $class): void {
        if ($class !== Logger::class || !class_exists(\Psr\Log\AbstractLogger::class)) {
            return;
        }

        final class Logger extends \Psr\Log\AbstractLogger
        {
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $level = is_string($level) || is_numeric($level) ? (string) $level : 'info';
                Telemetry::log($level, (string) $message, $context);
            }
        }
    });
}
