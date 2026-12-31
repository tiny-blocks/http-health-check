<?php

declare(strict_types=1);

namespace TinyBlocks\HttpHealthCheck\Internal;

use Generator;
use TinyBlocks\HttpHealthCheck\DependencyHealths;
use TinyBlocks\HttpHealthCheck\HealthChecks;
use TinyBlocks\Time\MonotonicClock;

final readonly class Measurements
{
    private function __construct(private HealthChecks $checks, private MonotonicClock $clock)
    {
    }

    public static function of(HealthChecks $checks, MonotonicClock $clock): Measurements
    {
        return new Measurements(checks: $checks, clock: $clock);
    }

    public function toDependencyHealths(): DependencyHealths
    {
        return DependencyHealths::createLazyFromClosure(factory: function (): Generator {
            foreach ($this->checks as $dependency) {
                yield Registration::of(element: $dependency)->dependency()->measure(clock: $this->clock);
            }
        });
    }
}
