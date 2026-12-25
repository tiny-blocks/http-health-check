<?php

declare(strict_types=1);

namespace TinyBlocks\HttpHealthCheck;

use Throwable;

/**
 * Listener notified of the original failures that the readiness report keeps out of its payload.
 *
 * <p>Notified once per failure, after every check has run. An upstream that answers {@see HttpHealthCheck}
 * with a status outside the 2xx range is one of these failures, delivered as <code>HealthProbeUnsuccessful</code>.
 * A dependency reported by {@see Health::down()} carries no failure and is never notified.</p>
 *
 * <p>The failure may carry host names, users, or queries, so it belongs in an operator log and never in a
 * response. {@see FailureLogger} writes it to a PSR-3 logger. {@see ReadinessHandler} sends an exception
 * thrown by the listener to the PHP error log and keeps its response unchanged.</p>
 */
interface FailureListener
{
    /**
     * Receives the notification of a failed dependency.
     *
     * @param Throwable $failure The original failure that made the check report the dependency DOWN.
     * @param DependencyHealth $dependency The measured result of the dependency that failed.
     */
    public function dependencyFailed(Throwable $failure, DependencyHealth $dependency): void;
}
