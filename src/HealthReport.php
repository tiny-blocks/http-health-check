<?php

declare(strict_types=1);

namespace TinyBlocks\HttpHealthCheck;

/**
 * Aggregate outcome of running a {@see HealthChecks} set: the overall {@see Readiness} and the per-dependency results.
 */
final readonly class HealthReport
{
    private function __construct(private DependencyHealths $dependencies)
    {
    }

    /**
     * Creates a HealthReport from the measured per-dependency results.
     *
     * <p>The results are read once, here, and their keys are discarded.</p>
     *
     * @param DependencyHealths $dependencies The measured results.
     * @return HealthReport The report.
     */
    public static function from(DependencyHealths $dependencies): HealthReport
    {
        $measured = DependencyHealths::createFromEmpty()->merge(other: $dependencies)->elements();

        return new HealthReport(dependencies: DependencyHealths::createFrom(elements: $measured));
    }

    /**
     * Delivers the failures reported by the checks to the listener.
     *
     * <p>An exception thrown by the listener propagates to the caller.</p>
     *
     * @param FailureListener $listener The listener receiving each failure with its dependency.
     */
    public function notify(FailureListener $listener): void
    {
        $this->dependencies->each(
            actions: static fn(DependencyHealth $dependency) => $dependency->notify(listener: $listener)
        );
    }

    /**
     * Returns the HealthReport as an associative array.
     *
     * @return array<string, mixed> The list of per-check results and the overall status.
     */
    public function toArray(): array
    {
        $checks = $this->dependencies
            ->map(static fn(DependencyHealth $dependency): array => $dependency->toArray())
            ->elements();

        return [
            'checks' => $checks,
            'status' => $this->dependencies->readiness()->value
        ];
    }

    /**
     * Returns the overall readiness.
     *
     * @return Readiness The aggregate readiness.
     */
    public function readiness(): Readiness
    {
        return $this->dependencies->readiness();
    }
}
