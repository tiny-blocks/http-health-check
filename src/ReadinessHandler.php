<?php

declare(strict_types=1);

namespace TinyBlocks\HttpHealthCheck;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use TinyBlocks\Http\Server\Response;
use TinyBlocks\HttpHealthCheck\Internal\ContainedFailureListener;
use TinyBlocks\HttpHealthCheck\Internal\IgnoringFailureListener;

/**
 * PSR-15 handler for the readiness endpoint. Runs the configured health checks, honoring an optional drain marker.
 */
final readonly class ReadinessHandler implements RequestHandlerInterface
{
    private function __construct(
        private HealthChecks $checks,
        private FailureListener $listener,
        private ?DrainMarker $drainMarker
    ) {
    }

    /**
     * Creates a ReadinessHandler from a configured HealthChecks set and an optional drain marker.
     *
     * @param HealthChecks $checks The checks executed on each readiness request.
     * @param DrainMarker|null $drainMarker The drain marker checked before running the checks, or null when unused.
     * @return ReadinessHandler The handler.
     */
    public static function from(HealthChecks $checks, ?DrainMarker $drainMarker = null): ReadinessHandler
    {
        return new ReadinessHandler(
            checks: $checks,
            listener: new IgnoringFailureListener(),
            drainMarker: $drainMarker
        );
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if (!is_null($this->drainMarker) && $this->drainMarker->isDraining()) {
            return Response::serviceUnavailable(body: ['status' => Readiness::UNAVAILABLE->value]);
        }

        $report = $this->checks->report();
        $report->notify(listener: $this->listener);

        if ($report->readiness()->isUnavailable()) {
            return Response::serviceUnavailable(body: $report->toArray());
        }

        return Response::ok(body: $report->toArray());
    }

    /**
     * Returns a copy of the ReadinessHandler with the failure listener replaced.
     *
     * <p>An exception thrown by the listener goes to the PHP error log and never changes the response.</p>
     *
     * @param FailureListener $listener The listener notified of the failures left out of the response.
     * @return ReadinessHandler A new handler notifying the given listener.
     */
    public function withFailureListener(FailureListener $listener): ReadinessHandler
    {
        return new ReadinessHandler(
            checks: $this->checks,
            listener: ContainedFailureListener::from(listener: $listener),
            drainMarker: $this->drainMarker
        );
    }
}
