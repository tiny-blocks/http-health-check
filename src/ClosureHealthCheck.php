<?php

declare(strict_types=1);

namespace TinyBlocks\HttpHealthCheck;

use Closure;
use TinyBlocks\HttpHealthCheck\Internal\Attempt;

/**
 * {@see HealthCheck} that runs a closure, for a dependency that needs no class of its own.
 *
 * <p>The closure returns a {@see Health}, never a bool. A closure that throws, or that returns anything else,
 * is DOWN with a neutral detail, and the exception reaches the {@see FailureListener}.</p>
 *
 * <p>Configure the client used by the closure with a short timeout, because the check waits for as long as the
 * client does.</p>
 */
final readonly class ClosureHealthCheck implements HealthCheck
{
    /**
     * @param Closure(): Health $probe
     */
    private function __construct(private ?string $name, private Closure $probe, private string $component)
    {
    }

    /**
     * Creates a ClosureHealthCheck from the closure that probes the dependency.
     *
     * @param Closure(): Health $probe The closure that returns the health of the dependency.
     * @param string $component The generic category exposed in the report (for example "cache").
     * @return ClosureHealthCheck The check.
     */
    public static function from(Closure $probe, string $component): ClosureHealthCheck
    {
        return new ClosureHealthCheck(name: null, probe: $probe, component: $component);
    }

    public function name(): ?string
    {
        return $this->name;
    }

    public function check(): Health
    {
        return Attempt::of(probe: $this->probe)->health();
    }

    /**
     * Returns a copy of the ClosureHealthCheck with the discriminator name set.
     *
     * @param string $name The discriminator distinguishing this check in the report.
     * @return ClosureHealthCheck A new check carrying the given name.
     */
    public function withName(string $name): ClosureHealthCheck
    {
        return new ClosureHealthCheck(name: $name, probe: $this->probe, component: $this->component);
    }

    public function component(): string
    {
        return $this->component;
    }
}
