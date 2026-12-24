<?php

declare(strict_types=1);

namespace TinyBlocks\HttpHealthCheck\Internal;

use Throwable;
use TinyBlocks\HttpHealthCheck\DependencyHealth;
use TinyBlocks\HttpHealthCheck\FailureListener;

final readonly class IgnoringFailureListener implements FailureListener
{
    public function dependencyFailed(Throwable $failure, DependencyHealth $dependency): void
    {
    }
}
