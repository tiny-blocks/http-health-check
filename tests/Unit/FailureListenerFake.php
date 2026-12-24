<?php

declare(strict_types=1);

namespace Test\TinyBlocks\HttpHealthCheck\Unit;

use Throwable;
use TinyBlocks\HttpHealthCheck\DependencyHealth;
use TinyBlocks\HttpHealthCheck\FailureListener;

final readonly class FailureListenerFake implements FailureListener
{
    private function __construct(private Throwable $failure)
    {
    }

    public static function withFailure(Throwable $failure): FailureListenerFake
    {
        return new FailureListenerFake(failure: $failure);
    }

    public function dependencyFailed(Throwable $failure, DependencyHealth $dependency): void
    {
        throw $this->failure;
    }
}
