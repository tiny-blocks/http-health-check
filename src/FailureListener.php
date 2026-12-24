<?php

declare(strict_types=1);

namespace TinyBlocks\HttpHealthCheck;

use Throwable;

/**
 * Listener notified of the original failures that the readiness report keeps out of its payload.
 *
 * <p>Notified once per failure, after every check has run. A dependency reported DOWN without an
 * exception is never notified. The failure may carry host names, users, or queries, so it belongs in
 * an operator log and never in a response. {@see ReadinessHandler} sends an exception thrown by
 * the listener to the PHP error log and keeps its response unchanged.</p>
 */
interface FailureListener
{
    /**
     * Receives the notification of a failed dependency.
     *
     * @param Throwable $failure The original failure thrown while checking the dependency.
     * @param DependencyHealth $dependency The measured result of the dependency that failed.
     */
    public function dependencyFailed(Throwable $failure, DependencyHealth $dependency): void;
}
