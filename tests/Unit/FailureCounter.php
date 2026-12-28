<?php

declare(strict_types=1);

namespace Test\TinyBlocks\HttpHealthCheck\Unit;

use Throwable;
use TinyBlocks\HttpHealthCheck\DependencyHealth;
use TinyBlocks\HttpHealthCheck\FailureListener;

final class FailureCounter implements FailureListener
{
    private int $failures = 0;

    public function failures(): int
    {
        return $this->failures;
    }

    public function dependencyFailed(Throwable $cause, DependencyHealth $health): void
    {
        $this->failures++;
    }
}
