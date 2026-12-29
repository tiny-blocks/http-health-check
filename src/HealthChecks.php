<?php

declare(strict_types=1);

namespace TinyBlocks\HttpHealthCheck;

use Closure;
use Generator;
use TinyBlocks\Collection\Collection;
use TinyBlocks\HttpHealthCheck\Exceptions\DependencyIsInvalid;
use TinyBlocks\HttpHealthCheck\Internal\Registration;
use TinyBlocks\Time\SystemMonotonicClock;

/**
 * Immutable collection of health checks, each registered as critical or optional.
 *
 * <p>An element that is not a {@see Dependency} raises {@see DependencyIsInvalid} when it is registered. In a lazy
 * set, or after <code>merge</code>, it is known only when the checks are reported, and raises then.</p>
 *
 * @extends Collection<Dependency>
 */
final class HealthChecks extends Collection
{
    public static function createFrom(iterable $elements): static
    {
        $checks = parent::createFrom(elements: $elements);

        foreach ($checks as $element) {
            Registration::of(element: $element)->dependency();
        }

        return $checks;
    }

    public static function createFromClosure(Closure $factory): static
    {
        return HealthChecks::createFrom(elements: $factory());
    }

    public function add(mixed ...$elements): static
    {
        return parent::add(...HealthChecks::createFrom(elements: $elements)->elements());
    }

    /**
     * Runs every registered check once and reports the aggregate health.
     *
     * @return HealthReport The per-dependency results and the overall readiness.
     * @throws DependencyIsInvalid If an element of a lazy or merged set is not a {@see Dependency}.
     */
    public function report(): HealthReport
    {
        $clock = new SystemMonotonicClock();

        return HealthReport::from(dependencies: DependencyHealths::createLazyFromClosure(
            factory: function () use ($clock): Generator {
                foreach ($this as $dependency) {
                    yield Registration::of(element: $dependency)->dependency()->measure(clock: $clock);
                }
            }
        ));
    }

    /**
     * Returns a copy of the HealthChecks with the check registered as critical.
     *
     * @param HealthCheck $check The check verifying the dependency.
     * @return HealthChecks A new collection including the critical check.
     */
    public function withCritical(HealthCheck $check): HealthChecks
    {
        return $this->add(Dependency::critical(check: $check));
    }

    /**
     * Returns a copy of the HealthChecks with the check registered as optional.
     *
     * @param HealthCheck $check The check verifying the dependency.
     * @return HealthChecks A new collection including the optional check.
     */
    public function withOptional(HealthCheck $check): HealthChecks
    {
        return $this->add(Dependency::optional(check: $check));
    }
}
