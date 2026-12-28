<?php

declare(strict_types=1);

namespace TinyBlocks\HttpHealthCheck\Internal;

use Throwable;
use TinyBlocks\HttpHealthCheck\DependencyHealth;
use TinyBlocks\HttpHealthCheck\FailureListener;

final readonly class ContainedFailureListener implements FailureListener
{
    private function __construct(private FailureListener $listener)
    {
    }

    public static function from(FailureListener $listener): ContainedFailureListener
    {
        return new ContainedFailureListener(listener: $listener);
    }

    public function dependencyFailed(Throwable $failure, DependencyHealth $dependency): void
    {
        try {
            $this->listener->dependencyFailed($failure, $dependency);
        } catch (Throwable $exception) {
            $template = 'The failure listener threw %s: %s [component: %s, failure: %s]';
            $entry = sprintf(
                $template,
                get_debug_type($exception),
                $exception->getMessage(),
                $dependency->component,
                get_debug_type($failure)
            );

            error_log(addcslashes($entry, "\0..\37\177"));
        }
    }
}
