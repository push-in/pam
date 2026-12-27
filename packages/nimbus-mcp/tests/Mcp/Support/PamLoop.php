<?php

declare(strict_types=1);

namespace Nimbus\Tests\Mcp\Support;

use Closure;
use Fiber;
use Pam\Async\Suspension;

/**
 * Drives request fibers the way the PAM server drives a worker's request fibers: each
 * one runs until it suspends with a Pam\Async\Suspension, and is resumed when that
 * suspension is due, while the others run.
 */
final class PamLoop
{
    /** Suspensions the request fibers handed to the loop. */
    public int $suspensions = 0;

    /**
     * @param array<string, Closure(): mixed> $requests
     * @return array<string, mixed> each request's return value
     */
    public function run(array $requests): array
    {
        $fibers = [];
        $due = [];
        foreach ($requests as $name => $request) {
            $fibers[$name] = new Fiber($request);
            $due[$name] = $this->due($fibers[$name]->start());
        }
        while (($pending = array_filter($fibers, static fn (Fiber $fiber): bool => !$fiber->isTerminated())) !== []) {
            $next = min(array_intersect_key($due, $pending));
            $sleep = $next - microtime(true);
            if ($sleep > 0) {
                usleep((int) ceil($sleep * 1_000_000));
            }
            foreach ($pending as $name => $fiber) {
                if ($due[$name] <= microtime(true)) {
                    $due[$name] = $this->due($fiber->resume());
                }
            }
        }

        return array_map(static fn (Fiber $fiber): mixed => $fiber->getReturn(), $fibers);
    }

    private function due(mixed $suspension): float
    {
        if ($suspension === null) {
            return 0.0;
        }
        if (!$suspension instanceof Suspension) {
            throw new \LogicException('A request fiber suspended with ' . get_debug_type($suspension) . ', which the PAM server cannot resume.');
        }
        ++$this->suspensions;

        return $suspension->resumeAt;
    }
}
