<?php

declare(strict_types=1);

namespace TinyBlocks\HttpHealthCheck;

use Psr\Log\LoggerInterface;
use Throwable;

/**
 * {@see FailureListener} that writes each failure to a PSR-3 logger.
 *
 * <p>A critical dependency is logged as error and an optional one as warning. The context identifies the
 * dependency by <code>component</code>, and by <code>name</code> when it has one. It repeats the class and the
 * message of the failure as text in <code>failure_class</code> and <code>failure_message</code>, so the entry
 * stays useful in a logger that ignores the throwable under <code>exception</code>.</p>
 *
 * <p>The failure is logged as it is, without redaction. The message of a driver exception may carry host
 * names, user names, queries, and URLs with their credentials, and the throwable adds its stack trace and
 * its previous exceptions. Write to a log that only operators read, or implement {@see FailureListener} to
 * choose what is recorded.</p>
 */
final readonly class FailureLogger implements FailureListener
{
    private const string MESSAGE = 'Health check failed.';

    private function __construct(private LoggerInterface $logger)
    {
    }

    /**
     * Creates a FailureLogger from the logger receiving the failures.
     *
     * @param LoggerInterface $logger The PSR-3 logger the operators read.
     * @return FailureLogger The listener.
     */
    public static function from(LoggerInterface $logger): FailureLogger
    {
        return new FailureLogger(logger: $logger);
    }

    public function dependencyFailed(Throwable $failure, DependencyHealth $dependency): void
    {
        $discriminator = is_null($dependency->name) ? [] : ['name' => $dependency->name];
        $context = [
            ...$discriminator,
            'component'       => $dependency->component,
            'failure_class'   => $failure::class,
            'failure_message' => $failure->getMessage(),
            'exception'       => $failure
        ];

        $dependency->critical
            ? $this->logger->error(self::MESSAGE, $context)
            : $this->logger->warning(self::MESSAGE, $context);
    }
}
